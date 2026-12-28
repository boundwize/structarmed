<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cache;

use function array_fill_keys;
use function array_intersect_key;
use function bin2hex;
use function hash_file;

/**
 * Provides memoised content hashes for files that are treated as immutable
 * during a single analysis run.
 */
final class FileHashProvider
{
    /** @var array<string, string> */
    private array $binaryHashes = [];

    public function hash(string $file): string
    {
        if (! isset($this->binaryHashes[$file])) {
            $hash = @hash_file('xxh128', $file, binary: true);
            if ($hash === false) {
                return '';
            }

            $this->binaryHashes[$file] = $hash;
        }

        // Keep 16 bytes per hash in memory and preserve the hex format used by the cache.
        return bin2hex($this->binaryHashes[$file]);
    }

    /**
     * @param list<string> $files
     */
    public function forFiles(array $files): self
    {
        $provider               = new self();
        $provider->binaryHashes = array_intersect_key($this->binaryHashes, array_fill_keys($files, true));

        return $provider;
    }

    public function clear(): void
    {
        $this->binaryHashes = [];
    }
}
