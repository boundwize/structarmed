<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cache;

use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fseek;
use function ftruncate;
use function fwrite;
use function hash_file;
use function proc_close;
use function proc_open;
use function stream_get_contents;

use const PHP_BINARY;

#[CoversClass(FileHashProvider::class)]
final class FileHashProviderTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testReturnsXxh128ContentHash(): void
    {
        $file = $this->makeTemporaryFile('structarmed-file-hash');
        file_put_contents($file, '<?php echo "original";');

        $this->assertSame(hash_file('xxh128', $file), (new FileHashProvider())->hash($file));
    }

    public function testHashesEmptyFile(): void
    {
        $file = $this->makeTemporaryFile('structarmed-file-hash');

        $this->assertSame(hash_file('xxh128', $file), (new FileHashProvider())->hash($file));
    }

    public function testRejectsDirectory(): void
    {
        $directory = $this->makeTemporaryDirectory('structarmed-file-hash');

        $this->assertSame('', (new FileHashProvider())->hash($directory));
    }

    public function testHashesContentsBeyondReadBuffer(): void
    {
        $file   = $this->makeTemporaryFile('structarmed-file-hash');
        $offset = 65_536;
        $stream = fopen($file, 'w+b');
        $this->assertIsResource($stream);

        // A sparse file exceeds the read buffer without allocating its contents.
        fseek($stream, $offset);
        fwrite($stream, 'first');
        fclose($stream);

        $provider     = new FileHashProvider();
        $originalHash = $provider->hash($file);
        $this->assertSame(hash_file('xxh128', $file), $originalHash);

        $stream = fopen($file, 'r+b');
        $this->assertIsResource($stream);
        fseek($stream, $offset);
        fwrite($stream, 'other');
        fclose($stream);
        $provider->clear();

        $this->assertSame(hash_file('xxh128', $file), $provider->hash($file));
        $this->assertNotSame($originalHash, $provider->hash($file));
    }

    /** @param positive-int $size */
    #[DataProvider('largeFileSizes')]
    public function testHashesWithFragmentedHeap(int $size): void
    {
        $file   = $this->makeTemporaryFile('structarmed-fragmented-hash');
        $stream = fopen($file, 'wb');
        $this->assertIsResource($stream);
        $this->assertTrue(ftruncate($stream, $size));
        fclose($stream);

        $errorFile = $this->makeTemporaryFile('structarmed-fragmented-error');
        $process   = proc_open([
            PHP_BINARY,
            '-d',
            'memory_limit=128M',
            __DIR__ . '/../Fixtures/cache/hash_fragmented_heap.php',
            __DIR__ . '/../../src/Cache/FileHashProvider.php',
            $file,
        ], [1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']], $pipes);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame(0, proc_close($process), $output . file_get_contents($errorFile));
        $this->assertSame(hash_file('xxh128', $file), $output);
    }

    /** @return iterable<string, array{positive-int}> */
    public static function largeFileSizes(): iterable
    {
        yield '4 MiB' => [4 * 1024 * 1024];
        yield '64 MiB' => [64 * 1024 * 1024];
    }

    public function testMemoisesHashUntilCleared(): void
    {
        $file = $this->makeTemporaryFile('structarmed-file-hash');
        file_put_contents($file, '<?php echo "original";');

        $fileHashProvider = new FileHashProvider();
        $originalHash     = $fileHashProvider->hash($file);

        file_put_contents($file, '<?php echo "changed";');

        $this->assertSame($originalHash, $fileHashProvider->hash($file));

        $fileHashProvider->clear();

        $this->assertSame(hash_file('xxh128', $file), $fileHashProvider->hash($file));
        $this->assertNotSame($originalHash, $fileHashProvider->hash($file));
    }

    public function testDoesNotMemoiseFailedHash(): void
    {
        $directory        = $this->makeTemporaryDirectory('structarmed-file-hash');
        $file             = $directory . '/created-later.php';
        $fileHashProvider = new FileHashProvider();

        $this->assertSame('', $fileHashProvider->hash($file));

        file_put_contents($file, '<?php echo "created later";');

        $this->assertSame(hash_file('xxh128', $file), $fileHashProvider->hash($file));
    }

    public function testForFilesCopiesOnlyRequestedMemoisedHashes(): void
    {
        $retainedFile  = $this->makeTemporaryFile('structarmed-file-hash');
        $unrelatedFile = $this->makeTemporaryFile('structarmed-file-hash');
        $missingFile   = $this->makeTemporaryFile('structarmed-file-hash');

        file_put_contents($retainedFile, '<?php echo "retained original";');
        file_put_contents($unrelatedFile, '<?php echo "unrelated original";');
        file_put_contents($missingFile, '<?php echo "missing original";');

        $fileHashProvider = new FileHashProvider();
        $retainedHash     = $fileHashProvider->hash($retainedFile);
        $fileHashProvider->hash($unrelatedFile);

        $providerForFiles = $fileHashProvider->forFiles([$retainedFile, $missingFile]);

        file_put_contents($retainedFile, '<?php echo "retained changed";');
        file_put_contents($unrelatedFile, '<?php echo "unrelated changed";');
        file_put_contents($missingFile, '<?php echo "missing changed";');

        $this->assertSame($retainedHash, $providerForFiles->hash($retainedFile));
        $this->assertSame(hash_file('xxh128', $unrelatedFile), $providerForFiles->hash($unrelatedFile));
        $this->assertSame(hash_file('xxh128', $missingFile), $providerForFiles->hash($missingFile));
    }
}
