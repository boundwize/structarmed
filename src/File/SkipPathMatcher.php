<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\File;

use Boundwize\StructArmed\Util\Path;
use WeakReference;

use function array_unique;
use function array_values;
use function fnmatch;
use function implode;
use function realpath;
use function sort;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function substr;

/**
 * Compiles skip paths once and decides whether a given path is skipped.
 *
 * A non-glob skip path is matched as every location it may refer to, all at once:
 *  - the canonical path on disk, if it exists (resolved from the current working
 *    directory, or absolute),
 *  - the path resolved against the base path (absolute paths are kept as-is).
 * An absolute path therefore matches only that absolute location; it is not
 * re-anchored under the base path.
 *
 * A glob pattern is matched against both the absolute path and the base-relative path,
 * and matching directories also skip their descendants.
 *
 * Live instances are shared per (base path, skip paths) pair, ignoring skip path
 * order and duplicates, and memoise per-path
 * results, since the same decision is requested for the same file by many rules.
 */
final class SkipPathMatcher
{
    /** @var array<string, WeakReference<self>> */
    private static array $instances = [];

    private readonly string $normalisedBasePathWithSlash;

    /**
     * Canonical skip path prefixes, each with a trailing slash so a single
     * str_starts_with() against "$path/" covers both exact and prefix matches.
     *
     * @var list<string>
     */
    private readonly array $pathPrefixesWithSlash;

    /**
     * Glob patterns with "/*" appended, matched against "$path/" so a single
     * fnmatch() covers both the exact path and its descendants.
     *
     * @var list<string>
     */
    private readonly array $patterns;

    private readonly bool $hasMatchers;

    /** @var array<string, bool> */
    private array $results = [];

    /**
     * @param list<string> $skipPaths
     */
    public static function compile(string $basePath, array $skipPaths): self
    {
        $skipPaths = array_unique($skipPaths);
        sort($skipPaths);

        $cacheKey = $basePath . "\0" . implode("\0", $skipPaths);

        $instance = (self::$instances[$cacheKey] ?? null)?->get();

        if ($instance !== null) {
            return $instance;
        }

        $instance                   = new self($basePath, $skipPaths, $cacheKey);
        self::$instances[$cacheKey] = WeakReference::create($instance);

        return $instance;
    }

    /**
     * @param list<string> $skipPaths
     */
    private function __construct(string $basePath, array $skipPaths, private readonly string $cacheKey)
    {
        $normalisedBasePath                = Path::normalise($basePath, canonicalise: true);
        $this->normalisedBasePathWithSlash = $normalisedBasePath . '/';

        $pathPrefixes = [];
        $patterns     = [];

        foreach ($skipPaths as $skipPath) {
            $normalisedSkipPath = Path::normalise($skipPath);

            if (strpbrk($skipPath, '*?[') !== false) {
                // Without FNM_PATHNAME, the appended wildcard also matches nested descendants.
                $patterns[] = $normalisedSkipPath . '/*';

                continue;
            }

            $canonicalSkipPath = realpath($skipPath);
            if ($canonicalSkipPath !== false) {
                $pathPrefixes[] = Path::normalise($canonicalSkipPath);
            }

            $pathPrefixes[] = Path::normalise(
                Path::resolve($normalisedSkipPath, $normalisedBasePath),
                canonicalise: true
            );
        }

        $pathPrefixesWithSlash = [];
        foreach (array_unique($pathPrefixes) as $pathPrefix) {
            $pathPrefixesWithSlash[] = $pathPrefix . '/';
        }

        $this->pathPrefixesWithSlash = $pathPrefixesWithSlash;
        $this->patterns              = array_values(array_unique($patterns));
        $this->hasMatchers           = $pathPrefixesWithSlash !== [] || $this->patterns !== [];
    }

    public function __destruct()
    {
        // Release the key too, so completed analyses leave no registry entries.
        // A clone must not remove the original instance's entry.
        if ((self::$instances[$this->cacheKey] ?? null)?->get() === $this) {
            unset(self::$instances[$this->cacheKey]);
        }
    }

    /**
     * Pass $isCanonical only for a path the caller guarantees is already canonical
     * (e.g. found by walking a canonical directory without following symlinks),
     * so it is normalised without realpath().
     */
    public function isSkipped(string $path, bool $isCanonical = false): bool
    {
        if (! $this->hasMatchers) {
            return false;
        }

        return $this->results[$path] ??= $this->computeIsSkipped(
            Path::normalise($path, canonicalise: ! $isCanonical)
        );
    }

    /**
     * Match a path that the caller has already canonicalised and normalised.
     *
     * @internal
     */
    public function isSkippedNormalised(string $path): bool
    {
        if (! $this->hasMatchers) {
            return false;
        }

        return $this->results[$path] ??= $this->computeIsSkipped($path);
    }

    private function computeIsSkipped(string $normalisedPath): bool
    {
        $pathWithSlash = $normalisedPath . '/';

        foreach ($this->pathPrefixesWithSlash as $pathPrefixWithSlash) {
            if (str_starts_with($pathWithSlash, $pathPrefixWithSlash)) {
                return true;
            }
        }

        if ($this->patterns === []) {
            return false;
        }

        $relativePathWithSlash = str_starts_with($pathWithSlash, $this->normalisedBasePathWithSlash)
            ? substr($pathWithSlash, strlen($this->normalisedBasePathWithSlash))
            : $pathWithSlash;

        foreach ($this->patterns as $pattern) {
            if (fnmatch($pattern, $pathWithSlash) || fnmatch($pattern, $relativePathWithSlash)) {
                return true;
            }
        }

        return false;
    }
}
