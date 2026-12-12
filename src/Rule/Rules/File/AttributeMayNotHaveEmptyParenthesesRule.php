<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractPhpParserFixableRule;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\Attribute\RemoveAttributeParenthesesVisitor;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

/**
 * PER Coding Style: an attribute that passes no argument omits the
 * parentheses after its name — `#[Foo]`, not `#[Foo()]`.
 *
 * @see https://www.php-fig.org/per/coding-style/#12-attributes
 */
final readonly class AttributeMayNotHaveEmptyParenthesesRule extends AbstractPhpParserFixableRule implements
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
     * @return list<RuleViolation>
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

    protected function createFixerVisitor(RuleViolation $ruleViolation): RemoveAttributeParenthesesVisitor
    {
        return new RemoveAttributeParenthesesVisitor($ruleViolation->line);
    }

    /**
     * @param array<string, FileAnalysis> $fileAnalyses
     * @return list<RuleViolation>
     */
    private function evaluateFiles(array $fileAnalyses): array
    {
        $violations = [];

        foreach ($fileAnalyses as $file => $fileAnalysis) {

            foreach ($fileAnalysis->attributesWithEmptyParentheses as [$line, $attributeName]) {
                $violations[] = new RuleViolation(
                    message: sprintf('Attribute [%s] may not have empty parentheses', $attributeName),
                    file: $file,
                    line: $line,
                    className: '',
                );
            }
        }

        return $violations;
    }
}
