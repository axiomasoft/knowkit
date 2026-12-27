<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

/** Strict integer-only JSON-schema validator for MCP tool arguments (string, integer, boolean, array, object). */
final readonly class McpArgumentValidator
{
    /**
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    public function validate(array $schema, array $arguments): array
    {
        return $this->validateObject('', $schema, $arguments);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    private function validateObject(string $prefix, array $schema, array $arguments): array
    {
        /** @var array<string, array<string, mixed>> $properties */
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        /** @var list<string> $required */
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $additionalProperties = $schema['additionalProperties'] ?? true;

        foreach ($arguments as $key => $value) {
            $keyStr = (string) $key;
            $fieldPath = $prefix === '' ? $keyStr : $prefix . '.' . $keyStr;
            if ($additionalProperties === false && !array_key_exists($keyStr, $properties)) {
                throw new McpValidationException('unknown_field', [
                    'knowkitCode' => 'unknown_field',
                    'field' => $fieldPath,
                ]);
            }
            if (is_float($value)) {
                throw new McpValidationException('non_integer_number', [
                    'knowkitCode' => 'non_integer_number',
                    'field' => $fieldPath,
                ]);
            }
        }

        foreach ($required as $reqField) {
            if (!array_key_exists($reqField, $arguments)) {
                $fieldPath = $prefix === '' ? $reqField : $prefix . '.' . $reqField;
                throw new McpValidationException('missing_required_field', [
                    'knowkitCode' => 'missing_required_field',
                    'field' => $fieldPath,
                ]);
            }
        }

        $validated = [];
        foreach ($arguments as $key => $value) {
            $keyStr = (string) $key;
            $fieldPath = $prefix === '' ? $keyStr : $prefix . '.' . $keyStr;
            if (isset($properties[$keyStr])) {
                $value = $this->validateValue($fieldPath, $value, $properties[$keyStr]);
            }
            $validated[$keyStr] = $value;
        }

        return $validated;
    }

    /**
     * @param array<string, mixed> $propSchema
     */
    private function validateValue(string $field, mixed $value, array $propSchema): mixed
    {
        if (is_float($value)) {
            throw new McpValidationException('non_integer_number', [
                'knowkitCode' => 'non_integer_number',
                'field' => $field,
            ]);
        }

        $type = $propSchema['type'] ?? null;
        if ($type === 'string') {
            if (!is_string($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            if (preg_match('//u', $value) !== 1) {
                throw new McpValidationException('invalid_utf8', ['knowkitCode' => 'invalid_utf8', 'field' => $field]);
            }
            $len = mb_strlen($value, 'UTF-8');
            if (isset($propSchema['minLength']) && is_int($propSchema['minLength']) && $len < $propSchema['minLength']) {
                throw new McpValidationException('invalid_length', ['knowkitCode' => 'invalid_length', 'field' => $field]);
            }
            if (isset($propSchema['maxLength']) && is_int($propSchema['maxLength']) && $len > $propSchema['maxLength']) {
                throw new McpValidationException('invalid_length', ['knowkitCode' => 'invalid_length', 'field' => $field]);
            }
            if (isset($propSchema['pattern']) && is_string($propSchema['pattern'])) {
                if (preg_match('/' . str_replace('/', '\/', $propSchema['pattern']) . '/D', $value) !== 1) {
                    throw new McpValidationException('invalid_pattern', ['knowkitCode' => 'invalid_pattern', 'field' => $field]);
                }
            }
            if (isset($propSchema['enum']) && is_array($propSchema['enum']) && !in_array($value, $propSchema['enum'], true)) {
                throw new McpValidationException('invalid_enum', ['knowkitCode' => 'invalid_enum', 'field' => $field]);
            }

            return $value;
        }

        if ($type === 'integer') {
            if (!is_int($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            if (isset($propSchema['minimum']) && is_int($propSchema['minimum']) && $value < $propSchema['minimum']) {
                throw new McpValidationException('out_of_range', ['knowkitCode' => 'out_of_range', 'field' => $field]);
            }
            if (isset($propSchema['maximum']) && is_int($propSchema['maximum']) && $value > $propSchema['maximum']) {
                throw new McpValidationException('out_of_range', ['knowkitCode' => 'out_of_range', 'field' => $field]);
            }

            return $value;
        }

        if ($type === 'boolean') {
            if (!is_bool($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }

            return $value;
        }

        if ($type === 'array') {
            if (!is_array($value) || !array_is_list($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            $count = count($value);
            if (isset($propSchema['minItems']) && is_int($propSchema['minItems']) && $count < $propSchema['minItems']) {
                throw new McpValidationException('invalid_items_count', ['knowkitCode' => 'invalid_items_count', 'field' => $field]);
            }
            if (isset($propSchema['maxItems']) && is_int($propSchema['maxItems']) && $count > $propSchema['maxItems']) {
                throw new McpValidationException('invalid_items_count', ['knowkitCode' => 'invalid_items_count', 'field' => $field]);
            }
            if (isset($propSchema['items']) && is_array($propSchema['items'])) {
                /** @var array<string, mixed> $itemSchema */
                $itemSchema = $propSchema['items'];
                $validatedItems = [];
                foreach ($value as $idx => $item) {
                    $validatedItems[] = $this->validateValue($field . '[' . $idx . ']', $item, $itemSchema);
                }

                return $validatedItems;
            }

            return $value;
        }

        if ($type === 'object') {
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }

            return $this->validateObject($field, $propSchema, $value);
        }

        return $value;
    }
}
