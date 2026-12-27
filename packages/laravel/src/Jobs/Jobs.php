<?php

declare(strict_types=1);

namespace KnowKit\Laravel\Jobs;

use Illuminate\Contracts\Bus\Dispatcher;
use KnowKit\Application\Access\AccessContext;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\JobId;
use KnowKit\Domain\Outcome;

final readonly class Jobs
{
    public function __construct(
        private bool $enabled,
        private Dispatcher $dispatcher,
        private JobIdentity $identity,
        private JobHandler $handler,
        private ?InstanceId $instanceId = null,
    ) {}

    public function instanceId(): ?InstanceId
    {
        return $this->instanceId;
    }

    public function dispatch(string $jobRef): void
    {
        $this->assertEnabled();
        $job = ($this->instanceId !== null && $this->instanceId->value !== 'default')
            ? new RunInstanceJob($jobRef, $this->instanceId->value)
            : new RunJob($jobRef);
        $this->dispatcher->dispatch($job);
    }

    public function run(string $jobRef): void
    {
        $this->assertEnabled();
        $id = new JobId($jobRef);
        $context = AccessContext::fromHost($this->identity->forJob($id->value));
        $context->assertCurrent();
        $this->handler->handle(jobRef: $id->value, context: $context);
    }

    private function assertEnabled(): void
    {
        if (!$this->enabled) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'jobs_disabled');
        }
    }
}
