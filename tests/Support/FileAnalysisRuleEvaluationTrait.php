<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Support;

use Boundwize\StructArmed\Analyser\Capture\FileAnalysisProvider;
use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\File\PhpFileCollector;
use Boundwize\StructArmed\File\SkipPathMatcher;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function is_dir;

trait FileAnalysisRuleEvaluationTrait
{
    /**
     * Evaluates the rule the way the analyser does: every PHP file below the base path is
     * analysed once, and the rule receives the collected file analyses.
     *
     * @param list<string> $skipPaths
     * @param string|null $scanPath Directory holding the analysed files, when it is not the base path.
     * @return RuleViolation[]
     */
    private function evaluateFileRule(
        FileAnalysisRuleInterface $fileAnalysisRule,
        string $basePath,
        Architecture $architecture,
        array $skipPaths = [],
        ?string $scanPath = null,
    ): array {
        $scanPath ??= $basePath;
        $files      = is_dir($scanPath)
            ? (new PhpFileCollector())->collect($scanPath, SkipPathMatcher::compile($scanPath, []))
            : [];

        $fileAnalyses = FileAnalysisProvider::forScope(
            (new AnalysisNodeExtractor())->extract($files)->fileAnalyses,
            $files,
        )->analyses();

        return $fileAnalysisRule->evaluateFileAnalyses($basePath, $architecture, $fileAnalyses, $skipPaths);
    }

    /**
     * @param list<string> $skipPaths
     */
    private function firstFileRuleViolation(
        FileAnalysisRuleInterface $fileAnalysisRule,
        string $basePath,
        Architecture $architecture,
        array $skipPaths = [],
    ): ?RuleViolation {
        return $this->evaluateFileRule($fileAnalysisRule, $basePath, $architecture, $skipPaths)[0] ?? null;
    }
}
