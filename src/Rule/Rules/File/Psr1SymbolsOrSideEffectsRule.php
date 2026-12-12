<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class Psr1SymbolsOrSideEffectsRule implements FileAnalysisRuleInterface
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

    /**
     * @param array<string, FileAnalysis> $fileAnalyses
     * @return list<RuleViolation>
     */
    private function evaluateFiles(array $fileAnalyses): array
    {
        $violations = [];

        foreach ($fileAnalyses as $file => $fileAnalysis) {

            if (! $fileAnalysis->hasValidAst) {
                continue;
            }

            if ($fileAnalysis->declaresSymbols && $fileAnalysis->hasSideEffects) {
                $violations[] = new RuleViolation(
                    message: sprintf(
                        'File [%s] should either declare symbols or cause side effects, not both',
                        $file
                    ),
                    file: $file,
                    line: $fileAnalysis->sideEffectLine,
                    className: '',
                );
            }
        }

        return $violations;
    }
}
