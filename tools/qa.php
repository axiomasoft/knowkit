<?php
declare(strict_types=1);

namespace KnowKit\Tooling;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

/**
 * KnowKit QA bootstrap. Adapted mandatory inventory / fresh-process DAG patterns:
 * AgenTools 2054acda51eb69eca1579c78900858c5ff3de01e and DeepTutor
 * f7aed0744c36c5afef16a4261c31ebee1208cac2. Changed for PHP and isolated installs.
 * Copyright 2025 Data Intelligence Lab, The University of Hong Kong (patterns).
 * License and notices: docs/architecture/third-party/DeepTutor-*;
 * qualification: docs/architecture/P1.2-reuse.json. No donor runtime is imported.
 */
final class Qa
{
    public readonly string $root;

    /** @var array<string, array{stamp: string, data: array<string, mixed>}> */
    private static array $registries = [];

    /** @var array<string, true>|null Successful suite checks for one run(); null outside run(). */
    private ?array $verifiedSuites = null;

    public function __construct(string $root)
    {
        $resolved = realpath($root);
        $this->root = $resolved !== false ? $resolved : rtrim($root, '/\\');
    }

    /** @phpstan-assert true $condition */
    public static function ensure(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private static function readFile(string $path): string
    {
        $content = file_get_contents($path);
        self::ensure($content !== false, 'cannot read file: ' . $path);
        return $content;
    }

    /** Read a whole child log, or only its trailing bytes when the caller will not use the rest. */
    private static function readOutput(string $path, ?int $tail): string
    {
        if ($tail === null) {
            return self::readFile($path);
        }
        if ($tail === 0) {
            return '';
        }
        $size = filesize($path);
        self::ensure($size !== false, 'cannot read file: ' . $path);
        if ($size === 0) {
            return '';
        }
        if ($size <= $tail) {
            return self::readFile($path);
        }
        $handle = fopen($path, 'rb');
        self::ensure($handle !== false, 'cannot read file: ' . $path);
        try {
            self::ensure(fseek($handle, $size - $tail) === 0, 'cannot read file: ' . $path);
            $content = '';
            while (strlen($content) < $tail && !feof($handle)) {
                $remaining = $tail - strlen($content);
                self::ensure($remaining > 0, 'cannot read file: ' . $path);
                $chunk = fread($handle, $remaining);
                self::ensure($chunk !== false, 'cannot read file: ' . $path);
                if ($chunk === '') {
                    break;
                }
                $content .= $chunk;
            }
            self::ensure(strlen($content) === $tail, 'cannot read file: ' . $path);
            return $content;
        } finally {
            fclose($handle);
        }
    }

    public function file(string $relative): string
    {
        $path = realpath($this->root . '/' . $relative);
        self::ensure($path !== false && is_file($path)
            && str_starts_with($path, $this->root . DIRECTORY_SEPARATOR), 'missing/escaping file: ' . $relative);
        return $path;
    }

    /** @return array<mixed> */
    public function json(string $relative): array
    {
        $data = json_decode(self::readFile($this->file($relative)), true, 512, JSON_THROW_ON_ERROR);
        self::ensure(is_array($data), 'expected JSON object: ' . $relative);
        return $data;
    }

    public static function temporary(): string
    {
        $path = sys_get_temp_dir() . '/knowkit-qa-' . bin2hex(random_bytes(12));
        self::ensure(mkdir($path, 0700), 'cannot create private QA directory');
        return $path;
    }

    public static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (new \FilesystemIterator($path, \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::SKIP_DOTS) as $child) {
                if ($child instanceof \SplFileInfo) {
                    self::remove($child->getPathname());
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    /**
     * Execute argv directly, with bounded runtime and file-backed output (no pipe deadlock).
     *
     * @param array<int|string, mixed> $argv
     * @param array<string, string> $env
     * @param ?int $outputTail Trailing bytes kept when output is not needed in full. Null reads everything.
     * @param bool $keepSuccessOutput When false, successful output is discarded (JUnit/pytest already wrote a report).
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public function process(array $argv, array $env = [], int $timeout = 300, ?int $outputTail = null, bool $keepSuccessOutput = true): array
    {
        $command = [];
        foreach ($argv as $arg) {
            self::ensure(is_string($arg), 'invalid command argv');
            $command[] = $arg;
        }
        self::ensure($command !== [], 'invalid command argv');
        self::ensure($outputTail === null || $outputTail >= 0, 'invalid output bound');
        $temporary = self::temporary();
        try {
            $process = proc_open($command, [0 => ['pipe', 'r'],
                1 => ['file', $temporary . '/stdout', 'w'], 2 => ['file', $temporary . '/stderr', 'w']],
                $pipes, $this->root, array_merge(getenv(), $env), ['bypass_shell' => true]);
            self::ensure(is_resource($process), 'cannot start child command');
            fclose($pipes[0]);
            $start = microtime(true);
            $slice = 1000;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) - $start > $timeout) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new RuntimeException('child command timed out');
                }
                usleep($slice);
                if ($slice < 20000) {
                    $slice = min(20000, $slice * 2);
                }
            } while (true);
            $exit = $status['exitcode'];
            proc_close($process);
            if ($exit === 0 && $outputTail !== null && !$keepSuccessOutput) {
                return ['exit' => $exit, 'stdout' => '', 'stderr' => ''];
            }
            $tail = ($exit !== 0 && $outputTail !== null) ? $outputTail : null;
            return ['exit' => $exit, 'stdout' => self::readOutput($temporary . '/stdout', $tail),
                'stderr' => self::readOutput($temporary . '/stderr', $tail)];
        } finally {
            self::remove($temporary);
        }
    }

    /** @return array<string, mixed> */
    public function registry(): array
    {
        $path = $this->file('tools/qa-groups.json');
        $raw = self::readFile($path);
        $stamp = hash('sha256', $raw);
        if (isset(self::$registries[$path]) && self::$registries[$path]['stamp'] === $stamp) {
            return self::$registries[$path]['data'];
        }
        $registry = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::ensure(is_array($registry), 'expected JSON object: tools/qa-groups.json');
        self::ensure(($registry['schemaVersion'] ?? '') === 'qa-registry:1', 'unknown QA registry schema');
        $groups = $registry['groups'] ?? [];
        self::ensure($groups !== [], 'empty QA registry');
        $ids = array_column($groups, 'id');
        self::ensure(count($ids) === count($groups) && count($ids) === count(array_unique($ids)), 'duplicate/missing QA group');
        foreach ($groups as $group) {
            self::ensure(isset($group['composerProject'], $group['minPhp'], $group['requiredCaseManifest'])
                && ($group['commands'] ?? []) !== [], 'incomplete QA group');
        }
        self::$registries[$path] = ['stamp' => $stamp, 'data' => $registry];
        return $registry;
    }

    /**
     * @param array<int, mixed> $cases
     * @param array<string, mixed> $manifest
     * @return list<array{id: mixed, status: string}>
     */
    public static function validateCases(array $cases, array $manifest): array
    {
        self::ensure($cases !== [], 'zero executed tests');
        foreach ($cases as $case) {
            self::ensure(is_array($case) && is_string($case['id'] ?? null) && $case['id'] !== '', 'invalid executed case entry');
        }
        $keys = array_column($cases, 'id');
        self::ensure(count($keys) === count(array_unique($keys)), 'duplicate executed case');
        foreach ($cases as $case) {
            self::ensure(($case['status'] ?? '') === 'passed', 'failed/skipped executed case: ' . $case['id']);
        }
        $required = $manifest['requiredCaseIds'] ?? [];
        self::ensure($required !== [] && count($required) === count(array_unique($required)), 'empty/duplicate required cases');
        $executed = [];
        foreach ($required as $id) {
            $mapped = $manifest['testCaseMap'][$id] ?? [$id];
            self::ensure(is_array($mapped) && $mapped !== [], 'empty case mapping: ' . $id);
            self::ensure(array_diff($mapped, $keys) === [], 'missing required case: ' . $id);
            $executed[] = ['id' => $id, 'status' => 'passed'];
        }
        return $executed;
    }

    /** @return list<array{id: string, status: string}> */
    public static function junit(string $path): array
    {
        self::ensure(is_file($path), 'missing child JUnit report');
        $xml = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            self::ensure($xml->load($path, LIBXML_NONET) && $xml->doctype === null, 'invalid child JUnit');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($xml);
        $failures = $xpath->query('//failure|//error|//skipped');
        self::ensure($failures !== false && $failures->length === 0, 'failed/skipped JUnit tests');
        $summaries = $xpath->query('//testsuite|//testsuites');
        self::ensure($summaries !== false, 'invalid JUnit summary query');
        foreach ($summaries as $suite) {
            if (!$suite instanceof \DOMElement) {
                throw new RuntimeException('invalid JUnit summary node');
            }
            if ($suite->hasAttribute('tests')) {
                self::ensure(ctype_digit($suite->getAttribute('tests'))
                    && (int) $suite->getAttribute('tests') === $suite->getElementsByTagName('testcase')->length, 'JUnit count mismatch');
            }
            foreach (['failures', 'errors', 'skipped'] as $attribute) {
                self::ensure(!$suite->hasAttribute($attribute) || $suite->getAttribute($attribute) === '0', 'failed/skipped JUnit summary');
            }
        }
        $cases = [];
        $testcases = $xpath->query('//testcase');
        self::ensure($testcases !== false, 'invalid JUnit testcase query');
        foreach ($testcases as $case) {
            if (!$case instanceof \DOMElement) {
                throw new RuntimeException('invalid JUnit testcase node');
            }
            // PHPUnit writes the PHP identity in class and a dotted display name in
            // classname. Pytest uses classname directly. Preserve each native ID.
            $class = $case->hasAttribute('class') ? $case->getAttribute('class') : $case->getAttribute('classname');
            $cases[] = ['id' => $class . '::' . $case->getAttribute('name'), 'status' => 'passed'];
        }
        self::ensure($cases !== [], 'zero executed tests');
        return $cases;
    }

    public function suite(string $name): void
    {
        $xmlPath = $this->file('phpunit.xml');
        $cacheKey = null;
        if ($this->verifiedSuites !== null) {
            clearstatcache(true, $xmlPath);
            $modified = filemtime($xmlPath);
            $size = filesize($xmlPath);
            self::ensure($modified !== false && $size !== false, 'invalid PHPUnit configuration');
            $cacheKey = $name . "\0" . $modified . ':' . $size;
            if (isset($this->verifiedSuites[$cacheKey])) {
                return;
            }
        }
        $xml = new DOMDocument();
        self::ensure($xml->load($xmlPath, LIBXML_NONET), 'invalid PHPUnit configuration');
        $found = false;
        foreach ($xml->getElementsByTagName('testsuite') as $suite) {
            if ($suite->getAttribute('name') !== $name) {
                continue;
            }
            $found = true;
            $count = 0;
            foreach ($suite->getElementsByTagName('directory') as $directory) {
                $path = realpath($this->root . '/' . trim($directory->textContent));
                self::ensure($path !== false && is_dir($path) && str_starts_with($path, $this->root . '/'), 'missing suite directory: ' . $name);
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path)) as $file) {
                    if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                        $count++;
                    }
                }
            }
            foreach ($suite->getElementsByTagName('file') as $file) {
                $this->file(trim($file->textContent));
                $count++;
            }
            self::ensure($count > 0, 'empty suite: ' . $name);
        }
        self::ensure($found, 'unknown suite: ' . $name);
        if ($cacheKey !== null) {
            $this->verifiedSuites[$cacheKey] = true;
        }
    }

    /**
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    public function group(array $group): array
    {
        self::ensure(version_compare(PHP_VERSION, $group['minPhp'], '>='), 'lane_unavailable: PHP ' . $group['minPhp']);
        $project = $group['composerProject'];
        $this->file($project . '/composer.json');
        $this->file($project . '/vendor/autoload.php');
        if (str_starts_with($group['id'], 'worker:')) {
            foreach (['pyproject.toml', 'uv.lock', '.venv/bin/python', '.venv/bin/pytest'] as $file) {
                $this->file('python/knowkit-worker/' . $file);
            }
        }
        $manifest = $this->json($group['requiredCaseManifest']);
        self::ensure(($manifest['schemaVersion'] ?? '') === 'check-group:1'
            && ($manifest['group'] ?? '') === $group['id'], 'invalid required-case manifest');
        if ($group['id'] === 'tooling:baseline' || isset($manifest['fixtures'])) {
            $this->fixtures($manifest);
        }
        $temporary = self::temporary();
        try {
            $cases = [];
            foreach ($group['commands'] as $index => $command) {
                $junit = $temporary . '/' . $index . '-phpunit.xml';
                $pytest = $temporary . '/' . $index . '-pytest.xml';
                $argv = array_values(array_map(static fn(string $arg): string => str_replace(
                    ['<runner-private-junit.xml>', '<runner-private-pytest-junit.xml>', '<composer-project>'],
                    [$junit, $pytest, $project], $arg), $command));
                $suiteIndex = array_search('--testsuite', $argv, true);
                if (is_int($suiteIndex)) {
                    self::ensure(isset($argv[$suiteIndex + 1]), 'missing testsuite argument');
                    $this->suite($argv[$suiteIndex + 1]);
                    $this->file($argv[0]);
                }
                $usesJunit = in_array('<runner-private-junit.xml>', $command, true);
                $usesPytest = !$usesJunit && str_contains(implode(' ', $command), '<runner-private-pytest-junit.xml>');
                $child = $this->process($argv, ['KNOWKIT_QA_COMPOSER_PROJECT' => $project], 300, 8192, !$usesJunit && !$usesPytest);
                self::ensure($child['exit'] === 0, 'child failed: ' . $group['id'] . ' exit ' . $child['exit']
                    . "\n" . substr($child['stdout'], -8192) . "\n" . substr($child['stderr'], -8192));
                if ($usesJunit) {
                    $cases = array_merge($cases, self::junit($junit));
                } elseif ($usesPytest) {
                    $cases = array_merge($cases, self::junit($pytest));
                } else {
                    $report = json_decode($child['stdout'], true, 512, JSON_THROW_ON_ERROR);
                    self::ensure(is_array($report) && ($report['count'] ?? 0) > 0
                        && $report['count'] === count($report['cases'] ?? [])
                        && ($report['failures'] ?? -1) === 0 && ($report['skips'] ?? -1) === 0, 'invalid child case report');
                    $cases = array_merge($cases, $report['cases']);
                }
            }
            $executed = self::validateCases($cases, $manifest);
            return ['id' => $group['id'], 'status' => 'PASS', 'cases' => $executed, 'count' => count($cases)];
        } finally {
            self::remove($temporary);
        }
    }

    /**
     * Validate actual manifests and PHP name tokens against the approved package/layer DAG.
     *
     * @return array{packages: int, phpFiles: int}
     */
    public function dag(): array
    {
        $architecture = $this->json('specs/architecture/manifest.v1.json');
        $root = $this->json('composer.json');
        self::ensure(empty($root['require']), 'root must be dev-only');
        self::ensure(empty(array_diff(array_keys($root['require-dev'] ?? []),
            ['knowkit/core', 'phpunit/phpunit', 'phpstan/phpstan', 'symfony/yaml'])), 'optional host dependency in root tooling');
        self::ensure(empty(array_diff(array_keys($root['scripts'] ?? []), ['qa']))
            && empty($root['autoload']['files']), 'root install side effects');
        self::ensure(($root['config']['platform']['php'] ?? '') === '8.3.0', 'root PHP floor changed');
        $namespaces = [];
        $installed = 0;
        $coreManifest = null;
        foreach ($architecture['packages'] as $id => $definition) {
            $relative = $definition['path'] . '/composer.json';
            if (!file_exists($this->root . '/' . $relative)) {
                self::ensure($id !== 'core', 'missing core package');
                continue;
            }
            $installed++;
            $manifest = $this->json($relative);
            if ($id === 'core') {
                $coreManifest = $manifest;
            }
            self::ensure(($manifest['name'] ?? '') === $definition['name'], 'package name differs: ' . $id);
            self::ensure(($manifest['type'] ?? '') === 'library', 'package must not be an installer/plugin: ' . $id);
            self::ensure(($manifest['require']['php'] ?? '') === '>=' . $definition['minPhp'], 'package PHP floor differs: ' . $id);
            self::ensure(($manifest['autoload']['psr-4'][$definition['namespace']] ?? '') === 'src/', 'namespace differs: ' . $id);
            self::ensure(empty($manifest['scripts']) && empty($manifest['autoload']['files'])
                && empty($manifest['extra']['laravel']), 'install/autoload side effects: ' . $id);
            foreach ($manifest['require'] as $dependency => $version) {
                if ($dependency === 'php' || str_starts_with($dependency, 'ext-')) {
                    continue;
                }
                self::ensure($id !== 'core', 'core vendor runtime dependency');
                if (str_starts_with($dependency, 'knowkit/')) {
                    $target = substr($dependency, 8);
                    self::ensure(in_array($target, $definition['dependsOn'], true), 'forbidden package dependency');
                }
            }
            $namespaces[$id] = $definition['namespace'];
        }
        self::ensure(is_array($coreManifest), 'missing core package');
        $core = $coreManifest;
        $expected = ['php' => '>=8.3', 'ext-pdo' => '*', 'ext-json' => '*', 'ext-mbstring' => '*'];
        self::ensure($core['require'] == $expected, 'core runtime graph differs');
        self::ensure(isset($core['suggest']['ext-pdo_pgsql']), 'missing PostgreSQL extension declaration');
        $packagePaths = array_column($architecture['packages'], 'path');
        foreach (glob($this->root . '/packages/*/composer.json') ?: [] as $path) {
            self::ensure(in_array(substr($path, strlen($this->root) + 1, -14), $packagePaths, true), 'unapproved Composer package');
        }
        $files = 0;
        foreach ($architecture['packages'] as $id => $definition) {
            $source = $this->root . '/' . $definition['path'] . '/src';
            if (!is_dir($source)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source)) as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $files++;
                $relative = substr($file->getPathname(), strlen($source) + 1);
                $layer = explode('/', $relative)[0];
                $declared = false;
                $tokens = token_get_all(self::readFile($file->getPathname()), TOKEN_PARSE);
                $aliases = self::namespaceAliases($tokens);
                foreach ($tokens as $tokenIndex => $token) {
                    if (!is_array($token)) {
                        continue;
                    }
                    if ($token[0] === T_NAMESPACE) {
                        $declared = true;
                    }
                    if (!in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                        continue;
                    }
                    if ($token[0] === T_STRING && self::isMemberName($tokens, $tokenIndex)) {
                        continue;
                    }
                    $name = ltrim($token[1], '\\');
                    if ($token[0] === T_NAME_QUALIFIED) {
                        $prefix = strstr($name, '\\', true);
                        if ($prefix !== false) {
                            $resolved = $aliases[strtolower($prefix)] ?? null;
                            if ($resolved !== null) { $name = $resolved . substr($name, strlen($prefix)); }
                        }
                    }
                    if ($id === 'core') {
                        self::ensure(!preg_match('/^(Illuminate|Laravel|Chatom|AgenTools|AgenToolsPlatform|Python|Psr\\\\Http)(\\\\|$)/i', $name), 'forbidden core import: ' . $name);
                        self::ensure(!str_contains($name, '\\') || str_starts_with($name, 'KnowKit\\')
                            || str_starts_with($name, 'Random\\'), 'forbidden vendor namespace in core: ' . $name);
                        if (str_starts_with($name, 'KnowKit\\')) {
                            $target = explode('\\', $name)[1];
                            self::ensure(isset($architecture['coreLayers'][$layer]), 'unknown core layer');
                            self::ensure(isset($architecture['coreLayers'][$target]), 'forbidden optional/unknown core namespace: ' . $target);
                            self::ensure($target === $layer || in_array($target, $architecture['coreLayers'][$layer], true), 'forbidden core layer edge');
                        }
                    } else {
                        foreach ($architecture['packages'] as $targetId => $target) {
                            if ($targetId !== 'core' && $targetId !== $id && str_starts_with($name, $target['namespace'])) {
                                self::ensure(in_array($targetId, $definition['dependsOn'], true), 'forbidden optional package import');
                            }
                        }
                    }
                }
                self::ensure($declared, 'missing PHP namespace');
            }
        }
        return ['packages' => $installed, 'phpFiles' => $files];
    }

    /**
     * Member names such as $runtime->python are not imports or class references.
     *
     * @param array<int, mixed> $tokens
     */
    private static function isMemberName(array $tokens, int $index): bool
    {
        for ($previous = $index - 1; $previous >= 0; $previous--) {
            $token = $tokens[$previous];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return is_array($token) && in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
        }
        return false;
    }

    /** Resolve explicit namespace aliases from PHP tokens, never comments or string literals.
     * Unsupported import forms retain the existing fail-closed qualified-name checks.
     * @param array<int, mixed> $tokens
     * @return array<string,string> */
    private static function namespaceAliases(array $tokens): array
    {
        $aliases = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_USE) { continue; }
            $parts = [];
            for ($j = $i + 1; $j < count($tokens); $j++) {
                $part = $tokens[$j];
                if (is_array($part) && in_array($part[0], [T_WHITESPACE,T_COMMENT,T_DOC_COMMENT], true)) { continue; }
                if ($part === ';') { break; }
                $parts[] = $part;
                if (count($parts) > 3 || !is_array($part)) { break; }
            }
            if (count($parts) === 3 && is_array($parts[0]) && is_array($parts[1]) && is_array($parts[2])
                && in_array($parts[0][0], [T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED,T_STRING], true)
                && $parts[1][0] === T_AS && $parts[2][0] === T_STRING) {
                $aliases[strtolower($parts[2][1])] = ltrim($parts[0][1], '\\');
            }
        }
        return $aliases;
    }

    /** @param array<string, mixed> $manifest */
    public function fixtures(array $manifest): void
    {
        self::ensure(($manifest['schemaVersion'] ?? '') === 'check-group:1', 'unknown fixture manifest schema');
        self::ensure(is_string($manifest['fixtureVersion'] ?? null) && $manifest['fixtureVersion'] !== ''
            && is_string($manifest['versionRationale'] ?? null) && trim($manifest['versionRationale']) !== '', 'missing fixture version/rationale');
        self::ensure(!empty($manifest['rights']['license']) && !empty($manifest['rights']['origin']), 'missing fixture license/provenance');
        self::ensure(!empty($manifest['fixtures']), 'missing fixture entries');
        foreach ($manifest['fixtures'] as $entry) {
            self::ensure(!empty($entry['expected']), 'missing fixture expected outcome');
            self::ensure(hash_file('sha256', $this->file($entry['path'])) === $entry['sha256'], 'fixture digest mismatch');
        }
        if (isset($manifest['components']['composerLock'])) {
            $lock = $manifest['components']['composerLock'];
            self::ensure(hash_file('sha256', $this->file($lock['path'])) === $lock['sha256'], 'fixture component lock digest mismatch');
        }
    }

    /** @return array{files: int} */
    public function config(): array
    {
        require_once $this->file('vendor/autoload.php');
        $compose = \Symfony\Component\Yaml\Yaml::parseFile($this->file('compose.yaml'));
        $ci = \Symfony\Component\Yaml\Yaml::parseFile($this->file('.github/workflows/ci.yml'));
        self::ensure(isset($compose['services']['postgres'], $compose['services']['pgvector'], $ci['jobs']['bootstrap']), 'missing infrastructure config');
        foreach ($compose['services'] as $service) {
            self::ensure(isset($service['tmpfs'], $service['healthcheck']) && empty($service['volumes']), 'test database must be disposable');
            foreach ($service['ports'] as $port) {
                self::ensure(str_starts_with($port, '127.0.0.1:'), 'test database must bind loopback');
            }
        }
        foreach (['composer.json', 'packages/core/composer.json', 'compose.yaml', '.env.example', '.github/workflows/ci.yml'] as $file) {
            $content = self::readFile($this->file($file));
            self::ensure(!preg_match('~(?:/home/|/Users/|[A-Z]:\\\\Users\\\\|sk-[a-zA-Z0-9]{20,}|ghp_[a-zA-Z0-9]{20,})~', $content), 'nonportable config or credential');
        }
        $this->registry();
        return ['files' => 6];
    }

    /**
     * @param array<int, string> $args
     * @param array<string, mixed> $registry
     * @return array<int, mixed>
     */
    public function select(array $args, array $registry): array
    {
        $ids = array_column($registry['groups'], 'id');
        if (count($args) === 1 && $args[0] === 'all') {
            return $ids;
        }
        if (($args[0] ?? '') === '--profile') {
            $profile = $args[1] ?? '';
            if ($profile === 'local-developed') {
                self::ensure(count($args) === 4 && $args[2] === '--manifest', 'local-developed requires --manifest <file>');
                $manifest = $this->json($args[3]);
                self::ensure(($manifest['schemaVersion'] ?? '') === 'qa-profile:1', 'unknown profile manifest schema');
                $selected = $manifest['selected'] ?? [];
                $excluded = $manifest['notSelected'] ?? [];
            } else {
                self::ensure(count($args) === 2 && isset($registry['profiles'][$profile]), 'unknown QA profile');
                $selected = $registry['profiles'][$profile]['selected'];
                $excluded = $registry['profiles'][$profile]['notSelected'];
            }
            $all = array_merge($selected, $excluded);
            self::ensure($selected !== [] && count($all) === count(array_unique($all))
                && array_diff($ids, $all) === [] && array_diff($all, $ids) === [], 'profile must explicitly partition full registry');
            return $selected;
        }
        self::ensure(count($args) === 1 && in_array($args[0], $ids, true), 'unknown QA group');
        return $args;
    }

    /**
     * @param array<int, string> $args
     * @return array<string, mixed>
     */
    public function run(array $args): array
    {
        $registry = $this->registry();
        $selected = $this->select($args, $registry);
        $results = [];
        $this->verifiedSuites = [];
        try {
            foreach ($registry['groups'] as $group) {
                if (!in_array($group['id'], $selected, true)) {
                    $results[] = ['id' => $group['id'], 'status' => 'NOT_SELECTED', 'qualification' => 'PENDING'];
                    continue;
                }
                try {
                    $results[] = $this->group($group);
                } catch (Throwable $error) {
                    $results[] = ['id' => $group['id'], 'status' => 'FAIL', 'error' => $error->getMessage()];
                }
            }
        } finally {
            $this->verifiedSuites = null;
        }
        $checks = [];
        if ($args[0] === 'all' || $args[0] === '--profile') {
            $ran = [];
            foreach ($registry['checks'] as $id => $argv) {
                $key = json_encode($argv, JSON_THROW_ON_ERROR);
                if (!array_key_exists($key, $ran)) {
                    $ran[$key] = $this->process($argv, [], 300, 0, false)['exit'];
                }
                $checks[] = ['id' => $id, 'exit' => $ran[$key]];
            }
        }
        $failed = array_filter($results, static fn(array $result): bool => $result['status'] === 'FAIL');
        $badChecks = array_filter($checks, static fn(array $check): bool => $check['exit'] !== 0);
        return ['schemaVersion' => 'qa-report:1', 'outcome' => $failed || $badChecks ? 'failure' : 'success',
            'groups' => $results, 'checks' => $checks];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $qa = new Qa(dirname(__DIR__));
        // $_SERVER['argv'], not $argv: PHP 8.5 reports register_argc_argv=0 under the CLI SAPI.
        $argv = $_SERVER['argv'] ?? null;
        Qa::ensure(is_array($argv) && array_is_list($argv), 'missing CLI arguments');
        $args = [];
        foreach (array_slice($argv, 1) as $arg) {
            Qa::ensure(is_string($arg), 'CLI arguments must be strings');
            $args[] = $arg;
        }
        if (($args[0] ?? '') === '--check') {
            Qa::ensure(count($args) === 2 && in_array($args[1], ['dag', 'config'], true), 'unknown static check');
            $report = ['outcome' => 'success', 'check' => $args[1], 'details' => $qa->{$args[1]}()];
        } else {
            $report = $qa->run($args);
        }
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
        exit($report['outcome'] === 'success' ? 0 : 1);
    } catch (Throwable $error) {
        echo json_encode(['outcome' => 'failure', 'error' => $error->getMessage()], JSON_THROW_ON_ERROR), "\n";
        exit(1);
    }
}
