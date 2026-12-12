<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Utf8Encoding;

use function array_keys;
use function file_get_contents;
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
        $files = [];

        // Outside the analyser the contents alone answer the question, so no file is parsed.
        foreach ($this->phpFileFinder->files($basePath, $architecture, $skipPaths) as $file) {
            if (! Utf8Encoding::isValid((string) file_get_contents($file))) {
                $files[] = $file;
            }
        }

        return $this->evaluateFiles($files);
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
        $scopeFiles = array_keys($fileAnalyses);
        $files      = [];

        foreach ($this->phpFileFinder->filesFromScope($basePath, $architecture, $scopeFiles, $skipPaths) as $file) {
            if (! $fileAnalyses[$file]->hasValidUtf8) {
                $files[] = $file;
            }
        }

        return $this->evaluateFiles($files);
    }

    /**
     * @param list<string> $files The files that violate the rule.
     * @return list<RuleViolation>
     */
    private function evaluateFiles(array $files): array
    {
        $violations = [];

        foreach ($files as $file) {
            $violations[] = new RuleViolation(
                message: sprintf('File [%s] must use valid UTF-8 encoding', $file),
                file: $file,
                line: 1,
                className: '',
            );
        }

        return $violations;
    }
}
