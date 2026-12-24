<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractPhpParserFixableRule;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\Scalar\AddNumericLiteralSeparatorsVisitor;
use Boundwize\StructArmed\Rule\RuleViolation;
use InvalidArgumentException;
use PhpParser\NodeVisitor;

use function abs;
use function implode;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_split;
use function strrev;

/**
 * Requires large plain decimal numeric literals to group the digits before
 * their optional decimal point with PHP separators. Other numeric syntaxes
 * are deliberately ignored.
 */
final readonly class LargeNumericLiteralMustUseSeparatorRule extends AbstractPhpParserFixableRule implements
    FileAnalysisRuleInterface
{
    private PhpFileFinder $phpFileFinder;

    /**
     * @param list<string>|null $sourcePaths
     * @param int $minimum The minimum numeric literal value that requires separators. Must be at least
     *                     {@see FileAnalysis::LARGE_NUMERIC_LITERAL_MINIMUM}, as smaller literals are not collected.
     */
    public function __construct(
        private int $minimum = 1_000_000,
        ?array $sourcePaths = null,
        ?PhpFileFinder $phpFileFinder = null,
    ) {
        if ($this->minimum < FileAnalysis::LARGE_NUMERIC_LITERAL_MINIMUM) {
            throw new InvalidArgumentException('The minimum must be at least 1000.');
        }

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

    protected function createFixerVisitor(RuleViolation $ruleViolation): NodeVisitor
    {
        $literal = $ruleViolation->largeNumericLiteral;

        return new AddNumericLiteralSeparatorsVisitor(
            $ruleViolation->line,
            $literal,
            $literal !== null ? $this->formatDecimalLiteral($literal) : null,
        );
    }

    /**
     * @param array<string, FileAnalysis> $fileAnalyses
     * @return list<RuleViolation>
     */
    private function evaluateFiles(array $fileAnalyses): array
    {
        $violations = [];

        foreach ($fileAnalyses as $file => $fileAnalysis) {
            foreach ($fileAnalysis->largeNumericLiterals as [$line, $literal, $value]) {
                if (abs($value) < $this->minimum || str_contains($literal, '_')) {
                    continue;
                }

                $replacement = $this->formatDecimalLiteral($literal);

                if ($replacement === null || $replacement === $literal) {
                    continue;
                }

                $violations[] = new RuleViolation(
                    message: sprintf(
                        'Numeric literal [%s] must use separator formatting [%s]',
                        $literal,
                        $replacement,
                    ),
                    file: $file,
                    line: $line,
                    className: '',
                    largeNumericLiteral: $literal,
                );
            }
        }

        return $violations;
    }

    private function formatDecimalLiteral(string $literal): ?string
    {
        if (preg_match('/^(?:0|[1-9][0-9]*)$/D', $literal) === 1) {
            return $this->groupDigits($literal);
        }

        if (preg_match('/^([0-9]+)\.([0-9]*)$/D', $literal, $matches) !== 1) {
            return null;
        }

        return $this->groupDigits($matches[1]) . '.' . $matches[2];
    }

    private function groupDigits(string $digits): string
    {
        return strrev(implode('_', str_split(strrev($digits), 3)));
    }
}
