<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Utf8Encoding;

use function array_keys;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function sprintf;
use function substr;

final readonly class Psr1Utf8WithoutBomRule implements FileAnalysisRuleInterface, FixableInterface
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
            if ($fileAnalyses[$file]->hasUtf8Bom) {
                $violations[] = new RuleViolation(
                    message: sprintf('File [%s] must use UTF-8 without BOM', $file),
                    file: $file,
                    line: 1,
                    className: '',
                );
            }
        }

        return $violations;
    }

    public function fix(RuleViolation $ruleViolation): bool
    {
        if (! is_file($ruleViolation->file)) {
            return false;
        }

        $code = (string) file_get_contents($ruleViolation->file);

        if (! Utf8Encoding::hasBom($code)) {
            return false;
        }

        return file_put_contents($ruleViolation->file, substr($code, 3)) !== false;
    }
}
