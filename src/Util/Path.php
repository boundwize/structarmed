<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Util;

use function array_slice;
use function count;
use function explode;
use function implode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function realpath;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

final class Path
{
    /** @var array<string, string> */
    private static array $normalisedPaths = [];

    /** @var array<string, string> */
    private static array $resolvedPaths = [];

    public static function normalise(string $path, bool $canonicalise = false): string
    {
        if ($canonicalise) {
            if (isset(self::$normalisedPaths[$path])) {
                return self::$normalisedPaths[$path];
            }

            $normalisedPath = self::normalise(realpath($path) ?: $path);

            // Reuse the input string when it is already normalised, so the cache
            // does not retain a second copy of every collected file path.
            if ($normalisedPath === $path) {
                $normalisedPath = $path;
            }

            return self::$normalisedPaths[$path] = $normalisedPath;
        }

        $isUnc = str_starts_with($path, '\\\\') || str_starts_with($path, '//');
        $path  = str_replace('\\', '/', $path);

        if (str_contains($path, '//')) {
            $path = (string) preg_replace('#/+#', '/', $path);
        }

        if ($isUnc) {
            $path = '//' . ltrim($path, '/');
        } elseif (str_starts_with($path, './')) {
            do {
                $path = substr($path, 2);
            } while (str_starts_with($path, './'));

            if ($path === '') {
                $path = '.';
            }
        }

        return rtrim($path, '/');
    }

    public static function resolve(string $path, string $basePath): string
    {
        if (self::isAbsolute($path)) {
            return $path;
        }

        return self::$resolvedPaths[$basePath . "\0" . $path] ??= rtrim($basePath, '/\\') . '/' . $path;
    }

    public static function isAnalysableFile(string $path, string $basePath): bool
    {
        if (str_ends_with($path, '.php')) {
            return true;
        }

        if (! str_ends_with($path, 'composer.json')) {
            return false;
        }

        $resolvedPath = self::resolve($path, $basePath);

        return self::normalise($resolvedPath, canonicalise: true) === self::normalise(
            self::resolve('composer.json', $basePath),
            canonicalise: true,
        );
    }

    /**
     * Expresses $path relative to an already normalised, canonical base path.
     */
    public static function relativeTo(string $path, string $normalisedBasePath): string
    {
        $normalisedPath = self::normalise(self::resolve($path, $normalisedBasePath), canonicalise: true);

        if ($normalisedPath === $normalisedBasePath) {
            return '';
        }

        if (str_starts_with($normalisedPath, $normalisedBasePath . '/')) {
            return substr($normalisedPath, strlen($normalisedBasePath) + 1);
        }

        // Out-of-tree file (e.g. a PSR-4 path such as "../shared/src/"): walk up to the
        // common ancestor so the result stays portable between checkouts.
        $baseSegments = explode('/', $normalisedBasePath);
        $pathSegments = explode('/', $normalisedPath);
        $common       = 0;

        while (
            isset($baseSegments[$common], $pathSegments[$common])
            && $baseSegments[$common] === $pathSegments[$common]
        ) {
            ++$common;
        }

        if ($common === 0) {
            return $normalisedPath;
        }

        return str_repeat('../', count($baseSegments) - $common) . implode('/', array_slice($pathSegments, $common));
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('#^[A-Za-z]:[/\\\\]#', $path) === 1;
    }
}
