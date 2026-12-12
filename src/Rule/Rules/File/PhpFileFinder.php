<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\File\SkipPathMatcher;
use Boundwize\StructArmed\Util\Path;

use function array_unique;
use function array_values;
use function str_ends_with;
use function str_starts_with;

/**
 * @internal
 */
final readonly class PhpFileFinder
{
    /**
     * @param list<string>|null $sourcePaths
     */
    public function __construct(
        private ?array $sourcePaths = null,
        private Psr4PathResolver $psr4PathResolver = new Psr4PathResolver(),
    ) {
    }

    /**
     * Selects the analyses of the configured PHP source files from an already analysed candidate set.
     *
     * @param array<string, FileAnalysis> $fileAnalyses Keyed by the normalised, canonical file path.
     * @param list<string> $skipPaths
     * @return array<string, FileAnalysis>
     */
    public function fileAnalysesFromScope(
        string $basePath,
        Architecture $architecture,
        array $fileAnalyses,
        array $skipPaths = [],
    ): array {
        $skipPathMatcher   = SkipPathMatcher::compile($basePath, $skipPaths);
        $directoryPrefixes = [];
        $sourceFiles       = [];

        foreach ($this->sourcePaths($basePath, $architecture) as $sourcePath) {
            $normalisedSourcePath = Path::normalise(Path::resolve($sourcePath, $basePath), canonicalise: true);

            // a source path may point to a single PHP file, matched exactly
            $sourceFiles[$normalisedSourcePath] = true;
            $directoryPrefixes[]                = $normalisedSourcePath . '/';
        }

        $scopedFileAnalyses = [];

        foreach ($fileAnalyses as $scopeFile => $fileAnalysis) {
            if (! str_ends_with($scopeFile, '.php')) {
                continue;
            }

            if ($skipPathMatcher->isSkipped($scopeFile)) {
                continue;
            }

            if (isset($sourceFiles[$scopeFile])) {
                $scopedFileAnalyses[$scopeFile] = $fileAnalysis;
                continue;
            }

            foreach ($directoryPrefixes as $directoryPrefix) {
                if (str_starts_with($scopeFile, $directoryPrefix)) {
                    $scopedFileAnalyses[$scopeFile] = $fileAnalysis;
                    continue 2;
                }
            }
        }

        return $scopedFileAnalyses;
    }

    /**
     * Without own source paths the finder follows the Analyser: a 'Source'
     * layer the architecture defines bounds the files, and only an undefined
     * or empty one falls back to the composer.json PSR-4 paths.
     *
     * @return list<string>
     */
    private function sourcePaths(string $basePath, Architecture $architecture): array
    {
        $sourcePaths = $this->sourcePaths ?? $this->definedSourcePaths($architecture);

        if ($sourcePaths === null) {
            return $this->psr4PathResolver->paths($basePath);
        }

        return array_values(array_unique($sourcePaths));
    }

    /** @return list<string>|null */
    private function definedSourcePaths(Architecture $architecture): ?array
    {
        $sourcePaths = $architecture->getLayers()['Source'] ?? null;

        if ($sourcePaths === null || $sourcePaths === []) {
            return null;
        }

        return (array) $sourcePaths;
    }
}
