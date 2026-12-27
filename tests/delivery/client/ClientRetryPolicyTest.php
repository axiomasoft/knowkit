<?php

declare(strict_types=1);

namespace KnowKit\Tests\Delivery\Client;

require_once __DIR__ . '/Support.php';

use KnowKit\Domain as D;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Http\Client as C;
use KnowKit\Http\Server as H;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('delivery:client')]
final class ClientRetryPolicyTest extends TestCase
{
    public function testFixedAndExponentialBackoffRetryPoliciesWithSeededJitterAndClientIntegration(): void
    {
        $fixed = new C\FixedDelayRetryPolicy(250);
        self::assertSame(250, $fixed->delayMs(1));
        self::assertSame(250, $fixed->delayMs(3));
        self::assertSame(1000, $fixed->delayMs(1, 1000));

        // Exponential backoff with deterministic seed produces repeatable jittered delays capped at maxDelayMs.
        $exp1 = new C\ExponentialBackoffRetryPolicy(baseDelayMs: 100, maxDelayMs: 500, jitterBps: 2000, seed: 42);
        $exp2 = new C\ExponentialBackoffRetryPolicy(baseDelayMs: 100, maxDelayMs: 500, jitterBps: 2000, seed: 42);
        self::assertSame($exp1->delayMs(1), $exp2->delayMs(1));
        self::assertSame($exp1->delayMs(2), $exp2->delayMs(2));
        self::assertGreaterThanOrEqual(80, $exp1->delayMs(1));
        self::assertLessThanOrEqual(120, $exp1->delayMs(1));
        self::assertLessThanOrEqual(500, $exp1->delayMs(10));
        // Retry-After floor takes precedence when larger than backoff.
        self::assertSame(3000, $exp1->delayMs(1, 3000));

        // Wire ExponentialBackoffRetryPolicy (zero jitter for exact sleep assertions) into Client.
        $time = new TestTime();
        $reqId = new D\Ulid('01J00000000000000000000999');
        $server = (new \KnowKit\Tests\Delivery\Http\Fixture())->server();
        $transport = new ScriptedTransport(static function (H\Request $request, int $timeout, int $attempt) use ($server): H\Response {
            if ($attempt < 3) {
                throw new C\TransportFailure(timedOut: true);
            }
            return $server->handle($request);
        });
        $client = new C\Client(
            transport: $transport,
            time: $time,
            options: new C\Options(
                maxAttempts: 3,
                retryPolicy: new C\ExponentialBackoffRetryPolicy(baseDelayMs: 100, maxDelayMs: 500, jitterBps: 0),
            ),
        );

        $result = $client->execute(C\Call::operation(
            operation: 'search',
            body: new JsonObject(['query' => 'retry test']),
            requestId: $reqId,
        ));
        self::assertSame(D\Outcome::Success, $result->outcome);
        self::assertSame([100, 200], $time->sleeps);
    }
}
