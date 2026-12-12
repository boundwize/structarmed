<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;

interface FileAnalysisRuleInterface extends MultipleProjectRuleViolationInterface
{
    /**
     * Evaluates the file analyses the analyser already collected, instead of analysing the files again.
     *
     * @param array<string, FileAnalysis> $fileAnalyses Keyed by the normalised, canonical file path.
     * @param list<string> $skipPaths
     * @return RuleViolation[]
     */
    public function evaluateFileAnalyses(
        string $basePath,
        Architecture $architecture,
        array $fileAnalyses,
        array $skipPaths = [],
    ): array;
}
