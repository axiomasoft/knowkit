<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract;

use KnowKit\Domain\{DomainFailure, Outcome};

/** Shared safety and recursive redaction guards for host/adapter profile configurations. */
final class ProfileSafetyGuard
{
    public const UNSAFE_KEY_PATTERN = '/secret|password|api.?key|path|signed.?url|temporary.?url/i';
    public const UNSAFE_VALUE_PATTERN = '~^(?:/|\\\\|[A-Za-z]:|\x7e/|(?:file|php|phar|expect|glob|data|zip)://)|https?://[^/]*@~i';

    public static function assertSafe(mixed $value): void
    {
        if ($value instanceof JsonObject) {
            foreach ($value->members() as $key => $child) {
                $keyString = (string) $key;
                if (preg_match(self::UNSAFE_KEY_PATTERN, $keyString) === 1) {
                    throw new DomainFailure(Outcome::Incompatible, 'unsafe_profile_setting');
                }
                self::assertSafe($child);
            }
        } elseif (is_array($value)) {
            $isList = array_is_list($value);
            foreach ($value as $key => $child) {
                if (!$isList && preg_match(self::UNSAFE_KEY_PATTERN, (string) $key) === 1) {
                    throw new DomainFailure(Outcome::Incompatible, 'unsafe_profile_setting');
                }
                self::assertSafe($child);
            }
        } elseif (is_string($value) && preg_match(self::UNSAFE_VALUE_PATTERN, $value) === 1) {
            throw new DomainFailure(Outcome::Incompatible, 'unsafe_profile_setting');
        }
    }

    public static function redactObject(JsonObject $object): JsonObject
    {
        $out = [];
        foreach ($object->members() as $key => $value) {
            $out[$key] = self::redactValue($value);
        }

        return new JsonObject($out);
    }

    private static function redactValue(mixed $value): mixed
    {
        if ($value instanceof JsonObject) {
            return $value->has('credentialRef')
                ? new JsonObject(['present' => $value->get('present')])
                : self::redactObject($value);
        }
        if (is_array($value)) {
            return array_map(self::redactValue(...), $value);
        }

        return $value;
    }
}
