<?php

declare(strict_types=1);

namespace KnowKit\TrainingExport\Adapter;

use KnowKit\Domain\{DomainFailure, Outcome, ProfileId};
use KnowKit\TrainingExport\Port\PiiRedactor;

final readonly class StrictRegexPiiRedactor implements PiiRedactor
{
    // Only an explicitly labelled lesson ID is exempt from the bare passport rule.
    private const BARE_PASSPORT = '/\b(?:урок|lesson)\h+\d{2}\h\d{2}\h\d{6}\b(*SKIP)(*F)|\b\d{2}\s\d{2}\s\d{6}\b/ui';

    private const REDACT_RULES = [
        // Private keys / PEM headers
        '/-----BEGIN [A-Z0-9 ]+PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]+PRIVATE KEY-----/' => '[REDACTED_KEY]',
        // JWT tokens (three base64url segments starting with eyJ)
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => '[REDACTED_JWT]',
        // API keys & bearer tokens
        '/\b(?:sk|pk|rk)-(?:live-|test-|proj-)?[A-Za-z0-9_-]{16,}\b/' => '[REDACTED_API_KEY]',
        '/\bghp_[A-Za-z0-9]{20,}\b/' => '[REDACTED_API_KEY]',
        '/\bAKIA[0-9A-Z]{16}\b/' => '[REDACTED_API_KEY]',
        '/\bBearer\s+[A-Za-z0-9._\-]{16,}\b/i' => 'Bearer [REDACTED_TOKEN]',
        '/\b(?:api[_-]?key|secret[_-]?key|access[_-]?token)\s*[:=]\s*["\']?[A-Za-z0-9._\-]{12,}["\']?/i' => '[REDACTED_SECRET]',
        // Email addresses
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u' => '[REDACTED_EMAIL]',
        // SNILS (XXX-XXX-XXX XX or XXX-XXX-XXX-XX)
        '/\b\d{3}-\d{3}-\d{3}[\s\-]\d{2}\b/' => '[REDACTED_SNILS]',
        // INN (with keyword prefix, 10 or 12 digits)
        '/(?<=\bИНН|\bINN)\s*[:#№]?\s*\d{10}(?:\d{2})?\b/ui' => ' [REDACTED_INN]',
        // Handle explicit passport labels before considering lesson IDs.
        '/\b(?:паспорт|passport)\s*(?:серия|series)?\s*[:#№]?\s*\d{2}\s*\d{2}\s*(?:№|#)?\s*\d{6}\b/ui' => '[REDACTED_PASSPORT]',
        '/\b(?:серия|series)\s*[:#№]?\s*\d{2}\s*\d{2}\s*(?:№|#)?\s*\d{6}\b/ui' => '[REDACTED_PASSPORT]',
        '/\b\d{2}\s\d{2}\s*[№#]\s*\d{6}\b/u' => '[REDACTED_PASSPORT]',
        self::BARE_PASSPORT => '[REDACTED_PASSPORT]',
        // Phones need a cue. Dashed groups such as 123-456-7890 are ticket and
        // order ids in a support transcript, not phones. Compact +7/8 numbers
        // and a tel/phone label are the forms that were previously leaked.
        '/(?<![\w.])\+(?:[\s\-().]*\d){10,15}(?!\w|\.\d)/' => '[REDACTED_PHONE]',
        '/(?<![\w.\-])8(?:[\s\-().]*\d){10}(?!\w|\.\d)/' => '[REDACTED_PHONE]',
        '/(?<![\w.])\(\d{3}\)[\s\-.]?\d{3}[\s\-.]?\d{2}[\s\-.]?\d{2}(?!\w|\.\d)/' => '[REDACTED_PHONE]',
        '/\b(?:тел(?:ефон)?|phone|mobile|mob|моб)\.?\s*[:#]?\s*\+?(?:[\s\-().]*\d){10,15}\b/ui' => '[REDACTED_PHONE]',
    ];

    private const RESIDUAL_PATTERNS = [
        '/-----BEGIN [A-Z0-9 ]+PRIVATE KEY-----/',
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/',
        '/\b(?:sk|pk|rk)-(?:live-|test-|proj-)?[A-Za-z0-9_-]{16,}\b/',
        '/\bghp_[A-Za-z0-9]{20,}\b/',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bBearer\s+[A-Za-z0-9._\-]{16,}\b/i',
        '/\b(?:api[_-]?key|secret[_-]?key|access[_-]?token)\s*[:=]\s*["\']?[A-Za-z0-9._\-]{12,}["\']?/i',
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u',
        '/\b\d{3}-\d{3}-\d{3}[\s\-]\d{2}\b/',
        '/\b(?:ИНН|INN)\s*[:#№]?\s*\d{10}(?:\d{2})?\b/ui',
        '/\b(?:паспорт|passport)\s*(?:серия|series)?\s*[:#№]?\s*\d{2}\s*\d{2}\s*(?:№|#)?\s*\d{6}\b/ui',
        '/\b(?:серия|series)\s*[:#№]?\s*\d{2}\s*\d{2}\s*(?:№|#)?\s*\d{6}\b/ui',
        '/\b\d{2}\s\d{2}\s*[№#]\s*\d{6}\b/u',
        self::BARE_PASSPORT,
        '/(?<![\w.])\+(?:[\s\-().]*\d){10,15}(?!\w|\.\d)/',
        '/(?<![\w.\-])8(?:[\s\-().]*\d){10}(?!\w|\.\d)/',
        '/(?<![\w.])\(\d{3}\)[\s\-.]?\d{3}[\s\-.]?\d{2}[\s\-.]?\d{2}(?!\w|\.\d)/',
        '/\b(?:тел(?:ефон)?|phone|mobile|mob|моб)\.?\s*[:#]?\s*\+?(?:[\s\-().]*\d){10,15}\b/ui',
    ];

    public const DEFAULT_PROFILE_ID = 'strict-regex-v1';

    private const GUARD_PRIVATE_KEY = 1;
    private const GUARD_JWT = 2;
    private const GUARD_PREFIX_API_KEY = 3;
    private const GUARD_GHP = 4;
    private const GUARD_AKIA = 5;
    private const GUARD_BEARER = 6;
    private const GUARD_ASSIGN_SECRET = 7;
    private const GUARD_EMAIL = 8;
    private const GUARD_SNILS = 9;
    private const GUARD_INN = 10;
    private const GUARD_PASSPORT_WORD = 11;
    private const GUARD_SERIES_WORD = 12;
    private const GUARD_PASSPORT_SIGN = 13;
    private const GUARD_BARE_PASSPORT = 14;
    private const GUARD_PLUS_PHONE = 15;
    private const GUARD_EIGHT_PHONE = 16;
    private const GUARD_PAREN_PHONE = 17;
    private const GUARD_LABEL_PHONE = 18;

    private const BUILTIN_GUARDS = [
        self::GUARD_PRIVATE_KEY,
        self::GUARD_JWT,
        self::GUARD_PREFIX_API_KEY,
        self::GUARD_GHP,
        self::GUARD_AKIA,
        self::GUARD_BEARER,
        self::GUARD_ASSIGN_SECRET,
        self::GUARD_EMAIL,
        self::GUARD_SNILS,
        self::GUARD_INN,
        self::GUARD_PASSPORT_WORD,
        self::GUARD_SERIES_WORD,
        self::GUARD_PASSPORT_SIGN,
        self::GUARD_BARE_PASSPORT,
        self::GUARD_PLUS_PHONE,
        self::GUARD_EIGHT_PHONE,
        self::GUARD_PAREN_PHONE,
        self::GUARD_LABEL_PHONE,
    ];

    private ProfileId $profileId;

    /** @var list<array{pattern: string, replacement: string, guard: int}> */
    private array $builtinRedactRules;

    /** @var array<string, string> */
    private array $extraRedactRules;

    /** @var list<array{pattern: string, guard: int}> */
    private array $builtinResidualPatterns;

    /** @var list<string> */
    private array $extraResidualPatterns;

    /**
     * @param array<string, string> $extraRedactRules Additional regex => replacement rules appended after built-in rules.
     * @param list<string> $extraResidualPatterns Additional residual-PII regexes checked after built-in patterns.
     */
    public function __construct(
        array $extraRedactRules = [],
        array $extraResidualPatterns = [],
        ?ProfileId $profileId = null,
    ) {
        $hasExtras = $extraRedactRules !== [] || $extraResidualPatterns !== [];
        if ($hasExtras && ($profileId === null || $profileId->value === self::DEFAULT_PROFILE_ID)) {
            throw new \InvalidArgumentException(
                'Explicit custom ProfileId (not strict-regex-v1) required when supplying extra PII rules',
            );
        }

        $builtinRedact = [];
        $idx = 0;
        foreach (self::REDACT_RULES as $pattern => $replacement) {
            $builtinRedact[] = [
                'pattern' => $pattern,
                'replacement' => $replacement,
                'guard' => self::BUILTIN_GUARDS[$idx],
            ];
            ++$idx;
        }

        $extras = [];
        foreach ($extraRedactRules as $pattern => $replacement) {
            /** @var int|string $pattern */
            /** @var mixed $replacement */
            if (!is_string($pattern) || !is_string($replacement) || @preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException('Valid regex pattern and string replacement required');
            }
            $extras[$pattern] = $replacement;
        }

        $builtinResidual = [];
        foreach (self::RESIDUAL_PATTERNS as $i => $pattern) {
            $builtinResidual[] = [
                'pattern' => $pattern,
                'guard' => self::BUILTIN_GUARDS[$i],
            ];
        }

        $extraResiduals = [];
        foreach ($extraResidualPatterns as $pattern) {
            /** @var mixed $pattern */
            if (!is_string($pattern) || @preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException('Valid residual regex pattern required');
            }
            $extraResiduals[] = $pattern;
        }

        $this->profileId = $profileId ?? new ProfileId(self::DEFAULT_PROFILE_ID);
        $this->builtinRedactRules = $builtinRedact;
        $this->extraRedactRules = $extras;
        $this->builtinResidualPatterns = $builtinResidual;
        $this->extraResidualPatterns = $extraResiduals;
    }

    public function id(): ProfileId
    {
        return $this->profileId;
    }

    public function redact(string $utf8): string
    {
        if (preg_match('//u', $utf8) !== 1) {
            throw new DomainFailure(Outcome::Denied, 'pii_redaction_failed');
        }
        $result = $utf8;
        $hasDigits = strpbrk($result, '0123456789') !== false;
        foreach ($this->builtinRedactRules as $rule) {
            if (!self::guardPasses($rule['guard'], $result, $hasDigits)) {
                continue;
            }
            $replaced = preg_replace($rule['pattern'], $rule['replacement'], $result, -1, $count);
            if ($replaced === null) {
                throw new DomainFailure(Outcome::Denied, 'pii_redaction_failed');
            }
            if ($count > 0) {
                $result = $replaced;
                $hasDigits = strpbrk($result, '0123456789') !== false;
            }
        }
        foreach ($this->extraRedactRules as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $result);
            if ($replaced === null) {
                throw new DomainFailure(Outcome::Denied, 'pii_redaction_failed');
            }
            $result = $replaced;
        }

        return $result;
    }

    public function containsResidualPii(string $utf8): bool
    {
        if (preg_match('//u', $utf8) !== 1) {
            return true;
        }
        $hasDigits = strpbrk($utf8, '0123456789') !== false;
        foreach ($this->builtinResidualPatterns as $entry) {
            if (!self::guardPasses($entry['guard'], $utf8, $hasDigits)) {
                continue;
            }
            if (preg_match($entry['pattern'], $utf8) !== 0) {
                return true;
            }
        }
        foreach ($this->extraResidualPatterns as $pattern) {
            if (preg_match($pattern, $utf8) !== 0) {
                return true;
            }
        }

        return false;
    }

    public function redactOrFail(string $utf8): string
    {
        $redacted = $this->redact($utf8);
        if ($this->containsResidualPii($redacted)) {
            throw new DomainFailure(Outcome::Denied, 'pii_redaction_failed');
        }

        return $redacted;
    }

    private static function guardPasses(int $guard, string $text, bool $hasDigits): bool
    {
        return match ($guard) {
            self::GUARD_PRIVATE_KEY => str_contains($text, 'PRIVATE KEY'),
            self::GUARD_JWT => str_contains($text, 'eyJ'),
            self::GUARD_PREFIX_API_KEY => str_contains($text, 'sk-') || str_contains($text, 'pk-') || str_contains($text, 'rk-'),
            self::GUARD_GHP => str_contains($text, 'ghp_'),
            self::GUARD_AKIA => str_contains($text, 'AKIA'),
            self::GUARD_BEARER => stripos($text, 'bearer') !== false,
            self::GUARD_ASSIGN_SECRET => strpbrk($text, ':=') !== false
                && (stripos($text, 'key') !== false || stripos($text, 'token') !== false),
            self::GUARD_EMAIL => str_contains($text, '@'),
            self::GUARD_SNILS => $hasDigits && str_contains($text, '-'),
            self::GUARD_INN => $hasDigits && (stripos($text, 'inn') !== false || str_contains($text, "\xD0")),
            self::GUARD_PASSPORT_WORD => $hasDigits && (stripos($text, 'passport') !== false || str_contains($text, "\xD0") || str_contains($text, "\xD1")),
            self::GUARD_SERIES_WORD => $hasDigits && (stripos($text, 'series') !== false || str_contains($text, "\xD0") || str_contains($text, "\xD1")),
            self::GUARD_PASSPORT_SIGN => $hasDigits && (str_contains($text, '#') || str_contains($text, '№')),
            self::GUARD_BARE_PASSPORT => $hasDigits && strlen($text) >= 12,
            self::GUARD_PLUS_PHONE => $hasDigits && str_contains($text, '+'),
            self::GUARD_EIGHT_PHONE => $hasDigits && str_contains($text, '8'),
            self::GUARD_PAREN_PHONE => $hasDigits && str_contains($text, '('),
            self::GUARD_LABEL_PHONE => $hasDigits && (
                stripos($text, 'phone') !== false
                || stripos($text, 'mob') !== false
                || str_contains($text, "\xD0")
                || str_contains($text, "\xD1")
            ),
            default => true,
        };
    }
}
