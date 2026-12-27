<?php
declare(strict_types=1);

namespace KnowKit\Application\Chunking;

use KnowKit\Port\SpanSplitter;

/** Default sentence-boundary splitter preserving every canonical byte verbatim. */
final readonly class SentenceSpanSplitter implements SpanSplitter
{
    public function __construct(private string $pattern = '/[^.!?。！？]*[.!?。！？]+\s*|[^.!?。！？]+$/u')
    {
    }

    /** @return list<string> */
    public function split(string $text): array
    {
        if ($text === '') {
            return [];
        }
        if (preg_match_all($this->pattern, $text, $matches) === false) {
            return [$text];
        }
        $sentences = $matches[0];

        return implode('', $sentences) === $text ? $sentences : [$text];
    }
}
