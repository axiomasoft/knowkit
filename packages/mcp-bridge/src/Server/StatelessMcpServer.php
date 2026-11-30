<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Domain\Contract\Jcs;
use KnowKit\Domain\DomainFailure;

/**
 * Stateless MCP JSON-RPC 2.0 server adhering to primary revision `2026-07-28`
 * with bounded `2025-11-25` stateless `initialize` compatibility.
 * Rejects unsupported revisions or invalid header parity fail-closed.
 */
final readonly class StatelessMcpServer
{
    public const PRIMARY_PROTOCOL_VERSION = '2026-07-28';
    public const PROTOCOL_VERSION = self::PRIMARY_PROTOCOL_VERSION;
    public const LEGACY_PROTOCOL_VERSION = '2025-11-25';

    /** @var list<string> */
    public const SUPPORTED_PROTOCOL_VERSIONS = [
        self::PRIMARY_PROTOCOL_VERSION,
        self::LEGACY_PROTOCOL_VERSION,
    ];

    /** @var list<string> */
    public const ALLOWED_CACHE_SCOPES = ['global', 'tenant', 'principal', 'none'];

    /** @var list<string> */
    public const MRTR_RESULT_TYPES = ['complete', 'input_required'];

    public function __construct(
        private McpScopeAuthenticator $authenticator,
        private CanonicalToolRegistry $tools,
        private ResourceTemplateHandler $resources,
        private DirectivePromptHandler $prompts,
        private int $cacheTtlMs = 300000,
        private string $cacheScope = 'tenant',
    ) {
        if ($this->cacheTtlMs < 0) {
            throw new \InvalidArgumentException('cacheTtlMs must be non-negative');
        }
        if (!in_array($this->cacheScope, self::ALLOWED_CACHE_SCOPES, true)) {
            throw new \InvalidArgumentException('cacheScope must be one of: global, tenant, principal, none');
        }
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, string|list<string>> $transportHeaders
     * @return array{status: int, headers: array<string, string>, body: array<string, mixed>}
     */
    public function handleHttp(array $request, array $transportHeaders = []): array
    {
        $response = $this->handle($request, $transportHeaders);
        $status = 200;
        $protocol = self::PRIMARY_PROTOCOL_VERSION;

        if (isset($response['error']) && is_array($response['error'])) {
            $code = (int) ($response['error']['code'] ?? -32603);
            $httpHint = $response['error']['data']['httpStatus'] ?? null;
            $status = is_int($httpHint) ? $httpHint : match ($code) {
                -32020, -32600, -32602 => 400,
                -32001, -32003 => 403,
                -32601 => 404,
                default => 500,
            };
        } elseif (isset($response['result']['protocolVersion']) && is_string($response['result']['protocolVersion'])) {
            $protocol = $response['result']['protocolVersion'];
        } else {
            $headerProto = self::singleHeader($transportHeaders, 'mcp-protocol-version');
            if ($headerProto !== null && in_array($headerProto, self::SUPPORTED_PROTOCOL_VERSIONS, true)) {
                $protocol = $headerProto;
            }
        }

        return [
            'status' => $status,
            'headers' => [
                'Content-Type' => 'application/json',
                'MCP-Protocol-Version' => $protocol,
            ],
            'body' => $response,
        ];
    }

    /**
     * @param array<string, string|list<string>> $transportHeaders
     */
    public function handleJson(string $rawJson, array $transportHeaders = []): string
    {
        try {
            $request = json_decode($rawJson, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($request)) {
                return Jcs::canonicalize($this->errorResponse(null, -32600, 'invalid_request'));
            }

            /** @var array<string, mixed> $request */
            return Jcs::canonicalize($this->handle($request, $transportHeaders));
        } catch (\JsonException) {
            return Jcs::canonicalize($this->errorResponse(null, -32700, 'parse_error'));
        } catch (McpValidationException $violation) {
            return Jcs::canonicalize($this->errorResponse(null, $violation->getCode(), $violation->getMessage(), [
                'knowkitCode' => $violation->getMessage(),
                'field' => $violation->data['field'] ?? null,
            ]));
        }
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, string|list<string>> $transportHeaders
     * @return array<string, mixed>
     */
    public function handle(array $request, array $transportHeaders = []): array
    {
        $id = $request['id'] ?? null;
        if (($request['jsonrpc'] ?? null) !== '2.0' || !is_string($request['method'] ?? null)) {
            return $this->errorResponse($id, -32600, 'invalid_request');
        }

        $method = $request['method'];
        $params = $request['params'] ?? [];
        if (!is_array($params)) {
            return $this->errorResponse($id, -32602, 'invalid_params');
        }

        try {
            $protocolVersion = $this->assertRevisionAndHeaderMatrix($transportHeaders, $method, $params);
            $context = $this->authenticator->authenticate($transportHeaders);

            $result = match ($method) {
                'initialize' => $this->initialize($protocolVersion),
                'server/discover' => $this->discover($context, $protocolVersion),
                'tools/list' => [
                    'tools' => $this->tools->listTools($context),
                    'cache' => $this->cacheHint(),
                ],
                'tools/call' => $this->callTool($context, $params),
                'resources/templates/list' => [
                    'resourceTemplates' => $this->resources->templates(),
                ],
                'resources/list' => [
                    'resources' => $this->resources->list($context),
                ],
                'resources/read' => $this->readResource($context, $params),
                'prompts/list' => [
                    'prompts' => $this->prompts->list($context),
                ],
                'prompts/get' => $this->getPrompt($context, $params),
                default => throw new McpValidationException('method_not_found', ['method' => $method], -32601),
            };

            return [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => $result,
            ];
        } catch (McpValidationException $e) {
            return $this->errorResponse($id, $e->getCode(), $e->knowkitCode, $e->data);
        } catch (DomainFailure $e) {
            return $this->errorResponse($id, -32003, $e->errorCode, [
                'outcome' => $e->outcome->value,
                'knowkitCode' => $e->errorCode,
            ]);
        } catch (\Throwable $e) {
            return $this->errorResponse($id, -32603, 'internal_error', [
                'knowkitCode' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Validate MCP protocol revision and revision-by-method HTTP header parity BEFORE dispatch.
     *
     * @param array<string, string|list<string>> $transportHeaders
     * @param array<string, mixed> $params
     */
    private function assertRevisionAndHeaderMatrix(array $transportHeaders, string $method, array $params): string
    {
        $headerVersion = $this->readOptionalSingleHeader($transportHeaders, 'mcp-protocol-version');
        if ($headerVersion !== null && !in_array($headerVersion, self::SUPPORTED_PROTOCOL_VERSIONS, true)) {
            throw new McpValidationException('unsupported_protocol_version', [
                'knowkitCode' => 'unsupported_protocol_version',
                'protocolVersion' => $headerVersion,
                'supportedVersions' => self::SUPPORTED_PROTOCOL_VERSIONS,
                'httpStatus' => 400,
            ], -32020);
        }

        if ($method === 'initialize' && array_key_exists('protocolVersion', $params) && $params['protocolVersion'] !== null) {
            $requested = $params['protocolVersion'];
            if (!is_string($requested) || !in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true)) {
                throw new McpValidationException('unsupported_protocol_version', [
                    'knowkitCode' => 'unsupported_protocol_version',
                    'protocolVersion' => $requested,
                    'supportedVersions' => self::SUPPORTED_PROTOCOL_VERSIONS,
                    'httpStatus' => 400,
                ], -32020);
            }
            if ($headerVersion !== null && $requested !== $headerVersion) {
                throw new McpValidationException('protocol_version_mismatch', [
                    'knowkitCode' => 'protocol_version_mismatch',
                    'header' => 'MCP-Protocol-Version',
                    'expected' => $headerVersion,
                    'actual' => $requested,
                    'httpStatus' => 400,
                ], -32020);
            }
            $protocolVersion = $requested;
        } else {
            $protocolVersion = $headerVersion ?? self::PRIMARY_PROTOCOL_VERSION;
        }

        $headerMethod = $this->readOptionalSingleHeader($transportHeaders, 'mcp-method');
        $headerName = $this->readOptionalSingleHeader($transportHeaders, 'mcp-name');

        if ($protocolVersion === self::PRIMARY_PROTOCOL_VERSION) {
            if ($headerMethod === null || $headerMethod !== $method) {
                throw new McpValidationException('mcp_method_mismatch', [
                    'knowkitCode' => 'mcp_method_mismatch',
                    'header' => 'Mcp-Method',
                    'expected' => $method,
                    'actual' => $headerMethod,
                    'httpStatus' => 400,
                ], -32020);
            }
            $this->assertMcpNameHeader($method, $params, $headerName, requiredForToolCall: true);
            return $protocolVersion;
        }

        // Legacy stateless 2025-11-25 shim: allows initialize, tools/list, tools/call (etc.)
        // without Mcp-Method/Mcp-Name headers, while enforcing strict parity whenever supplied.
        if ($headerMethod !== null && $headerMethod !== $method) {
            throw new McpValidationException('mcp_method_mismatch', [
                'knowkitCode' => 'mcp_method_mismatch',
                'header' => 'Mcp-Method',
                'expected' => $method,
                'actual' => $headerMethod,
                'httpStatus' => 400,
            ], -32020);
        }
        $this->assertMcpNameHeader($method, $params, $headerName, requiredForToolCall: false);

        return $protocolVersion;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function assertMcpNameHeader(string $method, array $params, ?string $headerName, bool $requiredForToolCall): void
    {
        if ($method !== 'tools/call') {
            if ($headerName !== null) {
                throw new McpValidationException('mcp_name_mismatch', [
                    'knowkitCode' => 'mcp_name_mismatch',
                    'header' => 'Mcp-Name',
                    'expected' => null,
                    'actual' => $headerName,
                    'httpStatus' => 400,
                ], -32020);
            }
            return;
        }

        $bodyName = $params['name'] ?? null;
        if (!is_string($bodyName) || $bodyName === '' || ($requiredForToolCall && $headerName === null) || ($headerName !== null && $headerName !== $bodyName)) {
            throw new McpValidationException('mcp_name_mismatch', [
                'knowkitCode' => 'mcp_name_mismatch',
                'header' => 'Mcp-Name',
                'expected' => is_string($bodyName) && $bodyName !== '' ? $bodyName : null,
                'actual' => $headerName,
                'httpStatus' => 400,
            ], -32020);
        }
    }

    /**
     * @param array<string, string|list<string>> $transportHeaders
     */
    private function readOptionalSingleHeader(array $transportHeaders, string $target): ?string
    {
        $found = [];
        foreach ($transportHeaders as $key => $raw) {
            if (strtolower($key) !== $target) {
                continue;
            }
            $values = is_array($raw) ? $raw : [$raw];
            foreach ($values as $v) {
                $found[] = $v;
            }
        }
        if ($found === []) {
            return null;
        }
        if (count($found) > 1) {
            throw new McpValidationException('duplicate_mcp_header', [
                'knowkitCode' => 'duplicate_mcp_header',
                'header' => $target,
                'httpStatus' => 400,
            ], -32020);
        }
        return $found[0];
    }

    /**
     * @param array<string, string|list<string>> $transportHeaders
     */
    private static function singleHeader(array $transportHeaders, string $target): ?string
    {
        foreach ($transportHeaders as $key => $raw) {
            if (strtolower($key) !== $target) {
                continue;
            }
            $values = is_array($raw) ? $raw : [$raw];
            return count($values) === 1 ? $values[0] : null;
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(string $protocolVersion): array
    {
        return [
            'protocolVersion' => $protocolVersion,
            'stateless' => true,
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'knowkit-mcp',
                'version' => '1.0',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(AuthenticatedMcpContext $context, string $protocolVersion): array
    {
        return [
            'protocolVersion' => $protocolVersion,
            'stateless' => true,
            'cache' => $this->cacheHint(),
            'tools' => $this->tools->listTools($context),
            'resourceTemplates' => $this->resources->templates(),
            'prompts' => $this->prompts->list($context),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(AuthenticatedMcpContext $context, array $params): array
    {
        if (!is_string($params['name'] ?? null) || $params['name'] === '') {
            throw new McpValidationException('invalid_params', ['knowkitCode' => 'invalid_params', 'field' => 'name']);
        }

        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            throw new McpValidationException('invalid_params', ['knowkitCode' => 'invalid_params', 'field' => 'arguments']);
        }

        /** @var array<string, mixed> $arguments */
        $payload = $this->tools->execute($context, $params['name'], $arguments);
        $resultType = $payload['resultType'] ?? 'complete';
        if (!is_string($resultType) || !in_array($resultType, self::MRTR_RESULT_TYPES, true)) {
            throw new McpValidationException('invalid_result_type', [
                'knowkitCode' => 'invalid_result_type',
                'resultType' => $resultType,
            ]);
        }

        return [
            'resultType' => $resultType,
            'content' => [
                [
                    'type' => 'text',
                    'text' => Jcs::canonicalize($payload),
                ],
            ],
            'structuredContent' => $payload,
            'isError' => false,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function readResource(AuthenticatedMcpContext $context, array $params): array
    {
        if (!is_string($params['uri'] ?? null) || $params['uri'] === '') {
            throw new McpValidationException('invalid_params', ['knowkitCode' => 'invalid_params', 'field' => 'uri']);
        }

        return $this->resources->read($context, $params['uri']);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function getPrompt(AuthenticatedMcpContext $context, array $params): array
    {
        if (!is_string($params['name'] ?? null) || $params['name'] === '') {
            throw new McpValidationException('invalid_params', ['knowkitCode' => 'invalid_params', 'field' => 'name']);
        }

        return $this->prompts->get($context, $params['name']);
    }

    /**
     * @return array{cacheScope: string, ttlMs: int}
     */
    private function cacheHint(): array
    {
        return [
            'cacheScope' => $this->cacheScope,
            'ttlMs' => $this->cacheScope === 'none' ? 0 : $this->cacheTtlMs,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function errorResponse(mixed $id, int $code, string $message, array $data = []): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
                'data' => $data,
            ],
        ];
    }
}
