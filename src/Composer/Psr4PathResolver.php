<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Composer;

use Boundwize\StructArmed\Util\Path;

use function array_merge;
use function array_values;
use function is_array;
use function is_string;
use function str_contains;
use function str_starts_with;
use function trim;

final readonly class Psr4PathResolver
{
    public function __construct(
        private ComposerJsonProvider $composerJsonProvider = new ComposerJsonProvider(),
    ) {
    }

    /**
     * @return list<string>
     */
    public function paths(string $basePath): array
    {
        $composer = $this->composerConfig($basePath);

        if ($composer === null) {
            return [];
        }

        return $this->normalisePaths($this->psr4Paths($composer));
    }

    /**
     * @return array<string, list<string>>
     */
    public function namespacePaths(string $basePath): array
    {
        $composer = $this->composerConfig($basePath);

        if ($composer === null) {
            return [];
        }

        $mappings = [];

        foreach ($this->psr4Mappings($composer) as $namespace => $pathConfig) {
            $paths = [];

            foreach ($pathConfig as $path) {
                if (is_string($path)) {
                    $paths[] = $path;
                }
            }

            $paths = $this->normalisePaths($paths);

            if ($paths === []) {
                continue;
            }

            $mappings[$this->normaliseNamespace($namespace)] = $paths;
        }

        return $mappings;
    }

    /**
     * PSR-4 paths resolved against the composer.json directory that declares them.
     *
     * @return list<string>
     */
    public function canonicalPaths(string $basePath): array
    {
        $paths = [];

        foreach ($this->paths($basePath) as $path) {
            $paths[] = Path::normalise(Path::resolve($path, $basePath), canonicalise: true);
        }

        return $paths;
    }

    public function nearestBasePath(string $directory): ?string
    {
        return $this->composerJsonProvider->nearestBasePath($directory);
    }

    /**
     * A module may ship its own composer.json (nwidart/laravel-modules,
     * wikimedia/composer-merge-plugin): the nearest one between the source path
     * and the project root, or null when the project composer.json is the nearest.
     */
    public function nestedBasePath(string $sourcePath, string $basePath): ?string
    {
        $canonicalBase = Path::normalise($basePath, canonicalise: true);
        $sourcePath    = Path::normalise(Path::resolve(trim($sourcePath), $canonicalBase), canonicalise: true);

        // A missing out-of-project path keeps its "../" and must not be walked as if inside.
        if (str_contains($sourcePath, '/../')) {
            return null;
        }

        $nestedBasePath = $this->nearestBasePath($sourcePath);

        return $nestedBasePath !== null && str_starts_with($nestedBasePath, $canonicalBase . '/')
            ? $nestedBasePath
            : null;
    }

    /**
     * The project base path, followed by the nested composer.json directory of each source path.
     *
     * @param list<string> $sourcePaths
     * @return list<string>
     */
    public function basePaths(string $basePath, array $sourcePaths): array
    {
        $basePaths = [$basePath => $basePath];

        foreach ($sourcePaths as $sourcePath) {
            $nestedBasePath = $this->nestedBasePath($sourcePath, $basePath);

            if ($nestedBasePath !== null) {
                $basePaths[$nestedBasePath] = $nestedBasePath;
            }
        }

        return array_values($basePaths);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function composerConfig(string $basePath): ?array
    {
        return $this->composerJsonProvider->config($basePath);
    }

    /**
     * @param array<string, mixed> $composer
     * @return list<string>
     */
    private function psr4Paths(array $composer): array
    {
        $paths = [];

        foreach ($this->psr4Mappings($composer) as $pathConfig) {
            foreach ($pathConfig as $path) {
                if (is_string($path)) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /**
     * @param array<string, mixed> $composer
     * @return array<string, array<mixed>>
     */
    private function psr4Mappings(array $composer): array
    {
        $mappings = [];

        foreach (['autoload', 'autoload-dev'] as $section) {
            $autoload = $composer[$section] ?? [];

            if (! is_array($autoload)) {
                continue;
            }

            $psr4 = $autoload['psr-4'] ?? [];

            if (! is_array($psr4)) {
                continue;
            }

            foreach ($psr4 as $namespace => $pathConfig) {
                if (is_string($namespace)) {
                    $mappings[$namespace] = array_merge(
                        $mappings[$namespace] ?? [],
                        (array) $pathConfig
                    );
                }
            }
        }

        return $mappings;
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function normalisePaths(array $paths): array
    {
        $normalised = [];

        foreach ($paths as $path) {
            $path = Path::normalise(trim($path));

            if ($path !== '' && $path !== '.') {
                $normalised[$path] = $path;
            }
        }

        return array_values($normalised);
    }

    private function normaliseNamespace(string $namespace): string
    {
        $namespace = trim($namespace, '\\');

        return $namespace === '' ? '' : $namespace . '\\';
    }
}
