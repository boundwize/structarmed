<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cache;

use function array_fill_keys;
use function array_intersect_key;
use function file_get_contents;
use function hash;
use function hash_file;
use function strlen;

/**
 * Provides memoised content hashes for files that are treated as immutable
 * during a single analysis run.
 */
final class FileHashProvider
{
    private const READ_BUFFER_SIZE = 65_536;

    /** @var array<string, string> */
    private array $hashes = [];

    public function hash(string $file): string
    {
        if (isset($this->hashes[$file])) {
            return $this->hashes[$file];
        }

        // Bound the temporary allocation; larger files use streaming hashing.
        $contents = @file_get_contents($file, length: self::READ_BUFFER_SIZE);

        if ($contents === false) {
            return '';
        }

        // An empty read may also be a directory; hash_file preserves its failure.
        $hash = $contents === '' || strlen($contents) === self::READ_BUFFER_SIZE
            ? @hash_file('xxh128', $file)
            : hash('xxh128', $contents);

        if ($hash === false) {
            return '';
        }

        return $this->hashes[$file] = $hash;
    }

    /**
     * @param list<string> $files
     */
    public function forFiles(array $files): self
    {
        $provider         = new self();
        $provider->hashes = array_intersect_key($this->hashes, array_fill_keys($files, true));

        return $provider;
    }

    public function clear(): void
    {
        $this->hashes = [];
    }
}
