<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Composer;

use Boundwize\StructArmed\Util\Path;

use function array_key_exists;
use function array_keys;
use function dirname;
use function file_exists;
use function file_get_contents;
use function is_array;
use function is_int;
use function json_decode;

/**
 * Provides memoised decoded composer.json contents, treated as immutable during
 * a single analysis run: after the first call no filesystem access happens. The
 * memo is shared across instances because rules and presets create their own
 * Psr4PathResolver. AnalysisResultCache::clear() drops it, which the CLI runs
 * after every fix pass; any other caller that rewrites composer.json and then
 * re-evaluates in the same process must call clear() itself.
 */
final class ComposerJsonProvider
{
    /** @var array<string, array<string, mixed>|null> */
    private static array $decodedByFile = [];

    /** @var array<string, string|null> */
    private static array $basePathByDirectory = [];

    /** @var array<string, true> */
    private static array $missingFiles = [];

    /**
     * @return array<string, mixed>|null
     */
    public function config(string $basePath): ?array
    {
        $composerFile = Path::normalise(Path::resolve('composer.json', $basePath), canonicalise: true);

        if (array_key_exists($composerFile, self::$decodedByFile)) {
            return self::$decodedByFile[$composerFile];
        }

        return self::$decodedByFile[$composerFile] = file_exists($composerFile)
            ? $this->decode((string) file_get_contents($composerFile))
            : null;
    }

    /**
     * The nearest directory at or above $directory that holds a composer.json,
     * memoised for every directory walked on the way up. Each composer.json
     * probed and not found is kept for missingFiles(): a memoised lookup was
     * walked once already, so its candidates are on record until clear().
     */
    public function nearestBasePath(string $directory): ?string
    {
        if (array_key_exists($directory, self::$basePathByDirectory)) {
            return self::$basePathByDirectory[$directory];
        }

        $visited  = [];
        $basePath = null;

        while ($directory !== '' && $directory !== '.') {
            if (array_key_exists($directory, self::$basePathByDirectory)) {
                $basePath = self::$basePathByDirectory[$directory];
                break;
            }

            $visited[] = $directory;

            if (file_exists($directory . '/composer.json')) {
                $basePath = $directory;
                break;
            }

            self::$missingFiles[$directory . '/composer.json'] = true;

            $parent = dirname($directory);

            if ($parent === $directory) {
                break;
            }

            $directory = $parent;
        }

        foreach ($visited as $visitedDirectory) {
            self::$basePathByDirectory[$visitedDirectory] = $basePath;
        }

        return $basePath;
    }

    /**
     * Every composer.json consulted since the last clear(): the project one and
     * any nested one a rule read, whether or not the file exists.
     *
     * @return list<string>
     */
    public function files(): array
    {
        return array_keys(self::$decodedByFile);
    }

    /**
     * Every composer.json probed and not found by nearestBasePath() since the
     * last clear(): creating any of them changes the nearest base path of the
     * directories below it.
     *
     * @return list<string>
     */
    public function missingFiles(): array
    {
        return array_keys(self::$missingFiles);
    }

    public function clear(): void
    {
        self::$decodedByFile       = [];
        self::$basePathByDirectory = [];
        self::$missingFiles        = [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $contents): ?array
    {
        $composer = json_decode($contents, true);

        if (! is_array($composer)) {
            return null;
        }

        foreach ($composer as $key => $value) {
            if (is_int($key)) {
                return null;
            }
        }

        return $composer;
    }
}
