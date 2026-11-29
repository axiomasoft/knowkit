<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Bridge\Mcp\Server\Tools\DiscloseEvidenceTool;
use KnowKit\Bridge\Mcp\Server\Tools\NavigateOutlineTool;
use KnowKit\Bridge\Mcp\Server\Tools\ReadUnitsTool;
use KnowKit\Bridge\Mcp\Server\Tools\SearchLayeredTool;
use KnowKit\Bridge\Mcp\Server\Tools\VerifyGroundingTool;
use KnowKit\Contracts\EvidenceAclChecker;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\Outcome;
use KnowKit\Port\AccessPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Registry and fail-closed validator for MCP tools exposed on Packman Slot `knowkit.mcp.tools`.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
final class CanonicalToolRegistry
{
    public const TOOL_SLOT = McpToolSlot::SLOT_NAME;

    /**
     * Normalized lowercase alphanumeric identifiers forbidden anywhere in schemas or arguments.
     * Covers camelCase and snake_case forms: tenantId/tenant_id, accountId/account_id,
     * companyId/company_id, actorId/actor_id, activeRoleId/active_role_id, scope, grants,
     * and hostScopeHash/host_scope_hash.
     */
    private const FORBIDDEN_BOUNDARY_CANONICAL = [
        'tenantid',
        'accountid',
        'companyid',
        'actorid',
        'activeroleid',
        'scope',
        'grants',
        'hostscopehash',
    ];

    /** @var array<string, McpTool> */
    private array $tools = [];

    /** @var array<string, array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool>}> */
    private array $canonicalDefinitions = [];

    /**
     * @param iterable<McpTool> $slotTools Additional validated tools contributed via slot `knowkit.mcp.tools`
     */
    public static function withDefaultTools(
        McpBackend $backend,
        ?AccessPolicy $accessPolicy = null,
        ?EvidenceAclChecker $aclChecker = null,
        iterable $slotTools = [],
    ): self {
        $registry = new self();
        $registry->register(new NavigateOutlineTool($backend, $accessPolicy));
        $registry->register(new SearchLayeredTool($backend, $accessPolicy));
        $registry->register(new DiscloseEvidenceTool($backend, $accessPolicy, $aclChecker));
        $registry->register(new ReadUnitsTool($backend, $accessPolicy, $aclChecker));
        $registry->register(new VerifyGroundingTool($backend, $accessPolicy));
        foreach ($slotTools as $tool) {
            $registry->register($tool);
        }

        return $registry;
    }

    public function register(McpTool $tool): void
    {
        $name = $tool->name();
        if (isset($this->tools[$name])) {
            throw new \InvalidArgumentException('Duplicate tool registration: ' . $name);
        }

        $schema = $tool->inputSchema();
        $this->assertBoundaryFreeSchema($name, $schema);
        /** @var array<string, mixed> $sortedSchema */
        $sortedSchema = json_decode(Jcs::canonicalize($schema), true, 64, JSON_THROW_ON_ERROR);

        $annotations = $tool instanceof McpToolWithAnnotations
            ? $tool->annotations()
            : [
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
            ];

        $this->tools[$name] = $tool;
        $this->canonicalDefinitions[$name] = [
            'name' => $name,
            'description' => $tool->description(),
            'inputSchema' => $sortedSchema,
            'annotations' => $annotations,
        ];
        ksort($this->canonicalDefinitions);
    }

    public function schemaDigest(string $toolName): string
    {
        $def = $this->canonicalDefinitions[$toolName] ?? throw new McpValidationException('unknown_tool', [
            'knowkitCode' => 'unknown_tool',
            'tool' => $toolName,
        ]);

        return hash('sha256', Jcs::canonicalize($def['inputSchema']));
    }

    public function registerSlot(McpToolSlot $slot): void
    {
        foreach ($slot->tools() as $tool) {
            $this->register($tool);
        }
    }

    /**
     * Dual-narrowing: when an AuthenticatedMcpContext is provided, tools outside the
     * caller's disclosure mode or authorization policy are omitted from discovery.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool>}>
     */
    public function listTools(?AuthenticatedMcpContext $context = null): array
    {
        $visible = [];
        foreach ($this->canonicalDefinitions as $name => $definition) {
            if ($context !== null && !$this->isToolPermittedForContext($this->tools[$name], $context)) {
                continue;
            }
            $visible[] = $definition;
        }

        return $visible;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function execute(AuthenticatedMcpContext $context, string $toolName, array $arguments): array
    {
        $tool = $this->tools[$toolName] ?? throw new McpValidationException('unknown_tool', [
            'knowkitCode' => 'unknown_tool',
            'tool' => $toolName,
        ]);

        if (!$this->isToolPermittedForContext($tool, $context)) {
            $code = $toolName === 'knowkit.read_units' && !$context->disclosureMode->allowsDirectRead()
                ? 'verbatim_disclosure_forbidden'
                : 'disclosure_tier_forbidden';
            throw new DomainFailure(Outcome::Denied, $code);
        }

        $schema = $this->canonicalDefinitions[$toolName]['inputSchema'];
        $this->validateArguments($toolName, $schema, $arguments);

        return $tool->execute($context, $arguments);
    }

    private function isToolPermittedForContext(McpTool $tool, AuthenticatedMcpContext $context): bool
    {
        if ($tool->name() === 'knowkit.disclose_evidence' && $context->disclosureMode === DisclosureMode::IndexOnly) {
            return false;
        }
        if ($tool instanceof McpToolAuthorization && !$tool->isPermitted($context)) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $arguments
     */
    public function validateArguments(string $toolName, array $schema, array $arguments): void
    {
        $this->canonicalDefinitions[$toolName] ?? throw new McpValidationException('unknown_tool', [
            'knowkitCode' => 'unknown_tool',
            'tool' => $toolName,
        ]);

        // Recursive boundary and float rejection before schema property checks.
        $this->assertSafeArgumentTree($arguments);

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($arguments as $field => $value) {
            if (!is_string($field) || !array_key_exists($field, $properties)) {
                throw new McpValidationException('unknown_field', [
                    'knowkitCode' => 'unknown_field',
                    'field' => (string) $field,
                ]);
            }
        }

        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach ($required as $reqField) {
            if (is_string($reqField) && !array_key_exists($reqField, $arguments)) {
                throw new McpValidationException('missing_required_field', [
                    'knowkitCode' => 'missing_required_field',
                    'field' => $reqField,
                ]);
            }
        }

        foreach ($arguments as $field => $value) {
            if (!is_array($properties[$field] ?? null)) {
                continue;
            }
            $this->validateProperty((string) $field, $properties[$field], $value);
        }
    }

    private function assertSafeArgumentTree(mixed $value, int $depth = 0): void
    {
        if ($depth > 32) {
            throw new McpValidationException('invalid_argument_depth', [
                'knowkitCode' => 'invalid_argument_depth',
            ]);
        }
        if (is_float($value)) {
            throw new McpValidationException('non_integer_number', [
                'knowkitCode' => 'non_integer_number',
                'field' => '',
            ]);
        }
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $key => $entry) {
            if (is_string($key) && self::isForbiddenBoundaryKey($key)) {
                throw new McpValidationException('unknown_field', [
                    'knowkitCode' => 'unknown_field',
                    'field' => $key,
                ]);
            }
            if (is_float($entry)) {
                throw new McpValidationException('non_integer_number', [
                    'knowkitCode' => 'non_integer_number',
                    'field' => is_string($key) ? $key : (string) $key,
                ]);
            }
            $this->assertSafeArgumentTree($entry, $depth + 1);
        }
    }

    /**
     * @param array<string, mixed> $propSchema
     */
    private function validateProperty(string $field, array $propSchema, mixed $value): void
    {
        $type = $propSchema['type'] ?? 'string';
        if ($type === 'string') {
            if (!is_string($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new McpValidationException('invalid_utf8', ['knowkitCode' => 'invalid_utf8', 'field' => $field]);
            }
            $len = mb_strlen($value, 'UTF-8');
            if (isset($propSchema['minLength']) && $len < (int) $propSchema['minLength']) {
                throw new McpValidationException('invalid_length', ['knowkitCode' => 'invalid_length', 'field' => $field]);
            }
            if (isset($propSchema['maxLength']) && $len > (int) $propSchema['maxLength']) {
                throw new McpValidationException('invalid_length', ['knowkitCode' => 'invalid_length', 'field' => $field]);
            }
            if (isset($propSchema['pattern'])) {
                $pattern = '/' . str_replace('/', '\\/', (string) $propSchema['pattern']) . '/u';
                if (preg_match($pattern, $value) !== 1) {
                    throw new McpValidationException('invalid_pattern', ['knowkitCode' => 'invalid_pattern', 'field' => $field]);
                }
            }
            if (isset($propSchema['enum']) && is_array($propSchema['enum']) && !in_array($value, $propSchema['enum'], true)) {
                throw new McpValidationException('invalid_enum', ['knowkitCode' => 'invalid_enum', 'field' => $field]);
            }
            return;
        }

        if ($type === 'integer') {
            if (!is_int($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            if (isset($propSchema['minimum']) && $value < (int) $propSchema['minimum']) {
                throw new McpValidationException('out_of_range', ['knowkitCode' => 'out_of_range', 'field' => $field]);
            }
            if (isset($propSchema['maximum']) && $value > (int) $propSchema['maximum']) {
                throw new McpValidationException('out_of_range', ['knowkitCode' => 'out_of_range', 'field' => $field]);
            }
            return;
        }

        if ($type === 'boolean') {
            if (!is_bool($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            return;
        }

        if ($type === 'array') {
            if (!is_array($value) || !array_is_list($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            $count = count($value);
            if (isset($propSchema['minItems']) && $count < (int) $propSchema['minItems']) {
                throw new McpValidationException('invalid_items_count', ['knowkitCode' => 'invalid_items_count', 'field' => $field]);
            }
            if (isset($propSchema['maxItems']) && $count > (int) $propSchema['maxItems']) {
                throw new McpValidationException('invalid_items_count', ['knowkitCode' => 'invalid_items_count', 'field' => $field]);
            }
            if (isset($propSchema['items']) && is_array($propSchema['items'])) {
                foreach ($value as $idx => $item) {
                    $this->validateProperty($field . '[' . $idx . ']', $propSchema['items'], $item);
                }
            }
            return;
        }

        if ($type === 'object') {
            if (!is_array($value)) {
                throw new McpValidationException('invalid_type', ['knowkitCode' => 'invalid_type', 'field' => $field]);
            }
            $nestedProps = is_array($propSchema['properties'] ?? null) ? $propSchema['properties'] : [];
            if (($propSchema['additionalProperties'] ?? true) === false) {
                foreach ($value as $nestedKey => $_) {
                    if (!is_string($nestedKey) || !array_key_exists($nestedKey, $nestedProps)) {
                        throw new McpValidationException('unknown_field', [
                            'knowkitCode' => 'unknown_field',
                            'field' => $nestedKey,
                        ]);
                    }
                }
            }
            $nestedReq = is_array($propSchema['required'] ?? null) ? $propSchema['required'] : [];
            foreach ($nestedReq as $reqKey) {
                if (is_string($reqKey) && !array_key_exists($reqKey, $value)) {
                    throw new McpValidationException('missing_required_field', [
                        'knowkitCode' => 'missing_required_field',
                        'field' => $field . '.' . $reqKey,
                    ]);
                }
            }
            foreach ($value as $nestedKey => $nestedVal) {
                if (is_string($nestedKey) && isset($nestedProps[$nestedKey]) && is_array($nestedProps[$nestedKey])) {
                    $this->validateProperty($field . '.' . $nestedKey, $nestedProps[$nestedKey], $nestedVal);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function assertBoundaryFreeSchema(string $toolName, array $schema): void
    {
        if (($schema['additionalProperties'] ?? true) !== false) {
            throw new \InvalidArgumentException('Tool schema must set additionalProperties=false: ' . $toolName);
        }

        $this->assertSafeSchemaNode($toolName, $schema);
    }

    private function assertSafeSchemaNode(string $toolName, mixed $node, int $depth = 0): void
    {
        if ($depth > 32) {
            throw new \InvalidArgumentException('Tool schema nesting limit exceeded: ' . $toolName);
        }
        if (!is_array($node)) {
            return;
        }
        $type = $node['type'] ?? null;
        if ($type === 'number' || (is_array($type) && in_array('number', $type, true))) {
            throw new \InvalidArgumentException('Tool schema must not declare float type "number": ' . $toolName);
        }
        foreach (['properties', '$defs', 'definitions', 'patternProperties'] as $mapKey) {
            if (isset($node[$mapKey]) && is_array($node[$mapKey])) {
                foreach ($node[$mapKey] as $propName => $childSchema) {
                    if (is_string($propName) && self::isForbiddenBoundaryKey($propName)) {
                        throw new \InvalidArgumentException(
                            'Tool schema cannot expose host boundary field "' . $propName . '": ' . $toolName
                        );
                    }
                    if (is_array($childSchema)
                        && (($childSchema['type'] ?? null) === 'object' || isset($childSchema['properties']))
                        && ($childSchema['additionalProperties'] ?? true) !== false) {
                        throw new \InvalidArgumentException(
                            'Nested object schema must set additionalProperties=false: ' . $toolName . '.' . (string) $propName
                        );
                    }
                    $this->assertSafeSchemaNode($toolName, $childSchema, $depth + 1);
                }
            }
        }
        foreach (['items', 'additionalProperties', 'not', 'if', 'then', 'else'] as $singleKey) {
            if (isset($node[$singleKey]) && is_array($node[$singleKey])) {
                $this->assertSafeSchemaNode($toolName, $node[$singleKey], $depth + 1);
            }
        }
        foreach (['anyOf', 'allOf', 'oneOf', 'prefixItems'] as $listKey) {
            if (isset($node[$listKey]) && is_array($node[$listKey])) {
                foreach ($node[$listKey] as $branch) {
                    $this->assertSafeSchemaNode($toolName, $branch, $depth + 1);
                }
            }
        }
    }

    public static function isForbiddenBoundaryKey(string $key): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
        return in_array($normalized, self::FORBIDDEN_BOUNDARY_CANONICAL, true);
    }
}
