<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Parallel;

use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\Parallel\WorkerResultFile;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_intersect_key;
use function array_map;
use function array_merge;
use function count;
use function file_get_contents;
use function file_put_contents;
use function iterator_to_array;
use function range;
use function substr;

#[CoversClass(WorkerResultFile::class)]
final class WorkerResultFileTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testListsComeBackInOrderAcrossChunks(): void
    {
        $file   = $this->makeTemporaryFile('structarmed-worker-output');
        $nodes  = array_map(
            static fn (int $line): MethodNode
                => new MethodNode("run\n" . $line, 'public', true, false, 0, 1, 3, true, $line, false, ['id']),
            range(1, 9)
        );
        $byFile = [];

        foreach (range(1, 4) as $index) {
            $byFile['/src/' . $index . '.php'] = $index;
        }

        $rest = ['references' => ['App\Service' => true], 'error' => null];

        WorkerResultFile::write($file, ['nodes' => $nodes, 'fileAnalyses' => $byFile, 'functionNodes' => []], $rest);

        /** @var list<array<string, array<mixed>>> $chunks */
        $chunks = iterator_to_array(WorkerResultFile::read($file));

        // The longest list has 9 entries: 3 chunks of 3.
        $this->assertSame([3, 3, 3], array_map(count(...), array_column($chunks, 'nodes')));
        $this->assertEquals($nodes, array_merge(...array_column($chunks, 'nodes')));
        $this->assertSame($byFile, array_merge(...array_column($chunks, 'fileAnalyses')));
        $this->assertSame([[], [], []], array_column($chunks, 'functionNodes'));

        // Only the last chunk carries the rest, which tells that the result is complete.
        $this->assertSame([[], [], $rest], array_map(
            static fn (array $chunk): array => array_intersect_key($chunk, $rest),
            $chunks
        ));
    }

    public function testResultWithoutEntriesIsOneChunkWithItsError(): void
    {
        $file = $this->makeTemporaryFile('structarmed-worker-output');

        WorkerResultFile::write($file, ['nodes' => []], ['error' => 'failed']);

        $this->assertSame([['nodes' => [], 'error' => 'failed']], iterator_to_array(WorkerResultFile::read($file)));
    }

    public function testChunkCutShortIsNull(): void
    {
        $file = $this->makeTemporaryFile('structarmed-worker-output');

        WorkerResultFile::write($file, ['nodes' => range(1, 4)], ['error' => null]);
        file_put_contents($file, substr((string) file_get_contents($file), 0, -1));

        $chunks = iterator_to_array(WorkerResultFile::read($file));

        $this->assertSame(['nodes' => [1, 2]], $chunks[0]);
        $this->assertNull($chunks[1]);
    }

    public function testEmptyFileHasNoChunk(): void
    {
        $file = $this->makeTemporaryFile('structarmed-worker-output');

        $this->assertSame([], iterator_to_array(WorkerResultFile::read($file)));
    }

    public function testFileThatCannotBeOpenedIsLeftUnwrittenAndHasNoChunk(): void
    {
        $file = $this->makeTemporaryFile('structarmed-worker-output');

        $GLOBALS['mock_fopen'] = true;

        try {
            WorkerResultFile::write($file, ['nodes' => range(1, 4)], ['error' => null]);

            $chunks = iterator_to_array(WorkerResultFile::read($file));
        } finally {
            $GLOBALS['mock_fopen'] = false;
        }

        $this->assertSame('', file_get_contents($file));
        $this->assertSame([], $chunks);
    }
}
