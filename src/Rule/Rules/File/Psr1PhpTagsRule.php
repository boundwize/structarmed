<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\InlineHtmlOpeningTagMatcher;
use PhpParser\Error;
use PhpParser\Parser;
use PhpParser\ParserFactory;

use function array_keys;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function preg_match;
use function sprintf;
use function strlen;
use function substr;
use function substr_count;

use const T_HALT_COMPILER;
use const T_INLINE_HTML;
use const T_OPEN_TAG;

final readonly class Psr1PhpTagsRule implements FileAnalysisRuleInterface, FixableInterface
{
    private PhpFileFinder $phpFileFinder;

    /**
     * @param list<string>|null $sourcePaths
     */
    public function __construct(
        ?array $sourcePaths = null,
        ?PhpFileFinder $phpFileFinder = null,
    ) {
        $this->phpFileFinder = $phpFileFinder ?? new PhpFileFinder($sourcePaths);
    }

    public function evaluateProject(string $basePath, Architecture $architecture, array $skipPaths = []): ?RuleViolation
    {
        return $this->evaluateProjectAll($basePath, $architecture, $skipPaths)[0] ?? null;
    }

    /**
     * @param list<string> $skipPaths
     * @return RuleViolation[]
     */
    public function evaluateProjectAll(string $basePath, Architecture $architecture, array $skipPaths = []): array
    {
        $fileAnalyses = $this->phpFileFinder->fileStateAnalyses($basePath, $architecture, $skipPaths);

        return $this->evaluateFiles(array_keys($fileAnalyses), $fileAnalyses);
    }

    /**
     * @param array<string, FileAnalysis> $fileAnalyses
     * @param list<string> $skipPaths
     * @return RuleViolation[]
     */
    public function evaluateFileAnalyses(
        string $basePath,
        Architecture $architecture,
        array $fileAnalyses,
        array $skipPaths = [],
    ): array {
        return $this->evaluateFiles(
            $this->phpFileFinder->filesFromScope(
                $basePath,
                $architecture,
                array_keys($fileAnalyses),
                $skipPaths,
            ),
            $fileAnalyses,
        );
    }

    /**
     * @param list<string> $files
     * @param array<string, FileAnalysis> $fileAnalyses
     * @return list<RuleViolation>
     */
    private function evaluateFiles(array $files, array $fileAnalyses): array
    {
        $violations = [];

        foreach ($files as $file) {
            $invalidPhpTagLine = $fileAnalyses[$file]->invalidPhpTagLine;

            if ($invalidPhpTagLine === null) {
                continue;
            }

            $violations[] = new RuleViolation(
                message: sprintf('File [%s] must use only <?php and <?= PHP tags', $file),
                file: $file,
                line: $invalidPhpTagLine,
                className: '',
            );
        }

        return $violations;
    }

    public function fix(RuleViolation $ruleViolation): bool
    {
        if (! is_file($ruleViolation->file)) {
            return false;
        }

        // Created only to fix: the parser grammar is the largest file a run
        // loads, and a run that fixes nothing has no use for it.
        $parser    = (new ParserFactory())->createForNewestSupportedVersion();
        $code      = (string) file_get_contents($ruleViolation->file);
        $fixedCode = $this->fixInvalidTagOnLine($parser, $code, $ruleViolation->line);

        if ($fixedCode === null || $fixedCode === $code) {
            return false;
        }

        // The violation is file-level and reports only the first invalid tag,
        // so normalize every remaining invalid tag in the same fix pass.
        while (($remainingFixedCode = $this->fixInvalidTagOnLine($parser, $fixedCode, null)) !== null) {
            $fixedCode = $remainingFixedCode;
        }

        return file_put_contents($ruleViolation->file, $fixedCode) !== false;
    }

    private function fixInvalidTagOnLine(Parser $parser, string $code, ?int $line): ?string
    {
        try {
            $parser->parse($code);
        } catch (Error) {
            // Tokens remain available when parsing fails, allowing this file-level
            // fixer to normalize tags independently of unrelated syntax errors.
        }

        foreach ($parser->getTokens() as $token) {
            // What follows `__halt_compiler();` is raw data PHP never parses.
            if ($token->id === T_HALT_COMPILER) {
                break;
            }

            $replacement = $this->replacementForInvalidTag($token->id, $token->text, $token->line, $line);

            if ($replacement !== null) {
                $replaceAt   = $token->pos + $replacement['offset'];
                $afterOffset = $replaceAt + $replacement['length'];

                return substr($code, 0, $replaceAt)
                    . $this->normalizedTagReplacement($replacement['text'], substr($code, $afterOffset, 1))
                    . substr($code, $afterOffset);
            }
        }

        return null;
    }

    /**
     * Ensures the replaced `<?php` tag keeps a separator before the following
     * code. Short open tags such as `<?echo` tokenize as `<?` with the next
     * character in a separate token, so `<?php` alone would produce `<?phpecho`.
     */
    private function normalizedTagReplacement(string $text, string $nextChar): string
    {
        // The `<?php` open tag is only recognized when followed by whitespace or
        // end of file, so it needs a separator before adjacent code
        // (e.g. `<?echo` must not become `<?phpecho`).
        if ($text === '<?php' && $nextChar !== '' && preg_match('/^\s/', $nextChar) !== 1) {
            return '<?php ';
        }

        return $text;
    }

    /**
     * @return array{offset: int, length: int, text: string}|null
     */
    private function replacementForInvalidTag(int $id, string $text, int $tokenLine, ?int $targetLine): ?array
    {
        if ($id === T_OPEN_TAG) {
            if (($targetLine !== null && $tokenLine !== $targetLine) || ! $this->isInvalidOpenTag($text)) {
                return null;
            }

            $length = preg_match('/^<\?php/i', $text, $matches) === 1 ? strlen($matches[0]) : 2;

            return [
                'offset' => 0,
                'length' => $length,
                'text'   => '<?php',
            ];
        }

        if ($id !== T_INLINE_HTML) {
            return null;
        }

        $searchOffset = 0;

        while (($tagOffset = InlineHtmlOpeningTagMatcher::invalidInlineHtmlTagOffset($text, $searchOffset)) !== null) {
            $tagLine = $tokenLine + substr_count(substr($text, 0, $tagOffset), "\n");

            if ($targetLine === null || $tagLine === $targetLine) {
                return [
                    'offset' => $tagOffset,
                    'length' => 2,
                    'text'   => '<?php',
                ];
            }

            $searchOffset = $tagOffset + 2;
        }

        return null;
    }

    private function isInvalidOpenTag(string $text): bool
    {
        return preg_match('/^<\?php(?:\s|$)/', $text) !== 1;
    }
}
