<?php
declare(strict_types=1);

namespace KnowKit\Port;

/** Splits text into ordered contiguous segments without trimming or dropping bytes. */
interface SpanSplitter
{
    /** @return list<string> */
    public function split(string $text): array;
}
