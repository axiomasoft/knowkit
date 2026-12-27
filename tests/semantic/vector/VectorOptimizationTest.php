<?php

declare(strict_types=1);

namespace KnowKit\Tests\Semantic\Vector;

require_once __DIR__ . '/bootstrap.php';

use KnowKit\Domain as D;
use KnowKit\PgVector\Domain\VectorPayload;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('semantic:vector')]
final class VectorOptimizationTest extends TestCase
{
    public function testDecodeForVerificationMatchesDecodeExactlyIncludingNegativeZero(): void
    {
        $space = Fixture::space();
        foreach (['[0.0,1.0,-0.0]', '[0.5,-0.25,0.125]', '[-0.0,-0.0,0.0]'] as $literal) {
            $full = VectorPayload::decode($literal, $space);
            $fast = VectorPayload::decodeForVerification($literal, $space);
            self::assertSame($full->digest, $fast['digest']);
            self::assertSame($full->values, $fast['values']);
            // Ensure -0.0 was canonicalized to +0.0.
            foreach ($fast['values'] as $v) {
                if ($v == 0.0) {
                    self::assertGreaterThan(0.0, fdiv(1.0, $v));
                }
            }
        }

        // Invalid dimensions and non-numeric literals must fail identically.
        foreach (['[1.0,2.0]', '["bad",0,0]', 'not-json'] as $bad) {
            try {
                VectorPayload::decodeForVerification($bad, $space);
                self::fail('Expected stored_vector_invalid for: ' . $bad);
            } catch (D\DomainFailure $error) {
                self::assertSame('stored_vector_invalid', $error->errorCode);
            }
        }
    }
}
