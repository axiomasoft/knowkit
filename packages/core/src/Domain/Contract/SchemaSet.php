<?php
declare(strict_types=1);

namespace KnowKit\Domain\Contract;

/**
 * Offline evaluator for the bounded JSON Schema 2020-12 subset used by bundled KnowKit schemas
 * (urn:knowkit:schema:<name>:1.0, local refs only, no network). Supported keywords and the
 * x-knowkit-* extensions are listed in specs/contracts/wire-contract.md; any other keyword is a
 * schema definition error. Error reporting is deterministic: all errors, deduplicated, sorted by
 * (instance path, code) bytes, so PHP and Python report the same list.
 */
final class SchemaSet
{
    public const COMMON_ID = 'urn:knowkit:schema:common:1.0';
    public const DIALECT = 'https://json-schema.org/draft/2020-12/schema';
    private const KEYWORDS = [
        '$schema', '$id', '$defs', '$ref', '$comment', 'title', 'description', 'type', 'const', 'enum',
        'properties', 'required', 'unevaluatedProperties', 'additionalProperties', 'propertyNames',
        'maxProperties', 'minProperties', 'items', 'minItems', 'maxItems', 'uniqueItems', 'contains',
        'minLength', 'maxLength', 'pattern', 'minimum', 'maximum', 'allOf', 'if', 'then', 'else',
        'x-knowkit-decimalMax', 'x-knowkit-lessThan', 'x-knowkit-uniqueBy', 'x-knowkit-sortedBy',
        'x-knowkit-maxDocumentBytes', 'x-knowkit-schemaVersion',
    ];

    private const LEAF_ULID = 1;
    private const LEAF_SHA256 = 2;
    private const LEAF_UINT32 = 3;

    /** @var array<string, array<string, array{0: mixed, 1: string}>> Pre-resolved $ref targets keyed by base schema ID then $ref string. */
    private array $refCache = [];

    /** @var array<int, array<string, int>> Compiled fast-object leaf validators keyed by spl_object_id(JsonObject). */
    private array $fastObjects = [];

    /** @var array<int, array<string, true>> Pre-built evaluated key maps for fast-objects. */
    private array $fastObjectsEvaluated = [];

    /**
     * Pre-extracted schema descriptors keyed by spl_object_id(JsonObject).
     *
     * @var array<int, array{
     *     type: string|list<string>|null,
     *     ref: array{0: mixed, 1: string}|null,
     *     hasConst: bool,
     *     const: mixed,
     *     enumStrings: array<string, true>|null,
     *     enum: list<mixed>|null,
     *     required: list<string>|null,
     *     properties: array<string, mixed>|null,
     *     hasAdditional: bool,
     *     additional: mixed,
     *     hasPropertyNames: bool,
     *     propertyNames: mixed,
     *     minProperties: ?int,
     *     maxProperties: ?int,
     *     lessThan: array{pairs: list<array{0: string, 1: string}>, orEqual: bool, code: string}|null,
     *     hasItems: bool,
     *     items: mixed,
     *     minItems: ?int,
     *     maxItems: ?int,
     *     uniqueItems: bool,
     *     hasContains: bool,
     *     contains: mixed,
     *     uniqueBy: ?string,
     *     sortedBy: list<string>|null,
     *     minLength: ?int,
     *     maxLength: ?int,
     *     pattern: ?string,
     *     decimalMax: ?string,
     *     decimalMaxLen: int,
     *     minimum: ?int,
     *     maximum: ?int,
     *     allOf: list<mixed>|null,
     *     hasIf: bool,
     *     if: mixed,
     *     hasThen: bool,
     *     then: mixed,
     *     hasElse: bool,
     *     else: mixed,
     *     unevaluatedFalse: bool
     * }>
     */
    private array $compiled = [];

    /** @var list<string|int> */
    private array $pathSegments = [];

    /** @param array<string, mixed> $schemas decoded schema documents keyed by $id (validated here) */
    public function __construct(private readonly array $schemas)
    {
        foreach ($schemas as $id => $schema) {
            if (!$schema instanceof JsonObject || $schema->get('$id') !== $id || $schema->get('$schema') !== self::DIALECT) {
                throw new \LogicException('schema $id/dialect mismatch: ' . $id);
            }
            $this->lint($schema, $id);
        }
        $this->buildFastObjects();
    }

    /** @return list<string> */
    public function ids(): array
    {
        $ids = array_keys($this->schemas);
        sort($ids, SORT_STRING);
        return $ids;
    }

    public function has(string $id): bool
    {
        return $id !== self::COMMON_ID && isset($this->schemas[$id]);
    }

    public function root(string $id): JsonObject
    {
        if (!$this->has($id)) {
            throw new ContractViolation('unknown_schema');
        }
        return $this->schemas[$id];
    }

    /** @return list<array{code: string, path: string}> */
    public function validate(mixed $instance, string $schemaId): array
    {
        $errors = [];
        $this->pathSegments = [];
        try {
            $this->evaluate($this->root($schemaId), $instance, $schemaId, $errors, false);
        } finally {
            $this->pathSegments = [];
        }
        return $errors === [] ? [] : self::sortErrors($errors);
    }

    /**
     * @param list<array{code: string, path: string}> $errors
     * @return list<array{code: string, path: string}>
     */
    public static function sortErrors(array $errors): array
    {
        $unique = [];
        foreach ($errors as $error) {
            $unique[$error['path'] . "\x00" . $error['code']] = $error;
        }
        $sorted = array_values($unique);
        usort($sorted, static fn(array $left, array $right): int
            => strcmp($left['path'], $right['path']) ?: strcmp($left['code'], $right['code']));
        return $sorted;
    }

    public static function pointer(string $token): string
    {
        return '/' . str_replace(['~', '/'], ['~0', '~1'], $token);
    }

    public static function jsonEqual(mixed $left, mixed $right): bool
    {
        if ($left instanceof JsonObject && $right instanceof JsonObject) {
            $leftMembers = $left->members();
            $rightMembers = $right->members();
            if (count($leftMembers) !== count($rightMembers)) {
                return false;
            }
            foreach ($leftMembers as $key => $val) {
                if (!array_key_exists($key, $rightMembers) || !self::jsonEqual($val, $rightMembers[$key])) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($left) && is_array($right)) {
            if (count($left) !== count($right)) {
                return false;
            }
            foreach ($left as $index => $item) {
                if (!self::jsonEqual($item, $right[$index])) {
                    return false;
                }
            }
            return true;
        }
        if ($left instanceof JsonObject || $right instanceof JsonObject || is_array($left) || is_array($right)) {
            return false;
        }
        return $left === $right;
    }

    private function lint(mixed $schema, string $base): void
    {
        if (is_bool($schema)) {
            return;
        }
        if (!$schema instanceof JsonObject) {
            throw new \LogicException('schema must be object/boolean');
        }
        $unknown = array_diff($schema->keys(), self::KEYWORDS);
        if ($unknown !== []) {
            throw new \LogicException('unsupported schema keyword: ' . implode(',', $unknown));
        }
        if ($schema->has('unevaluatedProperties') && $schema->get('unevaluatedProperties') !== false) {
            throw new \LogicException('unevaluatedProperties must be false');
        }
        $compiledPattern = null;
        if ($schema->has('pattern')) {
            $pattern = $schema->get('pattern');
            if (!is_string($pattern) || !str_starts_with($pattern, '^') || !str_ends_with($pattern, '$') || str_contains($pattern, '#')) {
                throw new \LogicException('pattern must be anchored and #-free');
            }
            $compiledPattern = '#' . $pattern . '#Du';
        }
        $resolvedRef = null;
        if ($schema->has('$ref')) {
            $resolvedRef = $this->resolve((string) $schema->get('$ref'), $base);
        }
        foreach (['properties', '$defs'] as $keyword) {
            $obj = $schema->get($keyword);
            if ($obj instanceof JsonObject) {
                foreach ($obj->members() as $child) {
                    $this->lint($child, $base);
                }
            }
        }
        foreach (['additionalProperties', 'propertyNames', 'items', 'contains', 'if', 'then', 'else'] as $keyword) {
            if ($schema->has($keyword)) {
                $this->lint($schema->get($keyword), $base);
            }
        }
        $allOfRaw = $schema->get('allOf');
        $allOf = is_array($allOfRaw) ? array_values($allOfRaw) : null;
        if ($allOf !== null) {
            foreach ($allOf as $child) {
                $this->lint($child, $base);
            }
        }

        $enumStrings = null;
        $enum = null;
        if ($schema->has('enum')) {
            $rawEnum = $schema->get('enum');
            if (is_array($rawEnum)) {
                $enum = array_values($rawEnum);
                $allStrings = true;
                $map = [];
                foreach ($enum as $option) {
                    if (!is_string($option)) {
                        $allStrings = false;
                        break;
                    }
                    $map[$option] = true;
                }
                if ($allStrings) {
                    $enumStrings = $map;
                }
            }
        }

        $typeRaw = $schema->get('type');
        $type = null;
        if (is_string($typeRaw)) {
            $type = $typeRaw;
        } elseif (is_array($typeRaw)) {
            $type = array_values(array_map(static fn(mixed $t): string => (string) $t, $typeRaw));
        }

        $requiredRaw = $schema->get('required');
        $required = is_array($requiredRaw) && $requiredRaw !== []
            ? array_values(array_map(static fn(mixed $k): string => (string) $k, $requiredRaw))
            : null;

        $propertiesObj = $schema->get('properties');
        $properties = $propertiesObj instanceof JsonObject ? $propertiesObj->members() : null;

        $lessThan = null;
        $rule = $schema->get('x-knowkit-lessThan');
        if ($rule instanceof JsonObject) {
            $pairs = [];
            foreach ((array) $rule->get('pairs') as $pair) {
                if (is_array($pair) && isset($pair[0], $pair[1])) {
                    $pairs[] = [(string) $pair[0], (string) $pair[1]];
                }
            }
            $lessThan = [
                'pairs' => $pairs,
                'orEqual' => $rule->get('orEqual') === true,
                'code' => (string) $rule->get('code'),
            ];
        }

        $sortedByRaw = $schema->get('x-knowkit-sortedBy');
        $sortedBy = is_array($sortedByRaw)
            ? array_values(array_map(static fn(mixed $k): string => (string) $k, $sortedByRaw))
            : null;

        $decimalMaxRaw = $schema->get('x-knowkit-decimalMax');
        $decimalMax = is_string($decimalMaxRaw) ? $decimalMaxRaw : null;

        $uniqueByRaw = $schema->get('x-knowkit-uniqueBy');

        $this->compiled[spl_object_id($schema)] = [
            'type' => $type,
            'ref' => $resolvedRef,
            'hasConst' => $schema->has('const'),
            'const' => $schema->get('const'),
            'enumStrings' => $enumStrings,
            'enum' => $enum,
            'required' => $required,
            'properties' => $properties,
            'hasAdditional' => $schema->has('additionalProperties'),
            'additional' => $schema->get('additionalProperties'),
            'hasPropertyNames' => $schema->has('propertyNames'),
            'propertyNames' => $schema->get('propertyNames'),
            'minProperties' => is_int($schema->get('minProperties')) ? $schema->get('minProperties') : null,
            'maxProperties' => is_int($schema->get('maxProperties')) ? $schema->get('maxProperties') : null,
            'lessThan' => $lessThan,
            'hasItems' => $schema->has('items'),
            'items' => $schema->get('items'),
            'minItems' => is_int($schema->get('minItems')) ? $schema->get('minItems') : null,
            'maxItems' => is_int($schema->get('maxItems')) ? $schema->get('maxItems') : null,
            'uniqueItems' => $schema->get('uniqueItems') === true,
            'hasContains' => $schema->has('contains'),
            'contains' => $schema->get('contains'),
            'uniqueBy' => is_string($uniqueByRaw) ? $uniqueByRaw : null,
            'sortedBy' => $sortedBy,
            'minLength' => is_int($schema->get('minLength')) ? $schema->get('minLength') : null,
            'maxLength' => is_int($schema->get('maxLength')) ? $schema->get('maxLength') : null,
            'pattern' => $compiledPattern,
            'decimalMax' => $decimalMax,
            'decimalMaxLen' => $decimalMax !== null ? strlen($decimalMax) : 0,
            'minimum' => is_int($schema->get('minimum')) ? $schema->get('minimum') : null,
            'maximum' => is_int($schema->get('maximum')) ? $schema->get('maximum') : null,
            'allOf' => $allOf,
            'hasIf' => $schema->has('if'),
            'if' => $schema->get('if'),
            'hasThen' => $schema->has('then'),
            'then' => $schema->get('then'),
            'hasElse' => $schema->has('else'),
            'else' => $schema->get('else'),
            'unevaluatedFalse' => $schema->get('unevaluatedProperties') === false,
        ];
    }

    /** @return array{0: mixed, 1: string} */
    private function resolve(string $ref, string $base): array
    {
        $cached = $this->refCache[$base][$ref] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $hash = strpos($ref, '#');
        $document = $hash === false ? $ref : substr($ref, 0, $hash);
        $fragment = $hash === false ? '' : substr($ref, $hash + 1);
        $document = $document === '' ? $base : $document;
        if (!isset($this->schemas[$document])) {
            throw new \LogicException('unresolved $ref: ' . $ref);
        }
        $node = $this->schemas[$document];
        if ($fragment !== '') {
            foreach (explode('/', ltrim($fragment, '/')) as $token) {
                $token = str_replace(['~1', '~0'], ['/', '~'], $token);
                if (!$node instanceof JsonObject || !$node->has($token)) {
                    throw new \LogicException('unresolved $ref: ' . $ref);
                }
                $node = $node->get($token);
            }
        }
        $resolved = [$node, $document];
        $this->refCache[$base][$ref] = $resolved;
        return $resolved;
    }

    /** @param string|list<string> $expected */
    private static function typeOk(string|array $expected, mixed $value): bool
    {
        if (is_string($expected)) {
            return match ($expected) {
                'string' => is_string($value),
                'object' => $value instanceof JsonObject,
                'array' => is_array($value),
                'integer', 'number' => is_int($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
        }
        foreach ($expected as $name) {
            $ok = match ($name) {
                'string' => is_string($value),
                'object' => $value instanceof JsonObject,
                'array' => is_array($value),
                'integer', 'number' => is_int($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array{code: string, path: string}> $errors */
    private function recordError(array &$errors, string $code, bool $probeMode, string|int|null $extra = null, string|int|null $extra2 = null): void
    {
        if ($probeMode) {
            $errors[] = ['code' => $code, 'path' => ''];
            return;
        }
        $path = '';
        foreach ($this->pathSegments as $seg) {
            $path .= is_int($seg) ? '/' . $seg : self::pointer($seg);
        }
        if ($extra !== null) {
            $path .= is_int($extra) ? '/' . $extra : self::pointer($extra);
        }
        if ($extra2 !== null) {
            $path .= is_int($extra2) ? '/' . $extra2 : self::pointer($extra2);
        }
        $errors[] = ['code' => $code, 'path' => $path];
    }

    private function buildFastObjects(): void
    {
        foreach ($this->compiled as $id => $node) {
            if ($node['type'] !== 'object'
                || !$node['unevaluatedFalse']
                || $node['required'] === null
                || $node['properties'] === null
                || $node['ref'] !== null
                || $node['hasConst']
                || $node['enum'] !== null
                || $node['hasAdditional']
                || $node['hasPropertyNames']
                || $node['minProperties'] !== null
                || $node['maxProperties'] !== null
                || $node['lessThan'] !== null
                || $node['allOf'] !== null
                || $node['hasIf']
            ) {
                continue;
            }
            $properties = $node['properties'];
            $required = $node['required'];
            if (count($required) !== count($properties)) {
                continue;
            }
            $spec = [];
            $evaluated = [];
            $ok = true;
            foreach ($required as $name) {
                if (!array_key_exists($name, $properties)) {
                    $ok = false;
                    break;
                }
                $leaf = $this->resolveFastLeaf($properties[$name]);
                if ($leaf === 0) {
                    $ok = false;
                    break;
                }
                $spec[$name] = $leaf;
                $evaluated[$name] = true;
            }
            if ($ok && $spec !== []) {
                $this->fastObjects[$id] = $spec;
                $this->fastObjectsEvaluated[$id] = $evaluated;
            }
        }
    }

    private function resolveFastLeaf(mixed $schema): int
    {
        for ($hops = 0; $hops < 8; $hops++) {
            if (!$schema instanceof JsonObject) {
                return 0;
            }
            $id = spl_object_id($schema);
            if (!isset($this->compiled[$id])) {
                return 0;
            }
            $node = $this->compiled[$id];
            if ($node['ref'] !== null) {
                if ($node['type'] !== null || $node['hasConst'] || $node['enum'] !== null
                    || $node['required'] !== null || $node['properties'] !== null
                    || $node['hasAdditional'] || $node['hasPropertyNames']
                    || $node['minProperties'] !== null || $node['maxProperties'] !== null
                    || $node['lessThan'] !== null || $node['hasItems']
                    || $node['minItems'] !== null || $node['maxItems'] !== null
                    || $node['uniqueItems'] || $node['hasContains']
                    || $node['uniqueBy'] !== null || $node['sortedBy'] !== null
                    || $node['minLength'] !== null || $node['maxLength'] !== null
                    || $node['pattern'] !== null || $node['decimalMax'] !== null
                    || $node['minimum'] !== null || $node['maximum'] !== null
                    || $node['allOf'] !== null || $node['hasIf'] || $node['unevaluatedFalse']
                ) {
                    return 0;
                }
                $schema = $node['ref'][0];
                continue;
            }
            if ($node['hasConst'] || $node['enum'] !== null || $node['allOf'] !== null
                || $node['hasIf'] || $node['decimalMax'] !== null
                || $node['minLength'] !== null || $node['maxLength'] !== null
            ) {
                return 0;
            }
            if ($node['type'] === 'string' && $node['minimum'] === null && $node['maximum'] === null) {
                if ($node['pattern'] === '#^[0-7][0-9A-HJKMNP-TV-Z]{25}$#Du') {
                    return self::LEAF_ULID;
                }
                if ($node['pattern'] === '#^[0-9a-f]{64}$#Du') {
                    return self::LEAF_SHA256;
                }
                return 0;
            }
            if ($node['type'] === 'integer' && $node['pattern'] === null
                && $node['minimum'] === 0 && $node['maximum'] === 4294967295
            ) {
                return self::LEAF_UINT32;
            }
            return 0;
        }
        return 0;
    }

    /**
     * @param array<string, int> $spec
     * @param array<array-key, mixed> $members
     */
    private static function checkFastObject(array $spec, array $members): bool
    {
        if (count($members) !== count($spec)) {
            return false;
        }
        foreach ($spec as $name => $kind) {
            if (!isset($members[$name])) {
                return false;
            }
            $val = $members[$name];
            if ($kind === self::LEAF_ULID) {
                if (!is_string($val) || strlen($val) !== 26 || $val[0] < '0' || $val[0] > '7'
                    || strspn($val, '0123456789ABCDEFGHJKMNPQRSTVWXYZ', 1) !== 25
                ) {
                    return false;
                }
            } elseif ($kind === self::LEAF_SHA256) {
                if (!is_string($val) || strlen($val) !== 64 || strspn($val, '0123456789abcdef') !== 64) {
                    return false;
                }
            } elseif (!is_int($val) || $val < 0 || $val > 4294967295) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<array{code: string, path: string}> $errors
     * @return array<string, true> evaluated member names
     */
    private function evaluate(mixed $schema, mixed $value, string $base, array &$errors, bool $probeMode): array
    {
        if ($schema === true) {
            return [];
        }
        if ($schema === false) {
            $this->recordError($errors, 'forbidden_field', $probeMode);
            return [];
        }
        /** @var JsonObject $schema */
        $schemaId = spl_object_id($schema);
        if ($value instanceof JsonObject && isset($this->fastObjects[$schemaId])) {
            if (self::checkFastObject($this->fastObjects[$schemaId], $value->members())) {
                return $this->fastObjectsEvaluated[$schemaId];
            }
        }
        $node = $this->compiled[$schemaId];
        if ($node['type'] !== null && !self::typeOk($node['type'], $value)) {
            $this->recordError($errors, 'type', $probeMode);
            return [];
        }
        $evaluated = [];
        if ($node['ref'] !== null) {
            [$target, $targetBase] = $node['ref'];
            $evaluated += $this->evaluate($target, $value, $targetBase, $errors, $probeMode);
        }
        if ($node['hasConst'] && !self::jsonEqual($node['const'], $value)) {
            $this->recordError($errors, 'const', $probeMode);
        }
        if ($node['enum'] !== null) {
            if ($node['enumStrings'] !== null) {
                if (!is_string($value) || !isset($node['enumStrings'][$value])) {
                    $this->recordError($errors, 'enum', $probeMode);
                }
            } else {
                $found = false;
                foreach ($node['enum'] as $option) {
                    if (self::jsonEqual($option, $value)) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $this->recordError($errors, 'enum', $probeMode);
                }
            }
        }
        if ($value instanceof JsonObject) {
            $evaluated += $this->object($node, $value, $base, $errors, $probeMode);
        } elseif (is_array($value)) {
            $this->array($node, $value, $base, $errors, $probeMode);
        } elseif (is_string($value)) {
            $this->string($node, $value, $errors, $probeMode);
        } elseif (is_int($value)) {
            if ($node['minimum'] !== null && $value < $node['minimum']) {
                $this->recordError($errors, 'minimum', $probeMode);
            }
            if ($node['maximum'] !== null && $value > $node['maximum']) {
                $this->recordError($errors, 'maximum', $probeMode);
            }
        }
        if ($node['allOf'] !== null) {
            foreach ($node['allOf'] as $child) {
                $evaluated += $this->evaluate($child, $value, $base, $errors, $probeMode);
            }
        }
        if ($node['hasIf']) {
            $probe = [];
            $matched = $this->evaluate($node['if'], $value, $base, $probe, true);
            if ($probe === []) {
                $evaluated += $matched;
                if ($node['hasThen']) {
                    $evaluated += $this->evaluate($node['then'], $value, $base, $errors, $probeMode);
                }
            } elseif ($node['hasElse']) {
                $evaluated += $this->evaluate($node['else'], $value, $base, $errors, $probeMode);
            }
        }
        if ($value instanceof JsonObject && $node['unevaluatedFalse']) {
            foreach ($value->members() as $key => $_) {
                $keyStr = (string) $key;
                if (!isset($evaluated[$keyStr])) {
                    $this->recordError($errors, 'unknown_field', $probeMode, $keyStr);
                }
                $evaluated[$keyStr] = true;
            }
        }
        return $evaluated;
    }

    /**
     * @param array<string, mixed> $node
     * @param list<array{code: string, path: string}> $errors
     * @return array<string, true>
     */
    private function object(array $node, JsonObject $value, string $base, array &$errors, bool $probeMode): array
    {
        $members = $value->members();
        $evaluated = [];
        if ($node['required'] !== null) {
            foreach ($node['required'] as $name) {
                if (!array_key_exists($name, $members)) {
                    $this->recordError($errors, 'required', $probeMode, $name);
                }
            }
        }
        /** @var array<string, mixed>|null $properties */
        $properties = $node['properties'];
        if ($properties !== null) {
            if (count($members) <= count($properties)) {
                foreach ($members as $name => $memberVal) {
                    $nameStr = (string) $name;
                    if (array_key_exists($nameStr, $properties)) {
                        $evaluated[$nameStr] = true;
                        $this->pathSegments[] = $nameStr;
                        $this->evaluate($properties[$nameStr], $memberVal, $base, $errors, $probeMode);
                        array_pop($this->pathSegments);
                    }
                }
            } else {
                foreach ($properties as $name => $child) {
                    if (array_key_exists($name, $members)) {
                        $evaluated[$name] = true;
                        $this->pathSegments[] = $name;
                        $this->evaluate($child, $members[$name], $base, $errors, $probeMode);
                        array_pop($this->pathSegments);
                    }
                }
            }
        }
        if ($node['hasAdditional']) {
            $additional = $node['additional'];
            foreach ($members as $key => $child) {
                $keyStr = (string) $key;
                if ($properties === null || !array_key_exists($keyStr, $properties)) {
                    $evaluated[$keyStr] = true;
                    $this->pathSegments[] = $keyStr;
                    $this->evaluate($additional, $child, $base, $errors, $probeMode);
                    array_pop($this->pathSegments);
                }
            }
        }
        if ($node['hasPropertyNames']) {
            $propNamesSchema = $node['propertyNames'];
            foreach ($members as $key => $_) {
                $keyStr = (string) $key;
                $probe = [];
                $this->evaluate($propNamesSchema, $keyStr, $base, $probe, true);
                if ($probe !== []) {
                    $this->recordError($errors, 'property_name', $probeMode, $keyStr);
                }
            }
        }
        if ($node['minProperties'] !== null && count($members) < $node['minProperties']) {
            $this->recordError($errors, 'min_properties', $probeMode);
        }
        if ($node['maxProperties'] !== null && count($members) > $node['maxProperties']) {
            $this->recordError($errors, 'max_properties', $probeMode);
        }
        if ($node['lessThan'] !== null) {
            $rule = $node['lessThan'];
            foreach ($rule['pairs'] as [$left, $right]) {
                $a = $members[$left] ?? null;
                $b = $members[$right] ?? null;
                if (is_int($a) && is_int($b) && !($rule['orEqual'] ? $a <= $b : $a < $b)) {
                    $this->recordError($errors, $rule['code'], $probeMode, $right);
                }
            }
        }
        return $evaluated;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<array-key, mixed> $value
     * @param list<array{code: string, path: string}> $errors
     */
    private function array(array $node, array $value, string $base, array &$errors, bool $probeMode): void
    {
        if ($node['hasItems']) {
            $itemsSchema = $node['items'];
            $fastSpec = $itemsSchema instanceof JsonObject ? ($this->fastObjects[spl_object_id($itemsSchema)] ?? null) : null;
            if ($fastSpec !== null) {
                foreach ($value as $index => $item) {
                    if ($item instanceof JsonObject && self::checkFastObject($fastSpec, $item->members())) {
                        continue;
                    }
                    $this->pathSegments[] = (int) $index;
                    $this->evaluate($itemsSchema, $item, $base, $errors, $probeMode);
                    array_pop($this->pathSegments);
                }
            } else {
                foreach ($value as $index => $item) {
                    $this->pathSegments[] = (int) $index;
                    $this->evaluate($itemsSchema, $item, $base, $errors, $probeMode);
                    array_pop($this->pathSegments);
                }
            }
        }
        $count = count($value);
        if ($node['minItems'] !== null && $count < $node['minItems']) {
            $this->recordError($errors, 'min_items', $probeMode);
        }
        if ($node['maxItems'] !== null && $count > $node['maxItems']) {
            $this->recordError($errors, 'max_items', $probeMode);
        }
        if ($node['uniqueItems']) {
            $seenItems = [];
            foreach ($value as $index => $item) {
                $signature = is_string($item)
                    ? 's:' . $item
                    : (is_int($item)
                        ? 'i:' . $item
                        : (is_bool($item)
                            ? ($item ? 'b:1' : 'b:0')
                            : ($item === null ? 'n' : 'j:' . Jcs::canonicalize($item))));
                if (isset($seenItems[$signature])) {
                    $this->recordError($errors, 'unique_items', $probeMode, (int) $index);
                } else {
                    $seenItems[$signature] = true;
                }
            }
        }
        if ($node['hasContains']) {
            $containsSchema = $node['contains'];
            $found = false;
            foreach ($value as $item) {
                $probe = [];
                $this->evaluate($containsSchema, $item, $base, $probe, true);
                if ($probe === []) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $this->recordError($errors, 'contains', $probeMode);
            }
        }
        if ($node['uniqueBy'] !== null) {
            $key = $node['uniqueBy'];
            $seen = [];
            foreach ($value as $index => $item) {
                if ($item instanceof JsonObject) {
                    $idVal = $item->get($key);
                    if (is_string($idVal)) {
                        if (isset($seen[$idVal])) {
                            $this->recordError($errors, 'duplicate_identifier', $probeMode, (int) $index, $key);
                        }
                        $seen[$idVal] = true;
                    }
                }
            }
        }
        if ($node['sortedBy'] !== null) {
            /** @var list<string> $keys */
            $keys = $node['sortedBy'];
            $previousMembers = null;
            foreach ($value as $index => $item) {
                if (!$item instanceof JsonObject) {
                    continue;
                }
                $members = $item->members();
                $allStrings = true;
                foreach ($keys as $field) {
                    if (!isset($members[$field]) || !is_string($members[$field])) {
                        $allStrings = false;
                        break;
                    }
                }
                if (!$allStrings) {
                    continue;
                }
                if ($previousMembers !== null) {
                    $cmp = 0;
                    foreach ($keys as $field) {
                        /** @var string $prevVal */
                        $prevVal = $previousMembers[$field];
                        /** @var string $curVal */
                        $curVal = $members[$field];
                        $cmp = strcmp($prevVal, $curVal);
                        if ($cmp !== 0) {
                            break;
                        }
                    }
                    if ($cmp >= 0) {
                        $this->recordError($errors, 'unsorted_members', $probeMode, (int) $index);
                    }
                }
                $previousMembers = $members;
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param list<array{code: string, path: string}> $errors
     */
    private function string(array $node, string $value, array &$errors, bool $probeMode): void
    {
        $minLength = $node['minLength'];
        $maxLength = $node['maxLength'];
        if ($minLength !== null || $maxLength !== null) {
            $byteLen = strlen($value);
            if ($minLength === null && $byteLen <= $maxLength) {
                // UTF-8 codepoint count is always <= byte length.
            } else {
                $length = mb_strlen($value, 'UTF-8');
                if ($minLength !== null && $length < $minLength) {
                    $this->recordError($errors, 'min_length', $probeMode);
                }
                if ($maxLength !== null && $length > $maxLength) {
                    $this->recordError($errors, 'max_length', $probeMode);
                }
            }
        }
        if ($node['pattern'] !== null && preg_match($node['pattern'], $value) !== 1) {
            $this->recordError($errors, 'pattern', $probeMode);
        }
        if ($node['decimalMax'] !== null && $value !== '' && ctype_digit($value)) {
            $valLen = strlen($value);
            $maxLen = $node['decimalMaxLen'];
            if ($valLen > $maxLen || ($valLen === $maxLen && strcmp($value, $node['decimalMax']) > 0)) {
                $this->recordError($errors, 'decimal_out_of_range', $probeMode);
            }
        }
    }
}
