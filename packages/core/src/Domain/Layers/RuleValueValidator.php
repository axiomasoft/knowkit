<?php
declare(strict_types=1);

namespace KnowKit\Domain\Layers;

use KnowKit\Domain\Contract\{ContractViolation, JsonObject};

/** Shared rule-key and scalar value validation for LayerNode and DirectiveArtifact. */
final class RuleValueValidator
{
    public const RULE_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}(\.[a-z][a-z0-9_]{0,31}){0,3}$/D';

    /** @param list<string> $keys */
    public static function assertKeyList(array $keys, string $label, int $max = 64): void
    {
        if (count($keys) > $max || count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException("Unique list of up to {$max} {$label} required");
        }
        foreach ($keys as $key) {
            if (preg_match(self::RULE_KEY_PATTERN, $key) !== 1) {
                throw new \InvalidArgumentException("Invalid {$label} entry");
            }
        }
    }

    public static function assertRuleMap(JsonObject $rules, string $label, int $max = 64): void
    {
        if ($rules->count() > $max) {
            throw new \InvalidArgumentException("{$label} exceeds {$max} properties");
        }
        foreach ($rules->members() as $key => $value) {
            if (preg_match(self::RULE_KEY_PATTERN, (string) $key) !== 1) {
                throw new \InvalidArgumentException("Invalid {$label} key");
            }
            if (is_float($value)) {
                throw new ContractViolation('non_integer_number');
            }
            if (!is_string($value) && !is_int($value) && !is_bool($value)) {
                throw new \InvalidArgumentException("{$label} values must be string, int, or bool");
            }
            if (is_string($value) && mb_strlen($value, 'UTF-8') > 256) {
                throw new \InvalidArgumentException("{$label} string exceeds 256 chars");
            }
        }
    }
}
