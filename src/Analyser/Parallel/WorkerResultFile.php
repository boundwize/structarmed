<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Parallel;

use Generator;

use function array_slice;
use function count;
use function fclose;
use function fgets;
use function fwrite;
use function max;
use function serialize;
use function sqrt;
use function stream_get_contents;
use function strlen;
use function unserialize;

/**
 * The file a worker hands its result to the coordinator in: a sequence of
 * chunks, each holding the next entries of every node list, written as its
 * length on a line of its own followed by its serialize() output.
 *
 * unserialize() calls no __unserialize() before it has parsed its whole input:
 * until then every node also exists as a hash table of its properties. For a
 * result in one piece that is a hash table per node of the worker, several
 * times the size of the node graph they turn into; in chunks, it is one per
 * node of a chunk, and the memory is reused by the next one.
 *
 * @internal
 */
final readonly class WorkerResultFile
{
    /**
     * Only the last chunk carries $rest, the error among it, so a result
     * without one was cut short, e.g. by a worker killed while writing it.
     *
     * @param array<string, array<mixed>> $nodeLists
     * @param array<string, mixed>        $rest What holds no nodes, and so gains nothing from being split
     */
    public static function write(string $file, array $nodeLists, array $rest): void
    {
        $entryCount = 0;

        foreach ($nodeLists as $nodeList) {
            $entryCount = max($entryCount, count($nodeList));
        }

        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        $stream = fopen($file, 'wb');
        // phpcs:enable

        if ($stream === false) {
            return;
        }

        // As many chunks as entries in each: both grow with the project, neither gets out of hand.
        $chunkSize = max(1, (int) sqrt($entryCount));
        $offset    = 0;

        do {
            $chunk = [];

            foreach ($nodeLists as $key => $nodeList) {
                $chunk[$key] = array_slice($nodeList, $offset, $chunkSize);
            }

            $offset += $chunkSize;

            if ($offset >= $entryCount) {
                $chunk += $rest;
            }

            $data = serialize($chunk);

            fwrite($stream, strlen($data) . "\n");
            fwrite($stream, $data);
        } while ($offset < $entryCount);

        fclose($stream);
    }

    /**
     * Yields null for a chunk that is cut short, and nothing for the empty file
     * of a worker that died before writing its result.
     *
     * @return Generator<int, mixed>
     */
    public static function read(string $file): Generator
    {
        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        $stream = fopen($file, 'rb');
        // phpcs:enable

        if ($stream === false) {
            return;
        }

        try {
            while (($line = fgets($stream)) !== false) {
                $length = (int) $line;
                $data   = (string) stream_get_contents($stream, $length);

                if ($length === 0 || strlen($data) !== $length) {
                    yield null;

                    return;
                }

                yield unserialize($data);
            }
        } finally {
            fclose($stream);
        }
    }
}
