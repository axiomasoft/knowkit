<?php

declare(strict_types=1);

namespace KnowKit\Adapter\ProcessWorker;

use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\WorkerLimits;

/** Lifecycle adapted from DeepTutor isolated_worker at f7aed0744c36c5afef16a4261c31ebee1208cac2.
 * Copyright 2025 Data Intelligence Lab, The University of Hong Kong. AGPL-3.0-only;
 * private use, notices: docs/architecture/third-party/DeepTutor-LICENSE.txt. No pickle/callable dispatch.
 */
final class WorkerProcess
{
    /** @param list<string> $argv */
    public static function run(
        array $argv,
        string $seccomp,
        WorkerCgroup $group,
        WorkerLimits $limits,
        string $output,
        float $seconds,
        ?\Closure $cancel,
    ): int {
        $process = proc_open(
            $argv,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
                3 => ['file', $seccomp, 'r'],
            ],
            $pipes,
            null,
            ['LANG' => 'C.UTF-8', 'PATH' => '/usr/bin:/bin'],
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            throw new DomainFailure(Outcome::Unavailable, 'sandbox_unavailable');
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        try {
            return self::monitor($process, $pipes, $group, $limits, $output, $seconds, $cancel);
        } finally {
            try {
                try {
                    // Cancellation may arrive before the trusted launcher has joined its cgroup.
                    if (proc_get_status($process)['running']) {
                        proc_terminate($process, 9);
                    }
                    $group->stop();
                } finally {
                    self::join($process);
                }
            } finally {
                foreach ($pipes as $pipe) {
                    @fclose($pipe);
                }
                @proc_close($process);
            }
        }
    }

    /**
     * @param resource $process
     */
    private static function join(mixed $process): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        while (proc_get_status($process)['running']) {
            if (hrtime(true) >= $deadline) {
                throw new DomainFailure(Outcome::Unavailable, 'sandbox_not_quiescent');
            }
            usleep(10000);
        }
    }

    private const SELECT_TIMEOUT_US = 50_000;
    private const EXIT_WAIT_TIMEOUT_US = 10_000;
    private const CANCEL_CHECK_INTERVAL_NS = 100_000_000;
    private const INVENTORY_CHECK_INTERVAL_NS = 200_000_000;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function monitor(
        mixed $process,
        array $pipes,
        WorkerCgroup $group,
        WorkerLimits $limits,
        string $output,
        float $seconds,
        ?\Closure $cancel,
    ): int {
        $now = hrtime(true);
        $deadline = $now + (int) ($seconds * 1_000_000_000);
        $nextCancelCheck = $now;
        $nextInventoryCheck = $now;
        $count = [1 => 0, 2 => 0];
        $exit = null;
        while (true) {
            foreach ($pipes as $index => $pipe) {
                if (feof($pipe)) {
                    continue;
                }
                $chunk = stream_get_contents($pipe, 65537);
                $count[$index] += is_string($chunk) ? strlen($chunk) : 0;
                if ($count[$index] > 65536) {
                    throw new DomainFailure(Outcome::Incompatible, 'output_limit');
                }
            }
            $now = hrtime(true);
            $checkCancel = $now >= $nextCancelCheck;
            $checkInventory = $now >= $nextInventoryCheck;
            self::assertBudget($group, $limits, $output, $deadline, $cancel, $now, $checkCancel, $checkInventory);
            if ($checkCancel) {
                $nextCancelCheck = $now + self::CANCEL_CHECK_INTERVAL_NS;
            }
            if ($checkInventory) {
                $nextInventoryCheck = $now + self::INVENTORY_CHECK_INTERVAL_NS;
            }
            if ($exit === null) {
                $state = proc_get_status($process);
                if (!$state['running']) {
                    $exit = $state['signaled'] ? 128 + $state['termsig'] : $state['exitcode'];
                }
            }
            if ($exit !== null && $group->value('cgroup.events', 'populated') === 0) {
                if (!feof($pipes[1]) || !feof($pipes[2])) {
                    continue;
                }
                self::assertBudget($group, $limits, $output, $deadline, $cancel, hrtime(true), true, true);
                return $exit;
            }
            self::waitReadable($pipes, $deadline, $exit !== null);
        }
    }

    /** @param array<int, resource> $pipes */
    private static function waitReadable(array $pipes, int $deadline, bool $exited): void
    {
        $remainingUs = (int) (($deadline - hrtime(true)) / 1000);
        if ($remainingUs <= 0) {
            return;
        }
        $waitUs = min($exited ? self::EXIT_WAIT_TIMEOUT_US : self::SELECT_TIMEOUT_US, $remainingUs);
        $read = [];
        foreach ($pipes as $pipe) {
            if (!feof($pipe)) {
                $read[] = $pipe;
            }
        }
        if ($read === []) {
            usleep($waitUs);
            return;
        }
        $write = null;
        $except = null;
        $seconds = intdiv($waitUs, 1_000_000);
        $microseconds = $waitUs % 1_000_000;
        @stream_select($read, $write, $except, $seconds, $microseconds);
    }

    private static function assertBudget(
        WorkerCgroup $group,
        WorkerLimits $limits,
        string $output,
        int $deadline,
        ?\Closure $cancel,
        int $now,
        bool $checkCancel,
        bool $checkInventory,
    ): void {
        if ($checkCancel && $cancel !== null && $cancel()) {
            throw new DomainFailure(Outcome::Denied, 'cancelled');
        }
        if ($group->value('memory.events', 'oom_kill') > 0) {
            throw new DomainFailure(Outcome::Unavailable, 'worker_oom');
        }
        if ($now >= $deadline || $group->value('cpu.stat', 'usage_usec') > $limits->cpuSeconds * 1_000_000) {
            throw new DomainFailure(Outcome::Unavailable, 'worker_timeout');
        }
        if ($checkInventory) {
            $files = WorkerFiles::inventory($output, $limits->maxOutputBytes);
            if (count($files) > $limits->maxAssets + 2) {
                throw new DomainFailure(Outcome::Incompatible, 'output_limit');
            }
        }
    }
}
