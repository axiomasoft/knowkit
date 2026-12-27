<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Operation;
use KnowKit\Domain\ResourceRef;

/**
 * Custom MCP resource template descriptor enforced through ResourceTemplateHandler's McpPolicyGuard (ARCH-MCP-BOUNDARY).
 */
final readonly class McpResourceTemplate
{
    /** @var list<string> */
    private const RESERVED_KINDS = ['outline', 'digest', 'citation'];

    /**
     * @param \Closure(AuthenticatedMcpContext, string): ResourceRef $resourceFactory
     * @param \Closure(AuthenticatedMcpContext, string, string): array{uri: string, mimeType: string, text: string} $reader
     */
    public function __construct(
        public string $kind,
        public string $name,
        public string $description,
        public string $mimeType,
        public ResolutionTier $tier,
        public Operation $operation,
        public \Closure $resourceFactory,
        public bool $requireDirectRead,
        public \Closure $reader,
        public string $idParam = 'id',
    ) {
        if (preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/D', $kind) !== 1 || in_array($kind, self::RESERVED_KINDS, true)) {
            throw new \InvalidArgumentException('Invalid or reserved custom resource template kind: ' . $kind);
        }
        if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,31}\z/D', $idParam) !== 1) {
            throw new \InvalidArgumentException('Invalid resource template parameter name: ' . $idParam);
        }
        if (trim($name) === '' || strlen($name) > 128) {
            throw new \InvalidArgumentException('Bounded resource template name required');
        }
        if (trim($description) === '' || strlen($description) > 512) {
            throw new \InvalidArgumentException('Bounded resource template description required');
        }
        if (preg_match('/\A[a-z0-9][a-z0-9!#$&^_.+-]{0,63}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,63}\z/iD', $mimeType) !== 1) {
            throw new \InvalidArgumentException('Valid MIME type required');
        }
    }

    /**
     * @return array{uriTemplate: string, name: string, description: string, mimeType: string}
     */
    public function toDescriptor(): array
    {
        return [
            'uriTemplate' => 'knowkit://{instance}/{kb}/' . $this->kind . '/{' . $this->idParam . '}',
            'name' => $this->name,
            'description' => $this->description,
            'mimeType' => $this->mimeType,
        ];
    }
}
