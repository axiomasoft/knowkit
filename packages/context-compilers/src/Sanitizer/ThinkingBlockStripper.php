<?php
declare(strict_types=1);

namespace KnowKit\ContextCompilers\Sanitizer;

use KnowKit\ContextCompilers\Contracts\HistorySanitizer;

/** Removes thinking/reasoning segments from previous assistant turns without touching answer text. */
final readonly class ThinkingBlockStripper implements HistorySanitizer
{
    /** @var list<string> */
    public const DEFAULT_PART_TYPES = ['thinking', 'redacted_thinking', 'reasoning'];
    /** @var list<string> */
    public const DEFAULT_TAG_NAMES = ['think', 'thinking', 'reasoning'];
    /** @var list<string> */
    public const DEFAULT_ASSISTANT_FIELDS_TO_STRIP = ['reasoning_content', 'thinking'];

    private ?string $tagPattern;

    /**
     * @param list<string> $partTypes
     * @param list<string> $tagNames
     * @param list<string> $assistantFieldsToStrip
     */
    public function __construct(
        private array $partTypes = self::DEFAULT_PART_TYPES,
        private array $tagNames = self::DEFAULT_TAG_NAMES,
        private array $assistantFieldsToStrip = self::DEFAULT_ASSISTANT_FIELDS_TO_STRIP,
    ) {
        foreach ($partTypes as $partType) {
            /** @var mixed $partType */
            if (!is_string($partType) || $partType === '') {
                throw new \InvalidArgumentException('Non-empty thinking part type required');
            }
        }
        foreach ($tagNames as $tagName) {
            /** @var mixed $tagName */
            if (!is_string($tagName) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,31}$/D', $tagName) !== 1) {
                throw new \InvalidArgumentException('Safe thinking tag name required');
            }
        }
        foreach ($assistantFieldsToStrip as $field) {
            /** @var mixed $field */
            if (!is_string($field) || $field === '') {
                throw new \InvalidArgumentException('Non-empty assistant field name required');
            }
        }
        if ($tagNames === []) {
            $this->tagPattern = null;
        } else {
            $quoted = implode('|', array_map(static fn (string $name): string => preg_quote($name, '#'), $tagNames));
            $this->tagPattern = '#<(?:(' . $quoted . ')\b[^>]*>|/(' . $quoted . ')\s*>)#i';
        }
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array<string, mixed>>
     */
    public function sanitize(array $history, bool $enabled): array
    {
        return $this->strip($history, $enabled);
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array<string, mixed>>
     */
    public function strip(array $history, bool $enabled): array
    {
        if (!$enabled) {
            return $history;
        }
        $result = [];
        foreach ($history as $message) {
            if (($message['role'] ?? null) === 'assistant') {
                foreach ($this->assistantFieldsToStrip as $field) {
                    unset($message[$field]);
                }
                if (array_key_exists('content', $message)) {
                    $message['content'] = $this->stripContent($message['content']);
                }
            }
            $result[] = $message;
        }

        return $result;
    }

    private function stripContent(mixed $content): mixed
    {
        $openTags = [];
        if (is_string($content)) {
            return ltrim($this->stripTags($content, $openTags));
        }
        if (!is_array($content)) {
            return $content;
        }
        $parts = [];
        foreach ($content as $part) {
            if (is_array($part) && in_array($part['type'] ?? null, $this->partTypes, true)) {
                continue;
            }
            if (is_array($part)) {
                foreach (['text', 'content'] as $field) {
                    if (isset($part[$field]) && is_string($part[$field])) {
                        $part[$field] = $this->stripTags($part[$field], $openTags);
                    }
                }
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /** @param list<string> $openTags Open tags persist across text parts within the same turn. */
    private function stripTags(string $content, array &$openTags): string
    {
        if ($this->tagPattern === null) {
            return $content;
        }
        $visible = '';
        $offset = 0;
        while (true) {
            $found = preg_match($this->tagPattern, $content, $match, PREG_OFFSET_CAPTURE, $offset);
            if ($found === false) {
                throw new \RuntimeException('Could not parse thinking tags');
            }
            if ($found === 0) {
                return $openTags === [] ? $visible . substr($content, $offset) : $visible;
            }
            [$tag, $start] = $match[0];
            if ($openTags === []) {
                $visible .= substr($content, $offset, $start - $offset);
            }
            if ($match[1][0] !== '') {
                if (!str_ends_with($tag, '/>')) {
                    $openTags[] = strtolower($match[1][0]);
                }
            } elseif ($openTags === []) {
                $visible .= $tag;
            } elseif (end($openTags) === strtolower($match[2][0])) {
                array_pop($openTags);
            }
            $offset = $start + strlen($tag);
        }
    }
}
