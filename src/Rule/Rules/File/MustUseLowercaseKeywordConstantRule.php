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
            $this->phpFileFinder->fileAnalysesFromScope($basePath, $architecture, $fileAnalyses, $skipPaths),
        );
    }

    protected function createFixerVisitor(RuleViolation $ruleViolation): NodeVisitor
    {
        return new LowercaseKeywordConstantVisitor($ruleViolation->line, $ruleViolation->constantName);
    }

    /**
     * @param array<string, FileAnalysis> $fileAnalyses
     * @return list<RuleViolation>
     */
    private function evaluateFiles(array $fileAnalyses): array
    {
        $violations = [];

        foreach ($fileAnalyses as $file => $fileAnalysis) {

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
