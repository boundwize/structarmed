<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\File;

use Boundwize\StructArmed\Util\Path;
use UnexpectedValueException;

use function dirname;
use function filetype;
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
     * @param array<string, bool> $scanRoots Configured directories mapped to whether they were visited.
     * @return list<string>
     */
    public function collect(
        string $directory,
        SkipPathMatcher $skipPathMatcher,
        array &$scanRoots = []
    ): array {
        // Walking from the canonical root keeps every entry canonical, since symlinks
        // are pruned and entry names are joined verbatim, so no per-file realpath() is
        // needed. Not so for a filesystem root (its own parent), whose children are
        // joined as "//name", nor on Windows, where a junction is not reported as a link.
        $canonicalDirectory = realpath($directory);
        $isCanonical        = PHP_OS_FAMILY !== 'Windows'
            && $canonicalDirectory !== false
            && dirname($canonicalDirectory) !== $canonicalDirectory;

        $files = [];
        $this->collectInto(
            $files,
            $isCanonical ? $canonicalDirectory : $directory,
            $skipPathMatcher,
            $isCanonical,
            $scanRoots
        );

        return $files;
    }

    /**
     * @param list<string> $files
     * @param array<string, bool> $scanRoots
     */
    private function collectInto(
        array &$files,
        string $directory,
        SkipPathMatcher $skipPathMatcher,
        bool $isCanonical,
        array &$scanRoots
    ): void {
        if ($isCanonical && isset($scanRoots[$directory])) {
            if ($scanRoots[$directory]) {
                return;
            }

            $scanRoots[$directory] = true;
        }

        $names = @scandir($directory, SCANDIR_SORT_NONE);

        // A directory left out silently would pass the analysis with files missing.
        if ($names === false) {
            throw new UnexpectedValueException(sprintf('Failed to read directory [%s].', $directory));
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $directory . '/' . $name;
            // One lstat() per entry: a symlink is reported as "link", so it is neither walked nor collected.
            // Nor is a Windows junction, reported as "unknown" next to a notice, hence the silencing.
            $type = @filetype($path);

            if ($type !== 'dir' && ($type !== 'file' || ! str_ends_with($name, '.php'))) {
                continue;
            }

            if ($skipPathMatcher->isSkipped($path, $isCanonical)) {
                continue;
            }

            if ($type === 'dir') {
                $this->collectInto($files, $path, $skipPathMatcher, $isCanonical, $scanRoots);

                continue;
            }

            $files[] = $isCanonical ? Path::normaliseCanonical($path) : Path::normalise($path, canonicalise: true);
        }
    }
}
