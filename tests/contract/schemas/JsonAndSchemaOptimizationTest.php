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

        // NUL object key fallback and empty object vs empty array distinction.
        $withNul = new JsonObject(["b" => [], "\x00a" => new JsonObject()]);
        self::assertSame('{"\u0000a":{},"b":[]}', Jcs::canonicalize($withNul));
    }

    public function testStrictJsonFastPathDuplicateKeysDepthAndNumericKeys(): void
    {
        $valid = StrictJson::decode('{"a:b":"c:d","":0,"0":1,"01":2,"emptyObj":{},"emptyArr":[]}');
        self::assertInstanceOf(JsonObject::class, $valid);
        self::assertSame('{"":0,"0":1,"01":2,"a:b":"c:d","emptyArr":[],"emptyObj":{}}', Jcs::canonicalize($valid));

        // Exact depth 64 succeeds; depth 65 fails with depth_exceeded.
        $depth64 = str_repeat('[', 64) . '0' . str_repeat(']', 64);
        self::assertIsArray(StrictJson::decode($depth64));

        $rejectCases = [
            ['{"a":1,"a":2}', 'duplicate_key'],
            ['{"a:b":"c:d","a:b":"e"}', 'duplicate_key'],
            ['{"a:b":"e","a:b":"c:d"}', 'duplicate_key'],
            ['{"nested":[{"x":1,"x":2}]}', 'duplicate_key'],
            ['{"0":1,"0":2}', 'duplicate_key'],
            [str_repeat('[', 65) . '0' . str_repeat(']', 65), 'depth_exceeded'],
            ['{"n":99999999999999999999}', 'unsafe_integer'],
            ['{"n":0.0}', 'non_integer_number'],
            ['{"n":1e0}', 'non_integer_number'],
        ];
        foreach ($rejectCases as [$input, $expectedCode]) {
            try {
                StrictJson::decode($input);
                self::fail('Expected failure for input: ' . $input);
            } catch (ContractViolation $error) {
                self::assertSame($expectedCode, $error->errorCode, 'Wrong error code for: ' . $input);
            }
        }
    }
}
