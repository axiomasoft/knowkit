<?php

declare(strict_types=1);

namespace KnowKit\Laravel\Http;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use KnowKit\Application\Access\AccessContext;
use KnowKit\Application\Access\RequestBoundary;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Contract\StrictJson;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\Outcome;

final readonly class ContextFactory
{
    public function __construct(
        private HttpIdentity $identity,
    ) {}

    public function fromRequest(Request $request): AccessContext
    {
        $user = $request->user();
        if (!$user instanceof Authenticatable) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'unauthenticated');
        }

        $instanceRaw = $request->route()?->defaults['knowkit_instance'] ?? null;
        $instanceId = is_string($instanceRaw) && $instanceRaw !== '' ? InstanceId::fromString($instanceRaw) : null;

        try {
            if ($this->identity instanceof ContextualHttpIdentity) {
                $host = $this->identity->forRequest($user, $request, $instanceId);
            } elseif ($instanceId !== null && $instanceId->value !== 'default') {
                throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'scope_mismatch');
            } else {
                $host = $this->identity->forUser($user);
            }
        } catch (DomainFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new DomainFailure(outcome: Outcome::Unavailable, errorCode: 'identity_unavailable');
        }
        $body = $this->body($request);
        $context = (new RequestBoundary($host))->context($body);
        $context->assertCurrent();

        return $context;
    }

    private function body(Request $request): JsonObject
    {
        try {
            $contentType = strtolower(trim((string) $request->headers->get('Content-Type', '')));
            $isForm = str_starts_with($contentType, 'multipart/form-data')
                || str_starts_with($contentType, 'application/x-www-form-urlencoded');
            $parameters = $isForm ? $request->request->all() : [];
            if ($isForm && $parameters !== []) {
                $raw = json_encode((object) $parameters, JSON_THROW_ON_ERROR);
            } else {
                $raw = (string) $request->getContent();
                if ($isForm && $raw !== '') {
                    throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
                }
                if ($raw === '') {
                    $parameters = $request->request->all();
                    if ($parameters === []) {
                        return new JsonObject();
                    }
                    $raw = json_encode((object) $parameters, JSON_THROW_ON_ERROR);
                }
            }
            $decoded = StrictJson::decode($raw);
        } catch (\Throwable) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
        }
        if (!$decoded instanceof JsonObject) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
        }

        return $decoded;
    }
}
