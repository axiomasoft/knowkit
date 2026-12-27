<?php

declare(strict_types=1);

namespace KnowKit\Laravel\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\JobId;
use KnowKit\Laravel\KnowKitManager;

/** Multi-instance queued job resolved lazily via KnowKitManager (never triggers default-instance DI). */
final readonly class RunInstanceJob implements ShouldQueue
{
    public function __construct(
        public string $jobRef,
        public string $instanceName,
    ) {
        new JobId($jobRef);
        InstanceId::fromString($instanceName);
    }

    public function handle(KnowKitManager $manager): void
    {
        $manager->jobs($this->instanceName)->run($this->jobRef);
    }
}
