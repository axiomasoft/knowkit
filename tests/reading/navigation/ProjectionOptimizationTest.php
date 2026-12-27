<?php

declare(strict_types=1);

namespace KnowKit\Tests\Reading\Navigation;

use KnowKit\Adapter\Intl\NfdNormalizerAdapter;
use KnowKit\Application\SourceNavigation\WhitespaceProjection;
use KnowKit\Domain\Navigation\Projection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[Group('reading:navigation')]
final class ProjectionOptimizationTest extends TestCase
{
    public function testRunAndIdentityProjectionsMatchPerCodepointProjectionForAllOffsetPairs(): void
    {
        $samples = [
            '',
            'hello world',
            "hello\t\n  world",
            "前😀\u{00A0}\u{2003}café  e\u{0301}\nend",
            'A-12—B',
        ];
        $ws = new WhitespaceProjection();
        foreach ($samples as $sample) {
            $compact = $ws->project($sample);
            $reference = $this->referenceWhitespaceProjection($sample);
            self::assertSame($reference->text, $compact->text);

            $len = strlen($compact->text);
            for ($s = -1; $s <= $len + 1; $s++) {
                for ($e = -1; $e <= $len + 1; $e++) {
                    self::assertSame(
                        $reference->canonicalInterval($s, $e),
                        $compact->canonicalInterval($s, $e),
                        sprintf('Mismatch for sample=%s range=[%d,%d]', json_encode($sample), $s, $e),
                    );
                }
            }
        }
    }

    public function testIdentityProjectionMatchesPerCodepointAndStaysConstantMemory(): void
    {
        $sample = "Alpha 123\nBeta";
        $identity = Projection::identity($sample);
        $map = '';
        for ($i = 0, $n = strlen($sample); $i < $n; $i++) {
            $map .= pack('N4', $i, $i + 1, $i, $i + 1);
        }
        $reference = new Projection($sample, $map);
        for ($s = -1; $s <= strlen($sample) + 1; $s++) {
            for ($e = -1; $e <= strlen($sample) + 1; $e++) {
                self::assertSame($reference->canonicalInterval($s, $e), $identity->canonicalInterval($s, $e));
            }
        }

        // 1 MiB pure-ASCII string: previously allocated 16 MiB packed map in NfdNormalizerAdapter.
        $largeAscii = str_repeat('abcdefghij ', 100_000);
        $before = memory_get_usage(false);
        $wsProj = (new WhitespaceProjection())->project($largeAscii);
        $adapter = new NfdNormalizerAdapter();
        $nfdProj = $adapter->readiness() === 'ready' ? $adapter->project($largeAscii) : Projection::identity($largeAscii);
        $delta = memory_get_usage(false) - $before;

        self::assertSame([0, strlen($largeAscii)], $wsProj->canonicalInterval(0, strlen($largeAscii)));
        self::assertSame([11, 21], $nfdProj->canonicalInterval(11, 21));
        self::assertLessThan(6 * 1024 * 1024, $delta);
    }

    private function referenceWhitespaceProjection(string $text): Projection
    {
        $pattern = '/\G(([\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+)|([^\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+))/u';
        $projected = '';
        $map = '';
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length && preg_match($pattern, $text, $match, 0, $offset) === 1) {
            $original = $match[0];
            $end = $offset + strlen($original);
            if (($match[2] ?? '') !== '') {
                $start = strlen($projected);
                $projected .= ' ';
                $map .= pack('N4', $start, strlen($projected), $offset, $end);
            } else {
                $pStart = strlen($projected);
                $projected .= $original;
                $idx = 0;
                $run = strlen($original);
                while ($idx < $run) {
                    $b = ord($original[$idx]);
                    $w = $b < 0x80 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4));
                    $map .= pack('N4', $pStart, $pStart + $w, $offset + $idx, $offset + $idx + $w);
                    $pStart += $w;
                    $idx += $w;
                }
            }
            $offset = $end;
        }

        return new Projection($projected, $map);
    }
}
