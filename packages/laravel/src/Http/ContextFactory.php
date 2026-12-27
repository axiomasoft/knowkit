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
    public const MAX_BODY_BYTES = StrictJson::DEFAULT_MAX_BYTES;

    public function __construct(
        private HttpIdentity $identity,
        private int $maxBodyBytes = self::MAX_BODY_BYTES,
        private ?string $guard = null,
    ) {
        if ($maxBodyBytes < 1) {
            throw new \InvalidArgumentException('maxBodyBytes must be >= 1');
        }
        if ($guard !== null && trim($guard) === '') {
            throw new \InvalidArgumentException('guard must be non-empty when specified');
        }
    }

    public function fromRequest(Request $request): AccessContext
    {
        $routeGuard = $request->route()?->defaults['knowkit_guard'] ?? null;
        $effectiveGuard = is_string($routeGuard) && $routeGuard !== '' ? $routeGuard : $this->guard;
        $user = $request->user($effectiveGuard);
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
        $this->assertQueryClean($request);
        $body = $this->body($request);
        $context = (new RequestBoundary($host))->context($body);
        $context->assertCurrent();

        return $context;
    }

    private function assertQueryClean(Request $request): void
    {
        $query = $request->query->all();
        if ($query === []) {
            return;
        }

        try {
            $raw = json_encode((object) $query, JSON_THROW_ON_ERROR);
            if (strlen($raw) > $this->maxBodyBytes) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'input_limit');
            }
            $decoded = StrictJson::decode($raw, $this->maxBodyBytes);
        } catch (DomainFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
        }

        if (!$decoded instanceof JsonObject) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
        }

        RequestBoundary::assertUntrustedPayload($decoded);
    }

    private function body(Request $request): JsonObject
    {
        $contentLength = $request->headers->get('Content-Length');
        if (is_string($contentLength) && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > $this->maxBodyBytes) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'input_limit');
        }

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
            if (strlen($raw) > $this->maxBodyBytes) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'input_limit');
            }
            $decoded = StrictJson::decode($raw, $this->maxBodyBytes);
        } catch (DomainFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
        }
        if (!$decoded instanceof JsonObject) {
            throw new DomainFailure(outcome: Outcome::Denied, errorCode: 'untrusted_context');
        }

        return $decoded;
    }
}
