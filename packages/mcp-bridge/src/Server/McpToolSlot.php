<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Server;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Packman Slot `knowkit.mcp.tools` extension contract.
 * Contributed tools are registered into CanonicalToolRegistry under fail-closed boundary lint.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface McpToolSlot
{
    public const SLOT_NAME = 'knowkit.mcp.tools';

    /**
     * @return list<McpTool>
     */
    public function tools(): array;
}
