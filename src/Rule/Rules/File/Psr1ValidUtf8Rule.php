<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function array_keys;
use function sprintf;

final readonly class Psr1ValidUtf8Rule implements FileAnalysisRuleInterface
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
        $fileAnalyses = $this->phpFileFinder->fileContentAnalyses($basePath, $architecture, $skipPaths);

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
            if (! $fileAnalyses[$file]->hasValidUtf8) {
                $violations[] = new RuleViolation(
                    message: sprintf('File [%s] must use valid UTF-8 encoding', $file),
                    file: $file,
                    line: 1,
                    className: '',
                );
            }
        }

        return $violations;
    }
}
