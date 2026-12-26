<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Parallel;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;
use Boundwize\StructArmed\Analyser\Parallel\ParallelAnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\Parallel\WorkerResultFile;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function bin2hex;
use function count;
use function end;
use function file_put_contents;
use function getmypid;
use function glob;
use function is_dir;
use function pcntl_waitpid;
use function random_bytes;
use function rmdir;
use function sort;
use function sprintf;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

use const PCNTL_ECHILD;
use const PCNTL_EINTR;
use const PHP_BINARY;
use const SIGKILL;
use const WNOHANG;

#[CoversClass(ParallelAnalysisNodeExtractor::class)]
final class ParallelAnalysisNodeExtractorTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testExtractWithEmptyFilesReturnsEmpty(): void
    {
        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: '/tmp',
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: [],
            workerCount: 4,
        );

        $extractionResult = $parallelAnalysisNodeExtractor->extract([]);

        $this->assertSame([], $extractionResult->classNodes);
        $this->assertSame([], $extractionResult->fileAnalyses);
    }

    public function testExtractWithWorkerCountOneUsesSequentialPath(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class Foo
{
}
PHP);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: [],
            workerCount: 1,
        );

        $extractionResult = $parallelAnalysisNodeExtractor->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertInstanceOf(ClassNode::class, $extractionResult->classNodes[0]);
        $this->assertSame('App\\Domain\\Foo', $extractionResult->classNodes[0]->className);
    }

    public function testExtractWithMultipleFilesUsesParallelPath(): void
    {
        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file1 = $dir . '/Foo.php';
        $file2 = $dir . '/Bar.php';

        file_put_contents($file1, <<<'PHP'
<?php

namespace App\Domain;

final class Foo
{
}
PHP);

        file_put_contents($file2, <<<'PHP'
<?php

namespace App\Domain;

final class Bar
{
}
PHP);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: [],
            workerCount: 2,
        );

        $extractionResult = $parallelAnalysisNodeExtractor->extract([$file1, $file2]);

        $this->assertCount(2, $extractionResult->classNodes);
        $classNames = [$extractionResult->classNodes[0]->className, $extractionResult->classNodes[1]->className];
        $this->assertContains('App\\Domain\\Foo', $classNames);
        $this->assertContains('App\\Domain\\Bar', $classNames);
    }

    public function testExtractReturnsWorkerFacts(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, '<?php final class Foo {} echo "side effect";');

        $extractionResult = (new ParallelAnalysisNodeExtractor($dir, ['Source' => ''], [], 2))
            ->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertArrayHasKey($file, $extractionResult->fileAnalyses);
        $this->assertTrue($extractionResult->fileAnalyses[$file]->declaresSymbols);
        $this->assertTrue($extractionResult->fileAnalyses[$file]->hasSideEffects);
    }

    public function testExtractWithCacheDirectoryCreatesWorkerTempFilesInIt(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-parallel-cache');
        $file     = $dir . '/Baz.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class Baz
{
}
PHP);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: [],
            workerCount: 2,
            cacheDirectory: $cacheDir,
        );

        $extractionResult = $parallelAnalysisNodeExtractor->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertSame('App\\Domain\\Baz', $extractionResult->classNodes[0]->className);
    }

    public function testWorkersStoreValidAnalysisNodeCacheEntriesWithScopedFileHashes(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-parallel-cache');
        $fooFile  = $dir . '/Foo.php';
        $barFile  = $dir . '/Bar.php';

        file_put_contents($fooFile, '<?php namespace App; final class Foo {}');
        file_put_contents($barFile, '<?php namespace App; final class Bar {}');

        $fileHashProvider = new FileHashProvider();
        $fileHashProvider->hash($fooFile);
        $fileHashProvider->hash($barFile);

        $analysisResultCache = new AnalysisResultCache($dir, $fileHashProvider, $cacheDir);

        (new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: [],
            layerPatterns: [],
            workerCount: 2,
            cacheDirectory: $cacheDir,
            analysisResultCache: $analysisResultCache,
            analysisNodeCacheNamespace: 'config',
        ))->extract([$fooFile, $barFile]);

        $freshCache = new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir);

        $this->assertIsArray($freshCache->loadAnalysisNodes($fooFile, 'config'));
        $this->assertIsArray($freshCache->loadAnalysisNodes($barFile, 'config'));

        file_put_contents($fooFile, '<?php namespace App; final class Foo { public function changed(): void {} }');

        $changedFileCache = new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir);

        $this->assertNull($changedFileCache->loadAnalysisNodes($fooFile, 'config'));
        $this->assertIsArray($changedFileCache->loadAnalysisNodes($barFile, 'config'));
    }

    public function testWorkersHydrateCachedFilesAndReportOnlyParsedFilesAsProgress(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-parallel-cache');
        $fooFile  = $dir . '/Foo.php';
        $barFile  = $dir . '/Bar.php';

        file_put_contents($fooFile, '<?php namespace App; final class Foo {}');
        file_put_contents($barFile, '<?php namespace App; final class Bar {}');

        $extractor = static fn (): ParallelAnalysisNodeExtractor => new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: [],
            layerPatterns: [],
            workerCount: 2,
            cacheDirectory: $cacheDir,
            analysisResultCache: new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            analysisNodeCacheNamespace: 'config',
        );

        $extractor()->extract([$fooFile, $barFile]);

        file_put_contents($fooFile, '<?php namespace App; final class Foo { public function changed(): void {} }');

        $progress = new class implements ProgressHandlerInterface {
            public int $total = -1;

            /** @var list<string> */
            public array $files = [];

            public function start(int $total): void
            {
                $this->total = $total;
            }

            public function advance(string $file): void
            {
                $this->files[] = $file;
            }

            public function finish(): void
            {
            }
        };

        $extractionResult = $extractor()->extract([$fooFile, $barFile], $progress);
        $classNames       = array_map(
            static fn (ClassNode $classNode): string => $classNode->className,
            $extractionResult->classNodes
        );
        sort($classNames);

        $this->assertCount(2, $classNames);
        $this->assertStringEndsWith('\\Bar', $classNames[0]);
        $this->assertStringEndsWith('\\Foo', $classNames[1]);
        $this->assertSame(1, $progress->total);
        $this->assertSame([$fooFile], $progress->files);

        $progress->total = -1;
        $progress->files = [];

        $extractor()->extract([$fooFile, $barFile], $progress);

        $this->assertSame(0, $progress->total);
        $this->assertSame([], $progress->files);
    }

    public function testConcatenationFileReferencesMatchAcrossSequentialParallelAndCachedRuns(): void
    {
        $dir           = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $cacheDir      = $this->makeTemporaryDirectory('structarmed-parallel-cache');
        $functionsFile = $dir . '/functions.php';
        $callablesFile = $dir . '/callables.php';

        file_put_contents($functionsFile, <<<'PHP'
<?php

namespace App;

if (! function_exists(__NAMESPACE__ . '\helper' . '')) {
    function helper(): void
    {
    }
}

$service = '\\' . 'App\\' . 'Service';
PHP);

        file_put_contents($callablesFile, <<<'PHP'
<?php

namespace App;

$handler = __NAMESPACE__ . '\\' . 'Handler::run';
$dynamic = $prefix . 'Fragment';
PHP);

        // Sequential, then parallel on a cold cache, then hydrated from it.
        // The probed name is no reference, a concatenation is the name its
        // complete value spells, and only an unresolved one keeps its fragment.
        foreach ([[1, null], [2, $cacheDir], [2, $cacheDir]] as [$workerCount, $cacheDirectory]) {
            $extractionResult = (new ParallelAnalysisNodeExtractor(
                basePath: $dir,
                layers: [],
                layerPatterns: [],
                workerCount: $workerCount,
                cacheDirectory: $cacheDirectory,
                analysisResultCache: $cacheDirectory === null
                    ? null
                    : new AnalysisResultCache($dir, new FileHashProvider(), $cacheDirectory),
                analysisNodeCacheNamespace: 'config',
            ))->extract([$functionsFile, $callablesFile]);

            // Workers finish in any order, so the names are compared as a set.
            $this->assertEqualsCanonicalizing(
                ['?App\function_exists', 'App\Service', '!App\Service', 'App\Handler', 'Fragment', '!Fragment'],
                array_keys($extractionResult->references)
            );
        }
    }

    public function testFileReferencesAndInstantiationsOfWorkersMatchSequentialExtraction(): void
    {
        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $files = [];

        foreach (['first', 'second', 'third'] as $name) {
            $files[] = $file = $dir . '/' . $name . '.php';

            file_put_contents($file, sprintf(<<<'PHP'
<?php

namespace App;

$%1$s = new %1$sService(new Shared());
$copy = new Shared();

%1$s_helper(Registry::class, Shared::class);

PHP, $name));
        }

        $sequential = (new AnalysisNodeExtractor())->extract($files);
        $parallel   = (new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: [],
            layerPatterns: [],
            workerCount: 3,
        ))->extract($files);

        // A name several files share is kept once. Workers finish in any order,
        // so the names are compared as a set.
        $this->assertEqualsCanonicalizing(
            ['App\firstService', 'App\secondService', 'App\thirdService', 'App\Shared'],
            array_keys($sequential->instantiations)
        );
        $this->assertArrayHasKey('App\Registry', $sequential->references);
        $this->assertEqualsCanonicalizing(
            array_keys($sequential->references),
            array_keys($parallel->references)
        );
        $this->assertEqualsCanonicalizing(
            array_keys($sequential->instantiations),
            array_keys($parallel->instantiations)
        );
    }

    #[DataProvider('anonymousNodeWorkerModeProvider')]
    public function testExtractPassesAnonymousNodeFlagsToWorkers(bool $withProcOpenWorker): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App;

final class Foo
{
    public function make(): object
    {
        return new class {
        };
    }
}

function helper(): callable
{
    return static fn (): int => 1;
}

PHP);

        $GLOBALS['mock_missing_functions'] = $withProcOpenWorker ? ['pcntl_fork'] : [];
        $trackedFiles                      = count((array) $GLOBALS['mock_tracked_tempnam_files']);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        try {
            $default = $parallelAnalysisNodeExtractor->extract([$file]);

            if ($withProcOpenWorker) {
                // input, output and stderr files: only an exec'd worker needs all three
                $this->assertCount($trackedFiles + 3, (array) $GLOBALS['mock_tracked_tempnam_files']);
            }

            $withoutClasses   = $parallelAnalysisNodeExtractor->extract(
                [$file],
                anonymousNodeFlags: ParallelAnalysisNodeExtractor::WITH_ANONYMOUS_FUNCTIONS,
            );
            $withoutFunctions = $parallelAnalysisNodeExtractor->extract(
                [$file],
                anonymousNodeFlags: ParallelAnalysisNodeExtractor::WITH_ANONYMOUS_CLASSES,
            );
            $withoutBoth      = $parallelAnalysisNodeExtractor->extract([$file], anonymousNodeFlags: 0);
        } finally {
            $GLOBALS['mock_missing_functions']     = [];
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }

        $this->assertCount(1, $default->anonymousClassNodes);
        $this->assertCount(1, $default->anonymousFunctionNodes);

        $this->assertSame([], $withoutClasses->anonymousClassNodes);
        $this->assertCount(1, $withoutClasses->anonymousFunctionNodes);

        $this->assertCount(1, $withoutFunctions->anonymousClassNodes);
        $this->assertSame([], $withoutFunctions->anonymousFunctionNodes);

        $this->assertSame([], $withoutBoth->anonymousClassNodes);
        $this->assertSame([], $withoutBoth->anonymousFunctionNodes);

        // Named classes and functions are returned whatever the flags say.
        foreach ([$withoutClasses, $withoutFunctions, $withoutBoth] as $extractionResult) {
            $this->assertEquals($default->classNodes, $extractionResult->classNodes);
            $this->assertEquals($default->functionNodes, $extractionResult->functionNodes);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function anonymousNodeWorkerModeProvider(): iterable
    {
        yield 'forked worker, where available' => [false];
        yield 'proc_open() worker' => [true];
    }

    public function testExtractAcrossWorkersWithAndWithoutProgress(): void
    {
        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $files = [];

        for ($index = 0; $index < 6; ++$index) {
            $file = sprintf('%s/Foo%d.php', $dir, $index);
            file_put_contents($file, sprintf('<?php namespace App; final class Foo%d {}', $index));

            $files[] = $file;
        }

        $progress = new class implements ProgressHandlerInterface {
            public int $total = -1;

            /** @var list<string> */
            public array $files = [];

            public function start(int $total): void
            {
                $this->total = $total;
            }

            public function advance(string $file): void
            {
                $this->files[] = $file;
            }

            public function finish(): void
            {
            }
        };

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 3);

        $this->assertCount(6, $parallelAnalysisNodeExtractor->extract($files)->classNodes);
        $this->assertCount(6, $parallelAnalysisNodeExtractor->extract($files, $progress)->classNodes);

        sort($progress->files);

        $this->assertSame(6, $progress->total);
        $this->assertSame($files, $progress->files);
    }

    #[RequiresFunction('pcntl_waitpid')]
    public function testSharedStringsAreReleasedWhenProgressHandlerThrows(): void
    {
        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-shared-strings');
        $files = [];

        for ($index = 0; $index < 6; ++$index) {
            $file = sprintf('%s/Foo%d.php', $dir, $index);
            file_put_contents($file, sprintf('<?php namespace App; final class Foo%d {}', $index));

            $files[] = $file;
        }

        $progress = new class implements ProgressHandlerInterface {
            public function start(int $total): void
            {
            }

            public function advance(string $file): void
            {
                throw new RuntimeException('progress failed');
            }

            public function finish(): void
            {
            }
        };

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 3);

        try {
            $parallelAnalysisNodeExtractor->extract($files, $progress);
            $this->fail('Expected the progress handler exception.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('progress failed', $runtimeException->getMessage());
        } finally {
            // the workers are abandoned with the loop: reap them here, so
            // that no later test finds a child of this one
            do {
                $pid = pcntl_waitpid(-1, $status);
            } while ($pid > 0);
        }

        $this->assertNull(SharedStrings::$strings);
    }

    public function testBucketsSpreadZeroByteFilesEvenlyAcrossWorkers(): void
    {
        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-buckets');
        $files = [];

        for ($index = 0; $index < 1000; ++$index) {
            $files[] = $this->createFileOfSize(sprintf('%s/Empty%04d.php', $dir, $index), 0);
        }

        $buckets = $this->buildWorkerBuckets($files, 4);

        $this->assertSame([250, 250, 250, 250], array_map(count(...), $buckets));
        $this->assertAssignedExactlyOnce($files, $buckets);
    }

    public function testBucketsBalanceZeroByteFilesByWeightAmongNonEmptyFiles(): void
    {
        $dir     = $this->makeTemporaryDirectory('structarmed-parallel-buckets');
        $empties = [];

        for ($index = 1; $index <= 6; ++$index) {
            $empties[$index] = $this->createFileOfSize(sprintf('%s/Empty%d.php', $dir, $index), 0);
        }

        $small = $this->createFileOfSize($dir . '/Small.php', 2);
        $large = $this->createFileOfSize($dir . '/Large.php', 4);
        $files = [$empties[1], $small, $empties[2], $empties[3], $large, $empties[4], $empties[5], $empties[6]];

        $buckets = $this->buildWorkerBuckets($files, 3);

        // each bucket weighs 4: the zero-byte files count 1 each, where a weight of 0 would
        // leave all six of them in the last bucket
        $this->assertSame(
            [
                [$large],
                [$small, $empties[3], $empties[5]],
                [$empties[1], $empties[2], $empties[4], $empties[6]],
            ],
            $buckets
        );
        $this->assertAssignedExactlyOnce($files, $buckets);
    }

    public function testBucketsKeepLargestFilesInFirstWorkerForNonEmptyFiles(): void
    {
        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-buckets');
        $files = [];

        foreach ([3, 9, 2, 5, 7, 4] as $size) {
            $files[$size] = $this->createFileOfSize(sprintf('%s/Size%d.php', $dir, $size), $size);
        }

        $buckets = $this->buildWorkerBuckets(array_values($files), 3);

        // an even share is 10 bytes: the first worker takes 9 and 7 before LPT balances the rest
        $this->assertSame(
            [
                [$files[9], $files[7]],
                [$files[5], $files[2]],
                [$files[4], $files[3]],
            ],
            $buckets
        );
    }

    public function testBucketsWeighFileOfUnknownSizeAsOne(): void
    {
        $dir     = $this->makeTemporaryDirectory('structarmed-parallel-buckets');
        $first   = $this->createFileOfSize($dir . '/First.php', 1);
        $missing = $dir . '/Missing.php';
        $second  = $this->createFileOfSize($dir . '/Second.php', 1);
        $third   = $this->createFileOfSize($dir . '/Third.php', 1);

        // a weight of 0 sorts the missing file last, [[first, second], [third, missing]],
        // and a weight above 1 sorts it first, [[missing, first], [second, third]]
        $this->assertSame(
            [[$first, $missing], [$second, $third]],
            $this->buildWorkerBuckets([$first, $missing, $second, $third], 2)
        );
    }

    public function testExtractZeroByteFilesAcrossWorkersWithProgressAndCache(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-parallel-cache');
        $files    = [];

        for ($index = 0; $index < 6; ++$index) {
            $files[] = $this->createFileOfSize(sprintf('%s/Empty%d.php', $dir, $index), 0);
        }

        $files[] = $fooFile = $dir . '/Foo.php';
        file_put_contents($fooFile, '<?php namespace App; final class Foo {}');

        $progress = new class implements ProgressHandlerInterface {
            public int $total = -1;

            /** @var list<string> */
            public array $files = [];

            public function start(int $total): void
            {
                $this->total = $total;
            }

            public function advance(string $file): void
            {
                $this->files[] = $file;
            }

            public function finish(): void
            {
            }
        };

        $extractor = static fn (): ParallelAnalysisNodeExtractor => new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: [],
            layerPatterns: [],
            workerCount: 3,
            cacheDirectory: $cacheDir,
            analysisResultCache: new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            analysisNodeCacheNamespace: 'config',
        );

        $extractionResult = $extractor()->extract($files, $progress);

        sort($progress->files);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertSame(7, $progress->total);
        $this->assertSame($files, $progress->files);

        $progress->total = -1;
        $progress->files = [];

        $cachedExtractionResult = $extractor()->extract($files, $progress);

        $this->assertCount(1, $cachedExtractionResult->classNodes);
        $this->assertSame(0, $progress->total);
        $this->assertSame([], $progress->files);
    }

    public function testExtractBuffersProgressLineSplitAcrossReads(): void
    {
        // Simulates a worker whose progress lines reach the coordinator in pieces: index 10 arrives as "1" then
        // "0\n", index 3 as "3" then "\n".
        $GLOBALS['mock_proc_open_command'] = [
            PHP_BINARY,
            '-n',
            '-r',
            'fwrite(STDOUT, "2\n1"); usleep(50000); fwrite(STDOUT, "0\n3"); usleep(50000); fwrite(STDOUT, "\n");',
        ];
        $GLOBALS['mock_worker_result']     = ['nodes' => [], 'error' => null];

        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $files = [];

        // same size files keep their order in the single worker's chunk
        for ($index = 0; $index < 11; ++$index) {
            $file = sprintf('%s/Foo%02d.php', $dir, $index);
            file_put_contents($file, '<?php');

            $files[] = $file;
        }

        $progress = new class implements ProgressHandlerInterface {
            public int $total = -1;

            /** @var list<string> */
            public array $files = [];

            public function start(int $total): void
            {
                $this->total = $total;
            }

            public function advance(string $file): void
            {
                $this->files[] = $file;
            }

            public function finish(): void
            {
            }
        };

        try {
            (new ParallelAnalysisNodeExtractor($dir, [], [], 1))->extract($files, $progress);
        } finally {
            $GLOBALS['mock_proc_open_command']     = null;
            $GLOBALS['mock_worker_result']         = null;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }

        $this->assertSame(2, $progress->total);
        $this->assertSame([$files[10], $files[3]], $progress->files);
    }

    public function testExtractWithLayerPatternsUsesChainResolver(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Service.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class FooService
{
}
PHP);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: ['Domain' => ['pattern' => '/Service$/', 'excludePattern' => null]],
            workerCount: 2,
        );

        $extractionResult = $parallelAnalysisNodeExtractor->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
    }

    public function testExtractSequentialPathWithLayerPatterns(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/FooService.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class FooService
{
}
PHP);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: ['Domain' => ['pattern' => '/Service$/', 'excludePattern' => null]],
            workerCount: 1,
        );

        $extractionResult = $parallelAnalysisNodeExtractor->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertSame('App\\Domain\\FooService', $extractionResult->classNodes[0]->className);
    }

    public function testExtractThrowsWhenWorkerFailsDueToInvalidLayerPath(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class Foo
{
}
PHP);

        // A non-string layer path makes the worker throw TypeError while it builds the
        // layer resolver, which is caught by AnalysisNodeWorker's catch(Throwable)
        // → worker exits with code 1
        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            // @phpstan-ignore argument.type
            layers: ['Domain' => 123],
            layerPatterns: [],
            workerCount: 2,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TypeError');
        $parallelAnalysisNodeExtractor->extract([$file]);
    }

    public function testExtractWithNonExistentCacheDirectoryCreatesIt(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $cacheDir = sys_get_temp_dir() . '/structarmed-cache-mkdir-' . bin2hex(random_bytes(6));
        $file     = $dir . '/Qux.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class Qux
{
}
PHP);

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor(
            basePath: $dir,
            layers: ['Domain' => 'App\\Domain'],
            layerPatterns: [],
            workerCount: 2,
            cacheDirectory: $cacheDir,
        );

        try {
            $result = $parallelAnalysisNodeExtractor->extract([$file]);
            $this->assertCount(1, $result->classNodes);
        } finally {
            if (is_dir($cacheDir)) {
                foreach (glob($cacheDir . '/*') ?: [] as $tmpFile) {
                    @unlink($tmpFile);
                }

                rmdir($cacheDir);
            }
        }
    }

    public function testExtractThrowsWhenProcOpenFails(): void
    {
        $GLOBALS['mock_proc_open'] = true;

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to start parallel analysis worker.');

        try {
            $parallelAnalysisNodeExtractor->extract([$file]);
        } finally {
            $GLOBALS['mock_proc_open'] = false;
        }
    }

    public function testExtractFallsBackToPollingWhenStreamSelectFails(): void
    {
        $GLOBALS['mock_stream_select'] = true;

        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file1 = $dir . '/Foo.php';
        $file2 = $dir . '/Bar.php';
        file_put_contents($file1, '<?php class Foo {}');
        file_put_contents($file2, '<?php class Bar {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        try {
            $this->assertCount(2, $parallelAnalysisNodeExtractor->extract([$file1, $file2])->classNodes);
        } finally {
            $GLOBALS['mock_stream_select'] = false;
        }
    }

    public function testExtractReportsStderrWhenWorkerDiesBeforeWritingPayload(): void
    {
        // Simulates a worker killed by OOM / fatal error before AnalysisNodeWorker can serialize a result:
        // non-zero exit code, empty output file, diagnostic on stderr. Both workers die; each failure is reported.
        $GLOBALS['mock_proc_open_command'] = [
            PHP_BINARY,
            '-n',
            '-r',
            'fwrite(STDERR, "simulated worker fatal"); exit(255);',
        ];

        $dir   = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file1 = $dir . '/Foo.php';
        $file2 = $dir . '/Bar.php';
        file_put_contents($file1, '<?php class Foo {}');
        file_put_contents($file2, '<?php class Bar {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        try {
            $parallelAnalysisNodeExtractor->extract([$file1, $file2]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString(
                '[worker #1] Parallel analysis worker failed:',
                $runtimeException->getMessage()
            );
            $this->assertStringContainsString(
                '[worker #2] Parallel analysis worker failed:',
                $runtimeException->getMessage()
            );
            $this->assertStringContainsString('worker exited with code 255', $runtimeException->getMessage());
            $this->assertStringContainsString('simulated worker fatal', $runtimeException->getMessage());
            $this->assertStringNotContainsString('invalid payload', $runtimeException->getMessage());
        } finally {
            $GLOBALS['mock_proc_open_command'] = null;
        }
    }

    public function testExtractThrowsWhenTempnamFails(): void
    {
        $GLOBALS['mock_tempnam'] = true;

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to create temporary file for parallel analysis.');

        try {
            $parallelAnalysisNodeExtractor->extract([$file]);
        } finally {
            $GLOBALS['mock_tempnam'] = false;
        }
    }

    public function testExtractRemovesCreatedWorkerFilesWhenLaterTempnamFails(): void
    {
        $GLOBALS['mock_missing_functions']     = ['pcntl_fork'];
        $GLOBALS['mock_tempnam']               = 1;
        $GLOBALS['mock_tracked_tempnam_files'] = [];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        try {
            $parallelAnalysisNodeExtractor->extract([$file]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame(
                'Unable to create temporary file for parallel analysis.',
                $runtimeException->getMessage()
            );

            /** @var list<string> $created */
            $created = $GLOBALS['mock_tracked_tempnam_files'];
            $this->assertCount(1, $created);
            $this->assertFileDoesNotExist($created[0]);
        } finally {
            $GLOBALS['mock_missing_functions']     = [];
            $GLOBALS['mock_tempnam']               = false;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    public function testExtractThrowsWhenPayloadIsInvalid(): void
    {
        $GLOBALS['mock_worker_result'] = ['invalid' => 'payload'];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Parallel analysis worker returned an invalid payload.');

        try {
            $parallelAnalysisNodeExtractor->extract([$file]);
        } finally {
            $GLOBALS['mock_worker_result']         = null;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    public function testExtractThrowsWhenResultIsCutShortAfterACompleteChunk(): void
    {
        // Only the last chunk carries the error key: a worker killed between two chunks
        // must not pass for one that found fewer nodes.
        $GLOBALS['mock_worker_result'] = ['nodes' => []];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Parallel analysis worker returned an invalid payload.');

        try {
            (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file]);
        } finally {
            $GLOBALS['mock_worker_result']         = null;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    public function testExtractThrowsWhenExitZeroWorkerReportsErrorInPayload(): void
    {
        // Worker exits 0 (real worker run) but the payload carries an error string; the error must be reported
        // even without a non-zero exit code.
        $GLOBALS['mock_worker_result'] = ['nodes' => [], 'error' => 'simulated payload error'];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Parallel analysis worker failed: simulated payload error');

        try {
            $parallelAnalysisNodeExtractor->extract([$file]);
        } finally {
            $GLOBALS['mock_worker_result']         = null;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    public function testExtractThrowsWhenErrorPayloadIsInvalid(): void
    {
        $GLOBALS['mock_worker_result'] = ['nodes' => [], 'error' => ['not_a_string']];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $parallelAnalysisNodeExtractor = new ParallelAnalysisNodeExtractor($dir, [], [], 2);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Parallel analysis worker returned an invalid error payload.');

        try {
            $parallelAnalysisNodeExtractor->extract([$file]);
        } finally {
            $GLOBALS['mock_worker_result']         = null;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testExtractThrowsWhenForkedWorkerCannotStart(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        foreach (['mock_stream_socket_pair' => true, 'mock_pcntl_fork' => -1] as $mock => $value) {
            $GLOBALS[$mock] = $value;

            try {
                (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file]);
                $this->fail('Expected RuntimeException was not thrown.');
            } catch (RuntimeException $runtimeException) {
                $this->assertSame('Unable to start parallel analysis worker.', $runtimeException->getMessage());
            } finally {
                $GLOBALS['mock_stream_socket_pair'] = false;
                $GLOBALS['mock_pcntl_fork']         = null;
            }
        }
    }

    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testForkedWorkerWritesPayloadThenKillsItself(): void
    {
        // pcntl_fork() returning 0 runs the child branch in this process; the mocked
        // posix_kill() throws instead of killing the test runner.
        $GLOBALS['mock_pcntl_fork'] = 0;
        $GLOBALS['mock_posix_kill'] = true;

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php final class ForkedWorkerFixture {}');

        try {
            (new ParallelAnalysisNodeExtractor($dir, [], [], 1))->extract([$file]);
            $this->fail('Expected the forked worker to kill itself.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame(sprintf('posix_kill(%d, %d)', getmypid(), SIGKILL), $runtimeException->getMessage());

            /** @var list<string> $outputFiles */
            $outputFiles = $GLOBALS['mock_tracked_tempnam_files'];
            $outputFile  = (string) end($outputFiles);
            $result      = WorkerResultFile::read($outputFile)->current();

            unlink($outputFile);

            $this->assertIsArray($result);
            $this->assertNull($result['error']);
            $this->assertIsArray($result['nodes']);
            $this->assertInstanceOf(ClassNode::class, $result['nodes'][0]);
            $this->assertSame('ForkedWorkerFixture', $result['nodes'][0]->className);
        } finally {
            $GLOBALS['mock_pcntl_fork']            = null;
            $GLOBALS['mock_posix_kill']            = false;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testExtractReportsForkedWorkerThatDidNotKillItself(): void
    {
        // The forked child is replaced by a process that exits or is signalled without writing a payload.
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        foreach (['exit(3);' => 3, 'posix_kill(getmypid(), SIGTERM);' => 143] as $code => $exitCode) {
            $GLOBALS['mock_pcntl_fork'] = [PHP_BINARY, '-r', $code];

            try {
                (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file]);
                $this->fail('Expected RuntimeException was not thrown.');
            } catch (RuntimeException $runtimeException) {
                $this->assertSame(
                    sprintf('[worker #1] Parallel analysis worker failed: worker exited with code %d', $exitCode),
                    $runtimeException->getMessage(),
                );
            } finally {
                $GLOBALS['mock_pcntl_fork'] = null;
            }
        }
    }

    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testExtractReportsErrorPayloadOfForkedWorkerExitingNonZero(): void
    {
        $GLOBALS['mock_pcntl_fork']    = [PHP_BINARY, '-n', '-r', 'exit(1);'];
        $GLOBALS['mock_worker_result'] = ['nodes' => [], 'error' => 'simulated payload error'];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[worker #1] Parallel analysis worker failed: simulated payload error');

        try {
            (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file]);
        } finally {
            $GLOBALS['mock_pcntl_fork']            = null;
            $GLOBALS['mock_worker_result']         = null;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    public function testExtractUsesProcOpenWorkerWhenAnyForkFunctionIsDisabled(): void
    {
        $GLOBALS['mock_missing_functions'] = ['pcntl_waitpid'];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $trackedFiles = count((array) $GLOBALS['mock_tracked_tempnam_files']);

        try {
            $this->assertCount(1, (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file])->classNodes);

            // input, output and stderr files: only an exec'd worker needs all three
            $this->assertCount($trackedFiles + 3, (array) $GLOBALS['mock_tracked_tempnam_files']);
        } finally {
            $GLOBALS['mock_missing_functions']     = [];
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    public function testExtractUsesProcOpenWorkerWhenJitIsEnabled(): void
    {
        $GLOBALS['mock_opcache_status'] = ['jit' => ['enabled' => true]];

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $trackedFiles = count((array) $GLOBALS['mock_tracked_tempnam_files']);

        try {
            $this->assertCount(1, (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file])->classNodes);

            // input, output and stderr files: only an exec'd worker needs all three
            $this->assertCount($trackedFiles + 3, (array) $GLOBALS['mock_tracked_tempnam_files']);
        } finally {
            $GLOBALS['mock_opcache_status']        = false;
            $GLOBALS['mock_tracked_tempnam_files'] = [];
        }
    }

    /**
     * @param array<string, mixed>|false $status
     * @param list<string> $missingFunctions
     */
    #[DataProvider('opcacheStatusWithoutJitProvider')]
    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testExtractForksWorkerWhenJitIsNotEnabled(
        array|false $status,
        array $missingFunctions,
        bool $apiRestricted,
    ): void {
        $GLOBALS['mock_opcache_status']         = $status;
        $GLOBALS['mock_missing_functions']      = $missingFunctions;
        $GLOBALS['mock_opcache_api_restricted'] = $apiRestricted;

        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        $trackedFiles = count((array) $GLOBALS['mock_tracked_tempnam_files']);

        try {
            $this->assertCount(1, (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file])->classNodes);

            // only the output file: a forked worker inherits its payload
            $this->assertCount($trackedFiles + 1, (array) $GLOBALS['mock_tracked_tempnam_files']);
        } finally {
            $GLOBALS['mock_opcache_status']         = false;
            $GLOBALS['mock_missing_functions']      = [];
            $GLOBALS['mock_opcache_api_restricted'] = false;
            $GLOBALS['mock_tracked_tempnam_files']  = [];
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>|false, list<string>, bool}>
     */
    public static function opcacheStatusWithoutJitProvider(): iterable
    {
        yield 'opcache not loaded' => [false, ['opcache_get_status'], false];
        yield 'opcache off' => [false, [], false];
        yield 'opcache API restricted' => [false, [], true];
        yield 'opcache on, JIT off' => [['opcache_enabled' => true, 'jit' => ['enabled' => false]], [], false];
    }

    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testForkedWorkerIsReapedAcrossWaitFailures(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-parallel-test');
        $file = $dir . '/Foo.php';
        file_put_contents($file, '<?php class Foo {}');

        // ECHILD: the status was collected elsewhere, the payload decides;
        // EINTR: the wait is retried until the child is reaped.
        foreach ([[PCNTL_ECHILD], [PCNTL_EINTR, PCNTL_EINTR]] as $errors) {
            $GLOBALS['mock_pcntl_waitpid_errors'] = $errors;

            try {
                $extractionResult = (new ParallelAnalysisNodeExtractor($dir, [], [], 2))->extract([$file]);
            } finally {
                $GLOBALS['mock_pcntl_waitpid_errors'] = [];
                $GLOBALS['mock_pcntl_last_error']     = null;
            }

            $this->assertCount(1, $extractionResult->classNodes);
            $this->assertSame(-1, pcntl_waitpid(-1, $status, WNOHANG), 'no child is left unreaped');
        }
    }

    /**
     * @param list<string> $files
     * @param positive-int $workerCount
     * @return list<list<string>>
     */
    private function buildWorkerBuckets(array $files, int $workerCount): array
    {
        $reflectionMethod = new ReflectionMethod(ParallelAnalysisNodeExtractor::class, 'buildWorkerBuckets');

        /** @var list<list<string>> $buckets */
        $buckets = $reflectionMethod->invoke(
            new ParallelAnalysisNodeExtractor('/tmp', [], [], $workerCount),
            $files,
            $workerCount
        );

        return $buckets;
    }

    /**
     * @param list<string> $files
     * @param list<list<string>> $buckets
     */
    private function assertAssignedExactlyOnce(array $files, array $buckets): void
    {
        $assigned = array_merge(...$buckets);

        sort($files);
        sort($assigned);

        $this->assertSame($files, $assigned);
    }

    private function createFileOfSize(string $file, int $size): string
    {
        file_put_contents($file, str_repeat(' ', $size));

        return $file;
    }
}
