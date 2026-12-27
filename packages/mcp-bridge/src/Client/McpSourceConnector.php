<?php
declare(strict_types=1);

namespace KnowKit\Bridge\Mcp\Client;

use KnowKit\Domain\AdapterId;
use KnowKit\Domain\Capability;
use KnowKit\Domain\ConnectorCapabilities;
use KnowKit\Domain\ConnectorRequest;
use KnowKit\Domain\Contract\HashDomain;
use KnowKit\Domain\CrawlItem;
use KnowKit\Domain\CrawlSnapshot;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Fingerprint;
use KnowKit\Domain\Scope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\Sources\InventoryReceipt;
use KnowKit\Domain\Sources\VerifiedDownload;
use KnowKit\Domain\Uint64;
use KnowKit\Domain\UtcInstant;
use KnowKit\Port\Clock;
use KnowKit\Port\SourceConnector;

final readonly class McpSourceConnector implements SourceConnector
{
    public const DEFAULT_MAX_PAGES = 1000;

    public function __construct(
        private AdapterId $connectorId,
        private McpTransport $transport,
        private int $maxDownloadBytes = 8388608,
        private int $maxPages = self::DEFAULT_MAX_PAGES,
        private ?Clock $clock = null,
    ) {
        if ($maxDownloadBytes < 1 || $maxDownloadBytes > 67108864) {
            throw new \InvalidArgumentException('maxDownloadBytes must be between 1 and 67108864');
        }
        if ($maxPages < 1 || $maxPages > 100000) {
            throw new \InvalidArgumentException('maxPages must be between 1 and 100000');
        }
    }

    public function describe(): ConnectorCapabilities
    {
        return new ConnectorCapabilities(
            [Capability::CompleteInventory],
            ['source-inventory-1.0'],
        );
    }

    public function inventory(Scope $scope, ConnectorRequest $request): CrawlSnapshot
    {
        $serverId = $request->sourceNamespace;
        $cursor = null;
        $pinnedRevision = '';
        $items = [];
        $verifiedDownloads = [];
        $failures = [];
        $fullTree = true;
        $allPages = true;
        $capped = false;

        $seenCursors = [];
        $pageCount = 0;
        try {
            do {
                if (++$pageCount > $this->maxPages) {
                    $allPages = false;
                    $capped = true;
                    $failures[] = 'pagination_incomplete';
                    break;
                }
                if ($cursor !== null) {
                    if (isset($seenCursors[$cursor])) {
                        $allPages = false;
                        $failures[] = 'pagination_incomplete';
                        break;
                    }
                    $seenCursors[$cursor] = true;
                }
                $page = $this->fetchPage($serverId, $request->selector, $cursor);
                if ($pinnedRevision === '') {
                    $pinnedRevision = (string) ($page['pinnedRevision'] ?? 'rev-0');
                }
                if (isset($page['capped']) && $page['capped'] === true) {
                    $capped = true;
                }
                if (!is_array($page['resources'] ?? null) || !array_is_list($page['resources'])) {
                    $fullTree = false;
                    $failures[] = 'inventory_incomplete';
                    $rawResources = [];
                } else {
                    $rawResources = $page['resources'];
                }

                foreach ($rawResources as $resource) {
                    if (!is_array($resource)) {
                        $fullTree = false;
                        $failures[] = 'inventory_incomplete';
                        continue;
                    }
                    $downloaded = $this->downloadItem($serverId, $resource, $pinnedRevision);
                    $items[] = $downloaded['item'];
                    if ($downloaded['verified'] !== null) {
                        $verifiedDownloads[] = $downloaded['verified'];
                    }
                    if ($downloaded['failure'] !== null) {
                        $fullTree = false;
                        $failures[] = $downloaded['failure'];
                    }
                }

                $nextCursor = $page['nextCursor'] ?? null;
                $cursor = is_string($nextCursor) && $nextCursor !== '' ? $nextCursor : null;
            } while ($cursor !== null);
        } catch (\Throwable) {
            $allPages = false;
            $failures[] = 'pagination_incomplete';
        }

        return $this->sealSnapshot(
            $scope,
            $request->sourceNamespace,
            $pinnedRevision === '' ? 'rev-0' : $pinnedRevision,
            $items,
            $verifiedDownloads,
            $failures,
            $fullTree,
            $allPages,
            $capped,
        );
    }

    /** @return array<string, mixed> */
    private function fetchPage(string $serverId, string $selector, ?string $cursor): array
    {
        $params = ['selector' => $selector];
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }

        return $this->transport->call($serverId, 'resources/list', $params);
    }

    /**
     * @param array<array-key, mixed> $resource
     * @return array{item: CrawlItem, verified: ?VerifiedDownload, failure: ?string}
     */
    private function downloadItem(string $serverId, array $resource, string $pinnedRevision): array
    {
        $originKey = (string) ($resource['originKey'] ?? ($resource['uri'] ?? ''));
        $logicalPath = (string) ($resource['logicalPath'] ?? $originKey);
        $uri = (string) ($resource['uri'] ?? $originKey);
        $expectedSha256 = (string) ($resource['sha256'] ?? str_repeat('0', 64));
        $expectedBytes = (string) ($resource['byteLength'] ?? '0');
        $itemRevision = (string) ($resource['immutableRevision'] ?? $pinnedRevision);

        $candidateItem = new CrawlItem(
            $originKey,
            $logicalPath,
            $pinnedRevision,
            new Sha256($expectedSha256),
            new Uint64($expectedBytes),
            'verified',
        );

        try {
            $readResponse = $this->transport->call($serverId, 'resources/read', [
                'uri' => $uri,
                'revision' => $itemRevision,
            ]);
            $bytes = (string) ($readResponse['content'] ?? '');
            $readRevision = (string) ($readResponse['revision'] ?? $itemRevision);
            $verified = VerifiedDownload::verify(
                $candidateItem,
                $readRevision,
                $bytes,
                $this->maxDownloadBytes,
            );

            return ['item' => $candidateItem, 'verified' => $verified, 'failure' => null];
        } catch (DomainFailure $failure) {
            return [
                'item' => new CrawlItem(
                    $originKey,
                    $logicalPath,
                    $pinnedRevision,
                    new Sha256($expectedSha256),
                    new Uint64($expectedBytes),
                    'failed',
                ),
                'verified' => null,
                'failure' => $failure->errorCode,
            ];
        } catch (\Throwable) {
            return [
                'item' => new CrawlItem(
                    $originKey,
                    $logicalPath,
                    $pinnedRevision,
                    new Sha256($expectedSha256),
                    new Uint64($expectedBytes),
                    'unavailable',
                ),
                'verified' => null,
                'failure' => 'download_transport_error',
            ];
        }
    }

    /**
     * @param list<CrawlItem> $items
     * @param list<VerifiedDownload> $verifiedDownloads
     * @param list<string> $failures
     */
    private function sealSnapshot(
        Scope $scope,
        string $sourceNamespace,
        string $pinnedRevision,
        array $items,
        array $verifiedDownloads,
        array $failures,
        bool $fullTree,
        bool $allPages,
        bool $capped,
    ): CrawlSnapshot {
        $uniqueFailures = array_values(array_unique($failures));
        $complete = $fullTree && $allPages && !$capped;
        $placeholderDigest = new Fingerprint(HashDomain::ResourceInventory->digest([
            'connectorId' => $this->connectorId->value,
            'pinnedRevision' => $pinnedRevision,
        ]));

        $snapshot = new CrawlSnapshot(
            $this->connectorId,
            $sourceNamespace,
            $pinnedRevision,
            $complete,
            $items,
            $uniqueFailures,
            0,
            $placeholderDigest,
            $this->clock !== null ? $this->clock->now() : new UtcInstant(gmdate('Y-m-d\TH:i:s\Z')),
        );

        return InventoryReceipt::seal(
            $scope,
            $snapshot,
            $verifiedDownloads,
            $fullTree,
            $allPages,
            $capped,
        );
    }
}
