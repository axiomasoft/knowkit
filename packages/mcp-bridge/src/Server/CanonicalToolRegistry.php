<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Bridge\Mcp\Server\Tools\DiscloseEvidenceTool;
use KnowKit\Bridge\Mcp\Server\Tools\NavigateOutlineTool;
use KnowKit\Bridge\Mcp\Server\Tools\ReadUnitsTool;
use KnowKit\Bridge\Mcp\Server\Tools\SearchLayeredTool;
use KnowKit\Bridge\Mcp\Server\Tools\VerifyGroundingTool;
use KnowKit\Domain\Contract\Jcs;
use KnowKit\Port\AccessPolicy;
use KnowKit\Port\Clock;

final class CanonicalToolRegistry
{
    private const FORBIDDEN_BOUNDARY_FIELDS = [
        'tenantId',
        'actorId',
        'scope',
        'grants',
        'hostScopeHash',
    ];

    /** @var array<string, McpTool> */
    private array $tools = [];

    /** @var array<string, array{description: string, inputSchema: array<string, mixed>, name: string}> */
    private array $canonicalDefinitions = [];

    /** @var array<string, string> */
    private array $schemaDigests = [];

    private readonly McpArgumentValidator $validator;

    /**
     * @param list<McpTool> $tools
     */
    public function __construct(array $tools, ?McpArgumentValidator $validator = null)
    {
        $this->validator = $validator ?? new McpArgumentValidator();
        foreach ($tools as $tool) {
            $name = $tool->name();
            if (isset($this->tools[$name])) {
                throw new \InvalidArgumentException('Duplicate MCP tool: ' . $name);
            }
            $schema = $tool->inputSchema();
            $this->assertBoundaryFreeSchema($name, $schema);
            $canonicalSchemaJson = Jcs::canonicalize($schema);
            /** @var array<string, mixed> $canonicalSchema */
            $canonicalSchema = self::canonicalizeKeys($schema);

            $definition = [
                'description' => $tool->description(),
                'inputSchema' => $canonicalSchema,
                'name' => $name,
            ];
            // Validate definition conforms to integer-only JCS without redundant json_decode round-trips.
            Jcs::canonicalize($definition);

            $this->tools[$name] = $tool;
            $this->canonicalDefinitions[$name] = $definition;
            $this->schemaDigests[$name] = hash('sha256', $canonicalSchemaJson);
        }
        ksort($this->tools, SORT_STRING);
        ksort($this->canonicalDefinitions, SORT_STRING);
        ksort($this->schemaDigests, SORT_STRING);
    }

    /** @param list<McpTool> $extraTools */
    public static function withDefaultTools(
        McpBackend $backend,
        ?AccessPolicy $accessPolicy = null,
        ?Clock $clock = null,
        array $extraTools = [],
    ): self {
        return new self([
            new NavigateOutlineTool($backend, $accessPolicy, $clock),
            new SearchLayeredTool($backend, $accessPolicy, $clock),
            new DiscloseEvidenceTool($backend, $accessPolicy, $clock),
            new ReadUnitsTool($backend, $accessPolicy, $clock),
            new VerifyGroundingTool($backend, $accessPolicy, $clock),
            ...$extraTools,
        ]);
    }

    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public function listTools(): array
    {
        return array_values($this->canonicalDefinitions);
    }

    public function schemaDigest(string $toolName): string
    {
        return $this->schemaDigests[$toolName] ?? throw new McpValidationException('unknown_tool', [
            'knowkitCode' => 'unknown_tool',
            'tool' => $toolName,
        ]);
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    public function call(AuthenticatedMcpContext $context, string $toolName, array $arguments): array
    {
        $tool = $this->tools[$toolName] ?? throw new McpValidationException('unknown_tool', [
            'knowkitCode' => 'unknown_tool',
            'tool' => $toolName,
        ]);
        $schema = $this->canonicalDefinitions[$toolName]['inputSchema'];
        $validated = $this->validator->validate($schema, $arguments);

        return $tool->execute($context, $validated);
    }

    /**
     * Recursively orders associative array keys in RFC 8785 (UTF-16BE) order in place without JSON round-trips.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function canonicalizeKeys(array $value): array
    {
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = is_array($item) ? self::canonicalizeKeys($item) : $item;
            }

            return $out;
        }

        $keys = array_map(static fn (int|string $k): string => (string) $k, array_keys($value));
        $encoded = [];
        foreach ($keys as $k) {
            $encoded[$k] = (string) mb_convert_encoding($k, 'UTF-16BE', 'UTF-8');
        }
        usort($keys, static fn (string $a, string $b): int => strcmp($encoded[$a], $encoded[$b]));

        $sorted = [];
        foreach ($keys as $k) {
            $item = $value[$k];
            $sorted[$k] = is_array($item) ? self::canonicalizeKeys($item) : $item;
        }

        return $sorted;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function assertBoundaryFreeSchema(string $toolName, array $schema): void
    {
        if (($schema['additionalProperties'] ?? true) !== false) {
            throw new \InvalidArgumentException('Tool schema must set additionalProperties=false: ' . $toolName);
        }
        $properties = $schema['properties'] ?? [];
        if (is_array($properties)) {
            foreach (self::FORBIDDEN_BOUNDARY_FIELDS as $forbidden) {
                if (array_key_exists($forbidden, $properties)) {
                    throw new \InvalidArgumentException(sprintf(
                        'ARCH-MCP-BOUNDARY violation: tool %s must not expose %s',
                        $toolName,
                        $forbidden,
                    ));
                }
            }
        }
    }
}
