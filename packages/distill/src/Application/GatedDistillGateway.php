<?php

declare(strict_types=1);

namespace KnowKit\Distill\Application;

use KnowKit\Application\Access\{AccessContext, PolicyChecks};
use KnowKit\Distill\Domain\{DistillOutput, DistillRequest};
use KnowKit\Distill\Port\DistillModelTransport;
use KnowKit\Domain\Contract\{ContractValidator, ContractViolation, JsonObject, StrictJson};
use KnowKit\Domain\{DomainFailure, Outcome, ResourceRef, Scope};

/**
 * Policy-gated transport facade enforcing EgressPolicy, production fixture guard,
 * bounded response reading, and typed JSON decoding with DomainFailure error mapping.
 */
final readonly class GatedDistillGateway
{
    public function __construct(
        private PolicyChecks $policy,
        private ContractValidator $validator,
        private DistillModelTransport $transport,
    ) {
    }

    /**
     * @param \Closure(Scope, \KnowKit\Domain\EgressRequest): JsonObject $currentBinding
     * @param list<ResourceRef> $collections
     */
    public function transmit(
        AccessContext $context,
        DistillRequest $request,
        \Closure $currentBinding,
        array $collections = [],
    ): DistillOutput {
        if ($this->transport->isFixture() && $request->profile->production) {
            throw new DomainFailure(Outcome::Incompatible, 'fixture_transport_in_production');
        }

        $egressRequest = $request->toEgressRequest($this->validator);

        /** @var DistillOutput $output */
        $output = $this->policy->transmit(
            $context,
            $egressRequest,
            [$request->promptBytes],
            $currentBinding,
            fn (): DistillOutput => $this->transport->send($request),
            $collections,
        );

        return $output;
    }

    /**
     * @param \Closure(Scope, \KnowKit\Domain\EgressRequest): JsonObject $currentBinding
     * @param list<ResourceRef> $collections
     */
    public function transmitJsonObject(
        AccessContext $context,
        DistillRequest $request,
        \Closure $currentBinding,
        string $invalidOutputCode,
        array $collections = [],
    ): JsonObject {
        $output = $this->transmit($context, $request, $currentBinding, $collections);
        $raw = $output->assertUsable($request->profile->maxOutputBytes);
        try {
            $decoded = StrictJson::decode($raw, $request->profile->maxOutputBytes);
        } catch (ContractViolation) {
            throw new DomainFailure(Outcome::Incompatible, $invalidOutputCode);
        }
        if (!$decoded instanceof JsonObject) {
            throw new DomainFailure(Outcome::Incompatible, $invalidOutputCode);
        }

        return $decoded;
    }
}
