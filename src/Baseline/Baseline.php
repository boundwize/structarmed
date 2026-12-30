<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Baseline;

use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Util\Path;
use PhpParser\BuilderFactory;
use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RuntimeException;

use function array_keys;
use function array_sum;
use function array_values;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_scalar;
use function json_encode;
use function rtrim;
use function sprintf;
use function str_replace;
use function substr;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;

/**
 * @phpstan-type BaselineInfo array{file: ?string, filtered_out: int, no_longer_found: ?int}
 */
final readonly class Baseline
{
    private const DEFAULT_HEADER = "<?php\n\ndeclare(strict_types=1);\n\n";

    public function filter(
        RuleViolationCollection $ruleViolationCollection,
        ?string $baselinePath,
        string $basePath
    ): RuleViolationCollection {
        if ($baselinePath === null) {
            return $ruleViolationCollection;
        }

        $normalisedBasePath  = Path::normalise($basePath, canonicalise: true);
        $messagePathPrefixes = $this->messagePathPrefixes($basePath, $normalisedBasePath);
        $signatures          = $this->loadSignatures(
            $baselinePath,
            $basePath,
            $normalisedBasePath,
            $messagePathPrefixes,
        );
        $filtered            = new RuleViolationCollection();

        foreach ($ruleViolationCollection as $violation) {
            $signature = $this->signature($violation, $normalisedBasePath, $messagePathPrefixes);

            // Each baseline entry suppresses one matching violation, so a new
            // duplicate of a baselined violation is still reported.
            if (($signatures[$signature] ?? 0) > 0) {
                --$signatures[$signature];

                continue;
            }

            $filtered->add($violation);
        }

        return $filtered;
    }

    /**
     * The number of violations the baseline file can suppress: an entry
     * carrying a `count` stands for that many violations.
     */
    public function violationCount(string $baselinePath, string $basePath): int
    {
        $normalisedBasePath = Path::normalise($basePath, canonicalise: true);

        return array_sum($this->loadSignatures(
            $baselinePath,
            $basePath,
            $normalisedBasePath,
            $this->messagePathPrefixes($basePath, $normalisedBasePath),
        ));
    }

    /**
     * How the baseline matched an analysis it kept $filteredCount violations out of.
     *
     * @return BaselineInfo
     */
    public function info(
        ?string $baselinePath,
        string $basePath,
        int $filteredCount,
        bool $isFullAnalysis = true
    ): array {
        return [
            'file'         => $baselinePath,
            'filtered_out' => $filteredCount,
            // On a narrowed scan, a baselined violation of a file left out of the
            // scan cannot be told from one that is gone, so only a full analysis counts them.
            'no_longer_found' => $baselinePath === null || ! $isFullAnalysis
                ? null
                : $this->violationCount($baselinePath, $basePath) - $filteredCount,
        ];
    }

    /**
     * @param BaselineInfo $info
     */
    public function infoLine(array $info): string
    {
        ['file' => $file, 'filtered_out' => $filteredCount, 'no_longer_found' => $noLongerFoundCount] = $info;

        if ($file === null) {
            return 'Baseline: not configured.';
        }

        $line = sprintf(
            'Baseline [%s]: %d violation%s filtered out',
            $file,
            $filteredCount,
            $filteredCount === 1 ? '' : 's'
        );

        if ($noLongerFoundCount === null) {
            return $line . '.';
        }

        return $line . sprintf(', %d no longer found.', $noLongerFoundCount);
    }

    public function generate(
        RuleViolationCollection $ruleViolationCollection,
        string $baselinePath,
        string $basePath
    ): void {
        // A baseline generated again keeps what it holds above its `return`, as a prune does.
        $this->write(
            $ruleViolationCollection,
            $baselinePath,
            $basePath,
            $this->header(Path::resolve($baselinePath, $basePath))
        );
    }

    private function write(
        RuleViolationCollection $ruleViolationCollection,
        string $baselinePath,
        string $basePath,
        string $header
    ): void {
        if ($baselinePath === '') {
            throw new RuntimeException('Baseline path cannot be empty.');
        }

        $path      = Path::resolve($baselinePath, $basePath);
        $directory = dirname($path);

        if (! is_dir($directory)) {
            throw new RuntimeException(sprintf('Baseline directory [%s] does not exist.', $directory));
        }

        $normalisedBasePath  = Path::normalise($basePath, canonicalise: true);
        $messagePathPrefixes = $this->messagePathPrefixes($basePath, $normalisedBasePath);
        /** @var array<string, array{rule: string, message: string, file: string, class: string, layer: ?string, count?: int}> $violations */
        $violations = [];

        foreach ($ruleViolationCollection as $violation) {
            $relativeFile = Path::relativeTo($violation->file, $normalisedBasePath);
            $entry        = [
                'rule'    => $violation->ruleKey,
                'message' => $this->relativeMessagePath(
                    $violation->message,
                    $violation->file,
                    $relativeFile,
                    $messagePathPrefixes,
                ),
                'file'    => $relativeFile,
                'class'   => $violation->className,
                'layer'   => $violation->layer,
            ];
            $key          = (string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            // Identical violations share one entry with a count, written only when above 1.
            if (isset($violations[$key])) {
                $violations[$key]['count'] = ($violations[$key]['count'] ?? 1) + 1;

                continue;
            }

            $violations[$key] = $entry;
        }

        /** @var Array_ $expr */
        $expr = (new BuilderFactory())->val(array_values($violations));
        unset($violations);

        $content = $header . 'return ' . $this->prettyPrintArray($expr) . ";\n";

        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException(sprintf('Could not write baseline file [%s].', $baselinePath));
        }
    }

    /**
     * Drops the baselined violations the analysis did not produce anymore, and
     * returns how many. Unlike generate(), a violation the baseline does not
     * hold yet is never added to it.
     */
    public function prune(
        RuleViolationCollection $ruleViolationCollection,
        string $baselinePath,
        string $basePath
    ): int {
        $normalisedBasePath  = Path::normalise($basePath, canonicalise: true);
        $messagePathPrefixes = $this->messagePathPrefixes($basePath, $normalisedBasePath);
        $signatures          = $this->loadSignatures(
            $baselinePath,
            $basePath,
            $normalisedBasePath,
            $messagePathPrefixes,
        );
        $baselinedCount      = array_sum($signatures);
        $stillFound          = new RuleViolationCollection();

        foreach ($ruleViolationCollection as $violation) {
            $signature = $this->signature($violation, $normalisedBasePath, $messagePathPrefixes);

            if (($signatures[$signature] ?? 0) > 0) {
                --$signatures[$signature];
                $stillFound->add($violation);
            }
        }

        $noLongerFoundCount = $baselinedCount - $stillFound->count();

        // A baseline with nothing to drop is left as it is written.
        if ($noLongerFoundCount > 0) {
            $this->write(
                $stillFound,
                $baselinePath,
                $basePath,
                $this->header(Path::resolve($baselinePath, $basePath))
            );
        }

        return $noLongerFoundCount;
    }

    /**
     * What the baseline file holds above its `return`, like a license or a
     * note on the baseline, so writing it again keeps it.
     */
    private function header(string $path): string
    {
        if (! is_file($path)) {
            return self::DEFAULT_HEADER;
        }

        $content = (string) file_get_contents($path);

        try {
            $stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse($content) ?? [];
        } catch (Error) {
            // A broken baseline is not loadable, and generating it again is the way to repair it.
            return self::DEFAULT_HEADER;
        }

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Return_) {
                return substr($content, 0, $stmt->getStartFilePos());
            }
        }

        return self::DEFAULT_HEADER;
    }

    private function prettyPrintArray(Array_ $array): string
    {
        return (new class extends Standard {
            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps
            protected function pExpr_Array(Array_ $node): string
            {
                if ($node->items === []) {
                    return '[]';
                }

                return '[' . $this->pCommaSeparatedMultiline($node->items, true) . $this->nl . ']';
            }
        })->prettyPrintExpr($array);
    }

    /**
     * What the baseline file returns, as it is written: an entry is not validated here.
     *
     * @return array<mixed, mixed>
     */
    public function entries(string $baselinePath, string $basePath): array
    {
        if ($baselinePath === '') {
            throw new RuntimeException('Baseline path cannot be empty.');
        }

        $path = Path::resolve($baselinePath, $basePath);

        // A directory exists as well, and cannot be required.
        if (! is_file($path)) {
            throw new RuntimeException(sprintf('Baseline file [%s] does not exist.', $baselinePath));
        }

        $violations = require $path;

        if (! is_array($violations)) {
            throw new RuntimeException(sprintf('Baseline file [%s] must return an array.', $baselinePath));
        }

        return $violations;
    }

    /**
     * The number of violations an entry stands for: its `count` when it is a
     * positive integer, 1 otherwise.
     *
     * @param array<mixed, mixed> $entry
     * @return positive-int
     */
    public function entryCount(array $entry): int
    {
        $count = $entry['count'] ?? 1;

        return is_int($count) && $count > 0 ? $count : 1;
    }

    /**
     * @param list<string> $messagePathPrefixes
     * @return array<string, positive-int>
     */
    private function loadSignatures(
        string $baselinePath,
        string $basePath,
        string $normalisedBasePath,
        array $messagePathPrefixes,
    ): array {
        $signatures = [];

        foreach ($this->entries($baselinePath, $basePath) as $violation) {
            if (! is_array($violation)) {
                continue;
            }

            $signature              = $this->arraySignature($violation, $normalisedBasePath, $messagePathPrefixes);
            $signatures[$signature] = ($signatures[$signature] ?? 0) + $this->entryCount($violation);
        }

        return $signatures;
    }

    /**
     * @param array<mixed, mixed> $violation
     * @param list<string> $messagePathPrefixes
     */
    private function arraySignature(
        array $violation,
        string $normalisedBasePath,
        array $messagePathPrefixes,
    ): string {
        $file         = $this->stringValue($violation['file'] ?? null);
        $relativeFile = Path::relativeTo($file, $normalisedBasePath);

        return (string) json_encode([
            'rule'    => $this->stringValue($violation['rule'] ?? null),
            'message' => $this->relativeMessagePath(
                $this->stringValue($violation['message'] ?? null),
                $file,
                $relativeFile,
                $messagePathPrefixes,
            ),
            'file'    => $relativeFile,
            'class'   => $this->stringValue($violation['class'] ?? null),
            'layer'   => $violation['layer'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function stringValue(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return (string) $value;
    }

    /** @param list<string> $messagePathPrefixes */
    private function signature(
        RuleViolation $ruleViolation,
        string $normalisedBasePath,
        array $messagePathPrefixes,
    ): string {
        $relativeFile = Path::relativeTo($ruleViolation->file, $normalisedBasePath);

        return (string) json_encode([
            'rule'    => $ruleViolation->ruleKey,
            'message' => $this->relativeMessagePath(
                $ruleViolation->message,
                $ruleViolation->file,
                $relativeFile,
                $messagePathPrefixes,
            ),
            'file'    => $relativeFile,
            'class'   => $ruleViolation->className,
            'layer'   => $ruleViolation->layer,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @param list<string> $messagePathPrefixes */
    private function relativeMessagePath(
        string $message,
        string $file,
        string $relativeFile,
        array $messagePathPrefixes,
    ): string {
        return str_replace(
            $messagePathPrefixes,
            '',
            str_replace($file, $relativeFile, $message),
        );
    }

    /** @return list<string> */
    private function messagePathPrefixes(string $basePath, string $normalisedBasePath): array
    {
        $prefixes = [];

        // The message may spell the path differently from `file` (unresolved "..",
        // backslashes on Windows, ...), so strip the base path itself too.
        foreach ([rtrim($basePath, '/\\'), $normalisedBasePath] as $base) {
            if ($base === '') {
                continue;
            }

            $prefixes[$base . '/']                          = true;
            $prefixes[str_replace('/', '\\', $base) . '\\'] = true;
        }

        return array_keys($prefixes);
    }
}
