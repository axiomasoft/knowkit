<?php

declare(strict_types=1);

namespace KnowKit\Tests\Contract\Schemas;

use KnowKit\Domain\Contract\{ContractViolation, Jcs, JsonObject, StrictJson};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('contract:schemas')]
final class JsonAndSchemaOptimizationTest extends TestCase
{
    public function testStrictJsonNumberErrorPrecedenceAndSafeBounds(): void
    {
        self::assertSame(0, StrictJson::decode('0'));
        self::assertSame(0, StrictJson::decode('-0'));
        self::assertSame(9007199254740991, StrictJson::decode('9007199254740991'));
        self::assertSame(-9007199254740991, StrictJson::decode('-9007199254740991'));

        $cases = [
            ['-', 'invalid_json'],
            ['01', 'invalid_json'],
            ['-01', 'invalid_json'],
            ['1.', 'invalid_json'],
            ['1e+', 'invalid_json'],
            ['1e-', 'invalid_json'],
            ['+1', 'invalid_json'],
            ['.5', 'invalid_json'],
            ['1.0', 'non_integer_number'],
            ['1.2e+', 'non_integer_number'],
            ['1e2', 'non_integer_number'],
            ['1E-2', 'non_integer_number'],
            ['12345678901234567890.5', 'non_integer_number'],
            ['9007199254740992', 'unsafe_integer'],
            ['-9007199254740992', 'unsafe_integer'],
            ['99999999999999999', 'unsafe_integer'],
        ];
        foreach ($cases as [$input, $expectedCode]) {
            try {
                StrictJson::decode($input);
                self::fail('Expected failure for input: ' . $input);
            } catch (ContractViolation $error) {
                self::assertSame($expectedCode, $error->errorCode, 'Wrong error code for: ' . $input);
            }
        }
    }

    public function testJcsAsciiFastPathMatchesRfc8785ForAllAsciiBytesAndUnicodeKeys(): void
    {
        for ($i = 0; $i < 128; $i++) {
            $ch = chr($i);
            $expected = json_encode($ch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
            self::assertSame($expected, Jcs::canonicalize($ch), sprintf('Byte 0x%02x mismatch', $i));
        }

        // UTF-16BE key sorting must still engage whenever any key has non-ASCII bytes.
        $obj = new JsonObject([
            "\u{E000}" => 1,
            "\u{10000}" => 2,
            'ascii' => 'hello/world~1',
        ]);
        self::assertSame("{\"ascii\":\"hello/world~1\",\"\u{10000}\":2,\"\u{E000}\":1}", Jcs::canonicalize($obj));

        try {
            Jcs::canonicalize("\xFF");
            self::fail('Expected invalid_utf8');
        } catch (ContractViolation $error) {
            self::assertSame('invalid_utf8', $error->errorCode);
        }
    }
}
