<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\File;

use Boundwize\StructArmed\Util\Path;
use UnexpectedValueException;

use function dirname;
use function is_dir;
use function is_link;
use function realpath;
use function scandir;
use function sprintf;
use function str_ends_with;

use const PHP_OS_FAMILY;
use const SCANDIR_SORT_NONE;

/**
 * Recursively collects PHP files under a directory, pruning skipped paths
 * while traversing so skipped directories are never descended into.
 */
final readonly class PhpFileCollector
{
    /**
     * @return list<string>
     */
    public function collect(string $directory, SkipPathMatcher $skipPathMatcher): array
    {
        // Walking from the canonical root keeps every entry canonical, since symlinks
        // are pruned and entry names are joined verbatim, so no per-file realpath() is
        // needed. Not so for a filesystem root (its own parent), whose children are joined
        // as "//name", nor on Windows, where is_link() misses junctions.
        $canonicalDirectory = realpath($directory);
        $isCanonical        = PHP_OS_FAMILY !== 'Windows'
            && $canonicalDirectory !== false
            && dirname($canonicalDirectory) !== $canonicalDirectory;
        $rootDirectory      = $isCanonical ? $canonicalDirectory : $directory;

        $files = [];
        $this->collectInto($rootDirectory, $skipPathMatcher, $isCanonical, $files);

        return $files;
    }

    /**
     * @param list<string> $files
     */
    private function collectInto(
        string $directory,
        SkipPathMatcher $skipPathMatcher,
        bool $isCanonical,
        array &$files
    ): void {
        $names = @scandir($directory, SCANDIR_SORT_NONE);
        if ($names === false) {
            throw new UnexpectedValueException(sprintf('Failed to open directory "%s"', $directory));
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $pathname = $directory . '/' . $name;
            if (is_link($pathname)) {
                continue;
            }

            $isDirectory = is_dir($pathname);
            if (! $isDirectory && ! str_ends_with($name, '.php')) {
                continue;
            }

            if ($skipPathMatcher->isSkipped($pathname, $isCanonical)) {
                continue;
            }

            if ($isDirectory) {
                $this->collectInto($pathname, $skipPathMatcher, $isCanonical, $files);

                continue;
            }

            $files[] = Path::normalise($pathname, canonicalise: ! $isCanonical);
        }
    }
}
