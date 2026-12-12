<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractPhpParserFixableRule;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\ConstFetch\LowercaseKeywordConstantVisitor;
use Boundwize\StructArmed\Rule\RuleViolation;
use PhpParser\NodeVisitor;

use function array_keys;
use function ltrim;
use function sprintf;
use function strtolower;

/**
 * Requires the keyword constants `true`, `false`, and `null` to use their
 * canonical lowercase spelling. Only the spelling is checked and fixed: a
 * fully qualified `\TRUE` stays fully qualified and becomes `\true`.
 */
final readonly class MustUseLowercaseKeywordConstantRule extends AbstractPhpParserFixableRule implements
    FileAnalysisRuleInterface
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
        // Outside the analyser the spellings come from the same traversal it
        // runs, so there is a single place that recognises them.
        $fileAnalyses = $this->phpFileFinder->fileAnalyses($basePath, $architecture, $skipPaths);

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

    protected function createFixerVisitor(RuleViolation $ruleViolation): NodeVisitor
    {
        return new LowercaseKeywordConstantVisitor($ruleViolation->line, $ruleViolation->constantName);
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
            $fileAnalysis = $fileAnalyses[$file];

            foreach ($fileAnalysis->nonCanonicalKeywordConstants as [$line, $spelling]) {
                $violations[] = new RuleViolation(
                    message: sprintf(
                        'Keyword constant [%s] must use lowercase [%s]',
                        $spelling,
                        strtolower($spelling),
                    ),
                    file: $file,
                    line: $line,
                    className: '',
                    constantName: ltrim($spelling, '\\'),
                );
            }
        }

        return $violations;
    }
}
