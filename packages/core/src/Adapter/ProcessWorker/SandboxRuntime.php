<?php

declare(strict_types=1);

namespace KnowKit\Adapter\ProcessWorker;

use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\WorkerLimits;

/** Host configuration only. Never constructed from a public request or job envelope. */
final readonly class SandboxRuntime
{
    public function __construct(
        public string $runtimeRoot,
        public string $stagingParent,
        public string $cgroupParent,
        public string $python,
        public string $launcher,
        public string $bubblewrap = '/usr/bin/bwrap',
    ) {
    }

    public function assertAvailable(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_getuid') || !function_exists('proc_open')
            || !function_exists('proc_get_status') || !function_exists('proc_close') || posix_getuid() === 0
            || !is_executable($this->bubblewrap) || !is_executable($this->python)
            || !is_file($this->launcher) || !is_writable($this->stagingParent)
            || !is_writable($this->cgroupParent)) {
            throw new DomainFailure(Outcome::Unavailable, 'sandbox_unavailable');
        }
        $this->assertBom();
    }

    private function assertBom(): void
    {
        $bytes = SafeStageFiles::readRegularExact($this->runtimeRoot . '/bom.json', 134217728);
        $bom = is_string($bytes) ? json_decode($bytes, true) : null;
        if (!is_array($bom) || ($bom['schemaVersion'] ?? '') !== 'worker-runtime-bom-1.0'
            || !is_array($bom['files'] ?? null)
            || empty($bom['files']['seccomp.bpf']) || empty($bom['files']['runtime/bin/knowkit-worker'])) {
            throw new DomainFailure(Outcome::Unavailable, 'sandbox_unavailable');
        }
        $inventory = $this->runtimeInventory();
        foreach ($bom['files'] as $relative => $digest) {
            $checked = is_string($relative)
                ? SafeStageFiles::resolveNoSymlinkPath($this->runtimeRoot, $relative, self::runtimePath(...))
                : null;
            $fileDigest = is_string($checked) && is_string($digest) ? SafeStageFiles::digestRegular($checked) : null;
            if (!is_string($relative) || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1
                || !is_string($fileDigest) || !hash_equals($digest, $fileDigest)) {
                throw new DomainFailure(Outcome::Unavailable, 'sandbox_unavailable');
            }
        }
        unset($inventory['bom.json']);
        if (array_diff(array_keys($inventory), array_keys($bom['files'])) !== []) {
            throw new DomainFailure(Outcome::Unavailable, 'sandbox_unavailable');
        }
    }

    private static function runtimePath(string $path): bool
    {
        return strlen($path) <= 1024
            && preg_match('~\A[ A-Za-z0-9_.+()\[\]-]{1,128}(/[ A-Za-z0-9_.+()\[\]-]{1,128}){0,31}\z~D', $path) === 1
            && array_intersect(explode('/', $path), ['.', '..']) === [];
    }

    /** @return array<string, int> */
    private function runtimeInventory(): array
    {
        $fail = static function (): never {
            throw new DomainFailure(Outcome::Unavailable, 'sandbox_unavailable');
        };

        return SafeStageFiles::inventory(
            $this->runtimeRoot,
            65536,
            4294967296,
            self::runtimePath(...),
            $fail,
            $fail,
        );
    }

    /** @return list<string> */
    public function argv(string $stage, string $group, WorkerLimits $limits, bool $probe, string $command = 'run'): array
    {
        if (!in_array($command, ['run', 'negotiate'], true)) {
            throw new DomainFailure(Outcome::Incompatible, 'unsupported_worker_command');
        }
        $command = $probe
            ? ['/runtime/bin/knowkit-worker-probe']
            : ['/runtime/bin/knowkit-worker', $command, '--envelope', '/input/job.json'];
        return [
            $this->python, '-I', $this->launcher, $group, (string) $limits->cpuSeconds,
            (string) $limits->maxOutputBytes, $this->bubblewrap,
            '--unshare-all', '--die-with-parent', '--new-session', '--cap-drop', 'ALL',
            '--ro-bind', $this->runtimeRoot, '/', '--ro-bind', $stage . '/input', '/input',
            '--bind', $stage . '/output', '/output', '--size', (string) $limits->tempBytes,
            '--tmpfs', '/tmp', '--proc', '/proc', '--dev', '/dev', '--chdir', '/output',
            '--clearenv', '--setenv', 'PATH', '/runtime/bin', '--setenv', 'LANG', 'C.UTF-8',
            '--setenv', 'PYTHONDONTWRITEBYTECODE', '1', '--seccomp', '3', '--', ...$command,
        ];
    }
}
