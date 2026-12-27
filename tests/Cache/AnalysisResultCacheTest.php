<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cache;

use App\Foo;
use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ClassSignature;
use Boundwize\StructArmed\Analyser\ConstantNode;
use Boundwize\StructArmed\Analyser\EnumCaseNode;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\PropertyNode;
use Boundwize\StructArmed\Cache\AnalysisCacheMetadataFactory;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Composer\InstalledVersions;
use Iterator;
use JsonSerializable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use UnexpectedValueException;

use function array_column;
use function array_filter;
use function array_unique;
use function array_values;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function glob;
use function hash;
use function hash_file;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_dir;
use function is_readable;
use function json_decode;
use function json_encode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function substr;
use function sys_get_temp_dir;
use function touch;
use function unlink;

use const JSON_THROW_ON_ERROR;

#[CoversClass(AnalysisCacheMetadataFactory::class)]
#[CoversClass(AnalysisResultCache::class)]
final class AnalysisResultCacheTest extends TestCase
{
    public function testGetCacheDirectoryReturnsConfiguredDirectory(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        try {
            $this->assertSame($cacheDirectory, $analysisResultCache->getCacheDirectory());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testForFilesUsesOnlyRequestedMemoisedHashes(): void
    {
        $directory     = $this->createTempDirectory();
        $cacheDir      = $this->createTempDirectory();
        $retainedFile  = $directory . '/Retained.php';
        $unrelatedFile = $directory . '/Unrelated.php';

        file_put_contents($retainedFile, '<?php class Retained {}');
        file_put_contents($unrelatedFile, '<?php class Unrelated {}');

        $fileHashProvider = new FileHashProvider();
        $fileHashProvider->hash($retainedFile);
        $fileHashProvider->hash($unrelatedFile);

        $cacheForFile = (new AnalysisResultCache($directory, $fileHashProvider, $cacheDir))
            ->forFiles([$retainedFile]);

        file_put_contents($retainedFile, '<?php final class Retained {}');
        file_put_contents($unrelatedFile, '<?php final class Unrelated {}');

        try {
            $cacheForFile->storeAnalysisNodes($retainedFile, 'config', []);
            $cacheForFile->storeAnalysisNodes($unrelatedFile, 'config', []);

            $analysisResultCache = new AnalysisResultCache($directory, new FileHashProvider(), $cacheDir);

            $this->assertNull($analysisResultCache->loadAnalysisNodes($retainedFile, 'config'));
            $this->assertIsArray($analysisResultCache->loadAnalysisNodes($unrelatedFile, 'config'));
        } finally {
            unlink($retainedFile);
            unlink($unrelatedFile);
            $this->removeTempDirectory($directory);
            $this->removeTempDirectory($cacheDir);
        }
    }

    public function testStoresAndLoadsViolationCollection(): void
    {
        $cacheDirectory          = $this->createTempDirectory();
        $analysisResultCache     = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $metadata                = ['configHash' => 'same', 'filesHash' => 'same'];
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add(new RuleViolation(
            message:   'Nope',
            file:      __FILE__,
            line:      10,
            className: self::class,
            layer:     'Domain',
            ruleKey:   'rule',
            fixable:   true,
            methodName: 'save',
            constantName: 'VERSION',
            propertyName: 'status',
            largeNumericLiteral: '10000',
        ));

        // the composer.json memo is shared by the whole process
        (new ComposerJsonProvider())->clear();

        try {
            $analysisResultCache->store('key', $metadata, $ruleViolationCollection);
            $loaded = $analysisResultCache->load('key', $metadata);

            $this->assertSame(
                [
                    'metadata'             => $metadata,
                    'composerFiles'        => [],
                    'missingComposerFiles' => [],
                    'violationCount'       => 1,
                    'violations'           => $ruleViolationCollection->toArray(),
                ],
                json_decode((string) file_get_contents($cacheDirectory . '/key.json'), true, flags: JSON_THROW_ON_ERROR)
            );
            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $this->assertSame($ruleViolationCollection->toArray(), $loaded->toArray());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresViolationCollectionWithInvalidUtf8Text(): void
    {
        $cacheDirectory          = $this->createTempDirectory();
        $analysisResultCache     = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $metadata                = ['configHash' => 'same', 'filesHash' => 'same'];
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add(new RuleViolation(
            message:   "Invalid byte \xB1",
            file:      __FILE__,
            line:      10,
            className: self::class,
            layer:     'Domain',
            ruleKey:   'rule',
        ));

        try {
            $analysisResultCache->store('key', $metadata, $ruleViolationCollection);
            $loaded = $analysisResultCache->load('key', $metadata);

            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $loadedViolations = $loaded->toArray();

            $this->assertIsString($loadedViolations[0]['message']);
            $this->assertStringContainsString("\xEF\xBF\xBD", $loadedViolations[0]['message']);
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenMetadataChanges(): void
    {
        $cacheDirectory          = $this->createTempDirectory();
        $analysisResultCache     = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $ruleViolationCollection = new RuleViolationCollection();

        try {
            $analysisResultCache->store('key', ['configHash' => 'old'], $ruleViolationCollection);

            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                $analysisResultCache->load('key', ['configHash' => 'new'])
            );
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenCacheFileDoesNotExist(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        try {
            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                $analysisResultCache->load('missing', [])
            );
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenCachePayloadIsNotObject(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($cacheDirectory . '/key.json', '["bad"]');

        try {
            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                $analysisResultCache->load('key', [])
            );
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenConsultedComposerJsonChangesOrIsNotRecorded(): void
    {
        $metadata             = ['configHash' => 'same'];
        $cacheDirectory       = $this->createTempDirectory();
        $packageDirectory     = $this->createTempDirectory();
        $composerFile         = $packageDirectory . '/composer.json';
        $composerJsonProvider = new ComposerJsonProvider();

        file_put_contents($composerFile, '{"name": "app/first"}');

        $composerJsonProvider->clear();
        $composerJsonProvider->config($packageDirectory);

        try {
            (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))
                ->store('key', $metadata, new RuleViolationCollection());

            $this->assertInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );

            file_put_contents($composerFile, '{"name": "app/other"}');

            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );

            // a payload stored before consulted composer.json files were recorded
            $this->writeCachePayload($cacheDirectory, [
                'metadata'       => $metadata,
                'violationCount' => 0,
            ]);

            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );
        } finally {
            $composerJsonProvider->clear();
            unlink($composerFile);
            $this->removeTempDirectory($packageDirectory);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenMissingComposerJsonCandidateIsCreatedOrIsNotRecorded(): void
    {
        $metadata             = ['configHash' => 'same'];
        $cacheDirectory       = $this->createTempDirectory();
        $packageDirectory     = $this->createTempDirectory();
        $composerFile         = $packageDirectory . '/composer.json';
        $composerJsonProvider = new ComposerJsonProvider();

        $composerJsonProvider->clear();
        $composerJsonProvider->nearestBasePath($packageDirectory);

        try {
            (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))
                ->store('key', $metadata, new RuleViolationCollection());

            $payload = json_decode((string) file_get_contents($cacheDirectory . '/key.json'), true);

            $this->assertIsArray($payload);
            $this->assertSame([], $payload['composerFiles']);
            $this->assertIsArray($payload['missingComposerFiles']);
            $this->assertContains($composerFile, $payload['missingComposerFiles']);
            $this->assertInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );

            file_put_contents($composerFile, '{"name": "app/first"}');

            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );

            // a malformed candidate is rejected instead of trusted
            $this->writeCachePayload($cacheDirectory, [
                'metadata'             => $metadata,
                'composerFiles'        => [],
                'missingComposerFiles' => [123],
                'violationCount'       => 0,
            ]);

            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );

            // a payload stored before missing composer.json candidates were recorded
            $this->writeCachePayload($cacheDirectory, [
                'metadata'       => $metadata,
                'composerFiles'  => [],
                'violationCount' => 0,
            ]);

            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                (new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory))->load('key', $metadata)
            );
        } finally {
            $composerJsonProvider->clear();
            unlink($composerFile);
            $this->removeTempDirectory($packageDirectory);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenViolationRecordsAreMalformed(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        try {
            foreach (self::malformedViolationRecords() as $case => [$violationCount, $records]) {
                $header = [
                    'metadata'             => [],
                    'composerFiles'        => [],
                    'missingComposerFiles' => [],
                    'violationCount'       => $violationCount,
                ];

                file_put_contents(
                    $cacheDirectory . '/key.json',
                    substr(json_encode($header, JSON_THROW_ON_ERROR), 0, -1) . ',"violations":[' . "\n" . $records
                );

                $this->assertNull($analysisResultCache->load('key', []), $case);
            }
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /**
     * @return Iterator<string, array{mixed, string}>
     */
    private static function malformedViolationRecords(): Iterator
    {
        $validRecord = json_encode([
            'rule'    => 'rule',
            'message' => 'Nope',
            'file'    => __FILE__,
            'line'    => 10,
            'class'   => self::class,
            'layer'   => 'Domain',
        ], JSON_THROW_ON_ERROR) . "\n";

        yield 'missing count' => [null, "]}\n"];
        yield 'string count' => ['1', $validRecord . "]}\n"];
        yield 'negative count' => [-1, "]}\n"];
        yield 'missing record' => [1, "]}\n"];
        yield 'truncated after valid record' => [2, str_replace("\n", ",\n", $validRecord)];
        yield 'invalid JSON after valid record' => [2, str_replace("\n", ",\n", $validRecord) . '{'];
        yield 'extra record' => [0, $validRecord . "]}\n"];
        yield 'extra invalid data' => [1, $validRecord . "]}\n{"];
        yield 'missing closing delimiter' => [1, $validRecord];
        yield 'blank record' => [1, "\n]}\n"];
        yield 'scalar record' => [1, "\"bad\"\n]}\n"];
        yield 'numeric keys' => [1, "[\"bad\"]\n]}\n"];
        yield 'invalid line type' => [1, str_replace('"line":10', '"line":"10"', $validRecord) . "]}\n"];
        yield 'missing comma' => [2, $validRecord . $validRecord . "]}\n"];
        yield 'trailing comma' => [1, str_replace("\n", ",\n", $validRecord) . "]}\n"];
    }

    public function testStoresMultipleViolationRecordsWithPortableLineEndings(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $violations          = new RuleViolationCollection();
        $violations->add(new RuleViolation("First line\nSecond line", __FILE__, 1, self::class));
        $violations->add(new RuleViolation('Another violation', __FILE__, 2, '', functionName: 'run'));

        try {
            $analysisResultCache->store('key', [], $violations);
            $payload = (string) file_get_contents($cacheDirectory . '/key.json');

            $this->assertStringNotContainsString("\r", $payload);
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertSame($violations->toArray(), $decoded['violations']);

            foreach (["\n", "\r\n"] as $lineEnding) {
                file_put_contents($cacheDirectory . '/key.json', str_replace("\n", $lineEnding, $payload));
                $loaded = $analysisResultCache->load('key', []);

                $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
                $this->assertSame($violations->toArray(), $loaded->toArray());
            }
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresAndLoadsEmptyViolationCollection(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        try {
            $analysisResultCache->store('key', [], new RuleViolationCollection());

            $decoded = json_decode(
                (string) file_get_contents($cacheDirectory . '/key.json'),
                true,
                flags: JSON_THROW_ON_ERROR
            );
            $loaded  = $analysisResultCache->load('key', []);

            $this->assertIsArray($decoded);
            $this->assertSame(0, $decoded['violationCount']);
            $this->assertSame([], $decoded['violations']);
            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $this->assertCount(0, $loaded);
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresAndLoadsViolationsLargerThanTheWriteBuffer(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $violations          = new RuleViolationCollection();

        for ($line = 1; $line <= 2000; ++$line) {
            $violations->add(new RuleViolation('Forbidden dependency', __FILE__, $line, self::class));
        }

        try {
            $analysisResultCache->store('key', [], $violations);

            // several buffers were written, not one
            $this->assertGreaterThan(3 * 65536, filesize($cacheDirectory . '/key.json'));

            $loaded = $analysisResultCache->load('key', []);

            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $this->assertSame($violations->toArray(), $loaded->toArray());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMissesWhenCacheFileIsEmptyOrHasNoViolationCount(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        try {
            file_put_contents($cacheDirectory . '/key.json', '');

            $this->assertNull($analysisResultCache->load('key', []));

            $this->writeCachePayload($cacheDirectory, [
                'metadata'             => [],
                'composerFiles'        => [],
                'missingComposerFiles' => [],
            ]);

            $this->assertNull($analysisResultCache->load('key', []));
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testConcurrentStoresNeverMixPayloads(): void
    {
        $cacheDirectory = $this->createTempDirectory();
        $slowCache      = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $otherCache     = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        $slowViolations = new RuleViolationCollection();
        $slowViolations->add(new RuleViolation('Slow', __FILE__, 1, self::class));

        $otherViolations = new RuleViolationCollection();
        $otherViolations->add(new RuleViolation('Other first', __FILE__, 2, self::class));
        $otherViolations->add(new RuleViolation('Other second', __FILE__, 3, self::class));

        // Encoding the slow run's header happens after it opened its file:
        // the other run stores a longer payload under the same key right then.
        $interleave = new class ($otherCache, $otherViolations, $cacheDirectory) implements JsonSerializable {
            public ?string $payloadSeenWhileWriting = null;

            public function __construct(
                private readonly AnalysisResultCache $analysisResultCache,
                private readonly RuleViolationCollection $ruleViolationCollection,
                private readonly string $cacheDirectory,
            ) {
            }

            public function jsonSerialize(): string
            {
                $this->analysisResultCache->store('key', ['run' => 'other'], $this->ruleViolationCollection);
                $this->payloadSeenWhileWriting = (string) file_get_contents($this->cacheDirectory . '/key.json');

                return 'slow';
            }
        };

        try {
            $slowCache->store('key', ['run' => $interleave], $slowViolations);

            // while the slow run was still writing, readers saw the other run's complete payload
            $this->assertIsString($interleave->payloadSeenWhileWriting);
            $seen = json_decode($interleave->payloadSeenWhileWriting, true, flags: JSON_THROW_ON_ERROR);

            $this->assertIsArray($seen);
            $this->assertSame(['run' => 'other'], $seen['metadata']);
            $this->assertSame($otherViolations->toArray(), $seen['violations']);

            // the slow run finished last, so its complete payload replaced the other one
            $loaded = $slowCache->load('key', ['run' => 'slow']);

            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $this->assertSame($slowViolations->toArray(), $loaded->toArray());
            $this->assertNull($slowCache->load('key', ['run' => 'other']));
            $this->assertSame([], glob($cacheDirectory . '/*.tmp'));
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testFailedStoreKeepsPreviousPayloadAndLeavesNoTemporaryFile(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $violations          = new RuleViolationCollection();
        $violations->add(new RuleViolation('Kept', __FILE__, 1, self::class));

        try {
            $analysisResultCache->store('key', [], $violations);
            $payload = (string) file_get_contents($cacheDirectory . '/key.json');

            // the temporary file cannot be created below a missing directory
            $analysisResultCache->store('missing/key', [], new RuleViolationCollection());

            $this->assertDirectoryDoesNotExist($cacheDirectory . '/missing');

            // the temporary file cannot replace a directory
            mkdir($cacheDirectory . '/nested.json');
            $analysisResultCache->store('nested', [], new RuleViolationCollection());

            $this->assertDirectoryExists($cacheDirectory . '/nested.json');
            $this->assertSame([], glob($cacheDirectory . '/*.tmp'));
            $this->assertSame($payload, (string) file_get_contents($cacheDirectory . '/key.json'));

            $loaded = $analysisResultCache->load('key', []);

            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $this->assertSame($violations->toArray(), $loaded->toArray());
        } finally {
            @rmdir($cacheDirectory . '/nested.json');
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    #[RunInSeparateProcess]
    public function testLoadingManyViolationsKeepsTemporaryMemoryBounded(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $violations          = new RuleViolationCollection();

        for ($line = 1; $line <= 20000; ++$line) {
            $violations->add(new RuleViolation('Forbidden dependency', __FILE__, $line, self::class));
        }

        try {
            $analysisResultCache->store('key', [], $violations);
            unset($violations);

            memory_reset_peak_usage();
            $loaded          = $analysisResultCache->load('key', []);
            $temporaryMemory = memory_get_peak_usage() - memory_get_usage();

            $this->assertInstanceOf(RuleViolationCollection::class, $loaded);
            $this->assertCount(20000, $loaded);
            // Allow allocator overhead, but not a second full decoded result.
            $this->assertLessThan(2 * 1024 * 1024, $temporaryMemory);
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testDetectsDifferentConfigHashAndClearsCache(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $staleCache          = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'old',
            'composer-hash',
        );
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'new',
            'composer-hash',
        );

        try {
            $staleCache->store(hash('xxh128', 'key'), ['configHash' => 'old'], new RuleViolationCollection());

            $this->assertTrue($analysisResultCache->shouldInvalidate());

            $analysisResultCache->clear();

            $this->assertDirectoryDoesNotExist($cacheDirectory);

            $analysisResultCache->store('key', ['configHash' => 'new'], new RuleViolationCollection());

            $this->assertDirectoryExists($cacheDirectory);
            $this->assertFalse($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClearThrowsWhenCacheDirectoryCannotBeRead(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        try {
            chmod($cacheDirectory, 0000);
            clearstatcache();
            if (is_readable($cacheDirectory)) {
                $this->markTestSkipped('Directory permissions do not prevent reading in this environment.');
            }

            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('Failed to read directory [' . $cacheDirectory . '].');

            $analysisResultCache->clear();
        } finally {
            chmod($cacheDirectory, 0700);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClearRemovesOnlyCacheFilesAndKeepsDirectoryWithOtherEntries(): void
    {
        // square brackets are glob metacharacters: "cache[1]" as a pattern
        // matches the neighbouring "cache1", which must stay untouched
        $baseDirectory       = $this->createTempDirectory();
        $cacheDirectory      = $baseDirectory . '/cache[1]';
        $neighbourDirectory  = $baseDirectory . '/cache1';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $hash                = hash('xxh128', 'key');
        $cacheFiles          = [
            '_metadata.json',
            $hash . '.json',
            'analysis-nodes-' . $hash . '.json',
            'class-nodes-' . $hash . '.json',
            $hash . '.json.0123456789abcdef.tmp',
            'structarmed-worker-abc123',
        ];

        mkdir($cacheDirectory);
        mkdir($neighbourDirectory);

        foreach ($cacheFiles as $cacheFile) {
            file_put_contents($cacheDirectory . '/' . $cacheFile, '{}');
            file_put_contents($neighbourDirectory . '/' . $cacheFile, '{}');
        }

        file_put_contents($cacheDirectory . '/keep.json', '{}');
        mkdir($cacheDirectory . '/nested');

        try {
            $analysisResultCache->clear();

            foreach ($cacheFiles as $cacheFile) {
                $this->assertFileDoesNotExist($cacheDirectory . '/' . $cacheFile);
                $this->assertFileExists($neighbourDirectory . '/' . $cacheFile);
            }

            $this->assertFileExists($cacheDirectory . '/keep.json');
            $this->assertDirectoryExists($cacheDirectory . '/nested');
        } finally {
            foreach ($cacheFiles as $cacheFile) {
                @unlink($cacheDirectory . '/' . $cacheFile);
                @unlink($neighbourDirectory . '/' . $cacheFile);
            }

            unlink($cacheDirectory . '/keep.json');
            rmdir($cacheDirectory . '/nested');
            rmdir($cacheDirectory);
            rmdir($neighbourDirectory);
            rmdir($baseDirectory);
        }
    }

    public function testCacheMetadataIsNotDifferentWhenCacheDirectoryIsMissing(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        $this->removeTempDirectory($cacheDirectory);

        $this->assertFalse($analysisResultCache->shouldInvalidate());
    }

    public function testConfigHashIsNotDifferentWhenStoredHashMatches(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'same',
            'composer-hash',
        );

        try {
            $analysisResultCache->store('key', ['configHash' => 'same'], new RuleViolationCollection());

            $this->assertFalse($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testInvalidationIgnoresUnreadableCachePayloadsAndDirectories(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'same',
            'composer-hash',
        );

        mkdir($cacheDirectory . '/nested');
        file_put_contents($cacheDirectory . '/key.json', '["bad"]');
        $this->writeCachePayload($cacheDirectory, [
            'metadata'       => 'bad',
            'violationCount' => 0,
        ], 'other.json');

        try {
            $analysisResultCache->store('valid', ['configHash' => 'same'], new RuleViolationCollection());

            $this->assertFalse($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testInvalidationIgnoresStoredPayloadMetadata(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'same',
            'composer-hash',
        );

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);
            $analysisResultCache->store('key', ['configHash' => 'other'], new RuleViolationCollection());

            $this->assertFalse($analysisResultCache->shouldInvalidate());
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testCacheFromOlderFormatVersionIsInvalidated(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'same',
            'composer-hash',
        );

        try {
            // A marker written by a release before the format version was
            // recorded, or by an older format version, with otherwise
            // matching hashes.
            file_put_contents($cacheDirectory . '/_metadata.json', json_encode([
                'configHash'                   => 'same',
                'composerGeneratedVersionHash' => 'composer-hash',
            ], JSON_THROW_ON_ERROR));

            $this->assertTrue($analysisResultCache->shouldInvalidate());

            file_put_contents($cacheDirectory . '/_metadata.json', json_encode([
                'version'                      => AnalysisResultCache::FORMAT_VERSION - 1,
                'configHash'                   => 'same',
                'composerGeneratedVersionHash' => 'composer-hash',
            ], JSON_THROW_ON_ERROR));

            $this->assertTrue($analysisResultCache->shouldInvalidate());

            $analysisResultCache->clear();
            $analysisResultCache->store('key', [], new RuleViolationCollection());

            $this->assertFalse($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testCacheIsInvalidatedWhenComposerJsonChanges(): void
    {
        $basePath       = $this->createTempDirectory();
        $cacheDirectory = $this->createTempDirectory();
        file_put_contents($basePath . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');

        try {
            $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), $cacheDirectory);
            $analysisResultCache->store('key', [], new RuleViolationCollection());

            $this->assertFalse($analysisResultCache->shouldInvalidate());

            file_put_contents($basePath . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "lib/"}}}');

            $this->assertTrue(
                (new AnalysisResultCache($basePath, new FileHashProvider(), $cacheDirectory))->shouldInvalidate()
            );
        } finally {
            $this->removeTempDirectory($basePath);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testPopulatedCacheWithoutMetadataMarkerIsInvalidated(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'same',
            'composer-hash',
        );

        try {
            $this->writeCachePayload($cacheDirectory, [
                'metadata'       => ['configHash' => 'same'],
                'violationCount' => 0,
            ]);

            $this->assertTrue($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testComposerGeneratedVersionHashIsNotDifferentWhenStoredHashMatches(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'config-hash',
            'same',
        );

        try {
            $analysisResultCache->store('key', [], new RuleViolationCollection());

            $this->assertFalse($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testComposerGeneratedVersionHashIsDifferentWhenStoredHashDiffers(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $staleCache          = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'config-hash',
            'old',
        );
        $analysisResultCache = new AnalysisResultCache(
            __DIR__,
            new FileHashProvider(),
            $cacheDirectory,
            'config-hash',
            'new',
        );

        try {
            $staleCache->store('key', [], new RuleViolationCollection());

            $this->assertTrue($analysisResultCache->shouldInvalidate());
        } finally {
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodeCacheNamespaceDependsOnConfigAndComposerJson(): void
    {
        $basePath                     = $this->createTempDirectory();
        $analysisCacheMetadataFactory = new AnalysisCacheMetadataFactory(new FileHashProvider());

        try {
            $withoutComposer = $analysisCacheMetadataFactory->analysisNodeCacheNamespace($basePath, 'config-hash');

            $this->assertSame(
                $withoutComposer,
                $analysisCacheMetadataFactory->analysisNodeCacheNamespace($basePath, 'config-hash')
            );
            $this->assertNotSame(
                $withoutComposer,
                $analysisCacheMetadataFactory->analysisNodeCacheNamespace($basePath, 'other-config-hash')
            );

            file_put_contents($basePath . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"lib/"}}}');
            $withComposer = $analysisCacheMetadataFactory->analysisNodeCacheNamespace($basePath, 'config-hash');

            $this->assertNotSame($withoutComposer, $withComposer);

            file_put_contents($basePath . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');

            $nextRunMetadataFactory = new AnalysisCacheMetadataFactory(new FileHashProvider());

            $this->assertNotSame(
                $withComposer,
                $nextRunMetadataFactory->analysisNodeCacheNamespace($basePath, 'config-hash')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testStoreCreatesMissingCacheDirectory(): void
    {
        $basePath                = $this->createTempDirectory();
        $analysisResultCache     = new AnalysisResultCache($basePath, new FileHashProvider());
        $ruleViolationCollection = new RuleViolationCollection();

        try {
            $analysisResultCache->clear();
            $analysisResultCache->store('key', ['configHash' => 'same'], $ruleViolationCollection);

            $this->assertInstanceOf(
                RuleViolationCollection::class,
                $analysisResultCache->load('key', ['configHash' => 'same'])
            );
        } finally {
            $analysisResultCache->clear();
            $this->removeTempDirectory($basePath);
        }
    }

    public function testConfiguredRelativeCacheDirectoryIsResolvedFromBasePath(): void
    {
        $basePath            = $this->createTempDirectory();
        $cacheDirectory      = $basePath . '/var/cache/structarmed';
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'var/cache/structarmed');

        try {
            mkdir($basePath . '/var');
            mkdir($basePath . '/var/cache');

            $analysisResultCache->store('key', ['configHash' => 'same'], new RuleViolationCollection());

            $this->assertFileExists($cacheDirectory . '/key.json');
        } finally {
            $this->removeTempDirectory($cacheDirectory);

            if (is_dir($basePath . '/var/cache')) {
                rmdir($basePath . '/var/cache');
            }

            if (is_dir($basePath . '/var')) {
                rmdir($basePath . '/var');
            }

            $this->removeTempDirectory($basePath);
        }
    }

    public function testConfiguredWindowsAbsoluteCacheDirectoryIsUsedAsIs(): void
    {
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), 'C:/structarmed/cache');

        $this->assertFalse($analysisResultCache->shouldInvalidate());
    }

    public function testStoresAndLoadsClassNodes(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $classNodes          = [$this->makeClassNode($sourceFile)];

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertStringNotContainsString(
                "\n",
                (string) file_get_contents($this->firstJsonFile($cacheDirectory))
            );
            $this->assertEquals($classNodes, $loaded);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresAndLoadsAnonymousClassNodes(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $classNodes          = [$this->makeClassNode($sourceFile)];
        $anonymousClassNodes = [
            new AnonymousClassNode(
                file:                  $sourceFile,
                line:                  7,
                extends:               'App\BaseHandler',
                implements:            ['App\Contract'],
                traits:                ['App\Helper'],
                layer:                 'Source',
                enclosingClassName:    'App\HandlerFactory',
                hasEmptyParentheses:   true,
                layers:                ['Source', 'Shared'],
                isReadonly:            true,
                dependencies:          ['App\BaseHandler', 'App\Contract'],
                methods:               [
                    new MethodNode('__construct', 'public', false, false, 1, 1, 3, true, 8, true),
                    new MethodNode('handle', 'public', true, false, 2, 1, 3, true, 12, false, ['event', 'at']),
                ],
                constants:             [new ConstantNode('LIMIT', 'public', true, 9)],
                properties:            [new PropertyNode('clock', 'private', true, 8)],
                functionCalls:         ['strtoupper'],
                superglobals:          ['$_GET'],
                languageConstructs:    ['exit'],
            ),
            new AnonymousClassNode(
                file:                  $sourceFile,
                line:                  12,
                extends:               null,
                enclosingFunctionName: 'App\make',
            ),
        ];

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes(
                $sourceFile,
                'config',
                $classNodes,
                null,
                $anonymousClassNodes,
                ['App\ReferencedInFunction'],
                ['App\InstantiatedInFunction'],
            );

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config');

            $this->assertIsArray($loaded);
            $this->assertEquals($classNodes, $loaded['classNodes']);
            $this->assertEquals($anonymousClassNodes, $loaded['anonymousClassNodes']);
            $this->assertSame(['App\ReferencedInFunction'], $loaded['fileReferences']);
            $this->assertSame(['App\InstantiatedInFunction'], $loaded['fileInstantiations']);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresAndLoadsFunctionLikeNodes(): void
    {
        $cacheDirectory         = $this->createTempDirectory();
        $sourceFile             = $cacheDirectory . '/helpers.php';
        $analysisResultCache    = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $functionNodes          = [
            new FunctionNode(
                functionName:         'App\\format',
                file:                 $sourceFile,
                line:                 3,
                layer:                'Source',
                hasReturnType:        true,
                paramCount:           2,
                cyclomaticComplexity: 4,
                lineCount:            9,
                dependencies:         ['App\\Money', 'App\\LIMIT'],
                functionCalls:        ['sprintf'],
                superglobals:         ['$_GET'],
                languageConstructs:   ['echo'],
                layers:               ['Source', 'Support'],
                isConditional:        true,
                nestingDepth:         3,
                classDependencies:    ['App\\Money'],
            ),
        ];
        $anonymousFunctionNodes = [
            new AnonymousFunctionNode(
                file:                  $sourceFile,
                line:                  5,
                layer:                 null,
                isArrowFunction:       true,
                isStatic:              true,
                enclosingClassName:    'App\\Handler',
                enclosingFunctionName: 'App\\format',
                usesThis:              true,
                hasReturnType:         false,
                paramCount:            1,
                cyclomaticComplexity:  2,
                lineCount:             1,
                dependencies:          ['App\\Money'],
                functionCalls:         ['App\\helper'],
                superglobals:          [],
                languageConstructs:    ['exit'],
                requiresObjectBinding: true,
            ),
            new AnonymousFunctionNode(
                file:         $sourceFile,
                line:         7,
                layer:        'Source',
                nestingDepth: 2,
            ),
        ];

        file_put_contents($sourceFile, '<?php function format() {}');

        try {
            $analysisResultCache->storeAnalysisNodes(
                $sourceFile,
                'config',
                [],
                null,
                [],
                [],
                [],
                $functionNodes,
                $anonymousFunctionNodes,
            );

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config');

            $this->assertIsArray($loaded);
            $this->assertEquals($functionNodes, $loaded['functionNodes']);
            $this->assertEquals($anonymousFunctionNodes, $loaded['anonymousFunctionNodes']);

            // Compact payload: no per-node file; empty lists and a nesting depth of 0 are omitted.
            $payload = json_decode((string) file_get_contents($this->firstJsonFile($cacheDirectory)), true);

            $this->assertIsArray($payload);
            $this->assertIsArray($payload['functionNodes']);
            $this->assertIsArray($payload['anonymousFunctionNodes']);

            $storedFunction = $payload['functionNodes'][0];
            $storedClosure  = $payload['anonymousFunctionNodes'][0];

            $this->assertIsArray($storedFunction);
            $this->assertIsArray($storedClosure);
            $this->assertArrayNotHasKey('file', $storedFunction);
            $this->assertArrayNotHasKey('file', $storedClosure);
            $this->assertArrayNotHasKey('superglobals', $storedClosure);
            $this->assertArrayNotHasKey('layers', $storedClosure);
            $this->assertSame(['App\\helper'], $storedClosure['functionCalls']);
            $this->assertSame(3, $storedFunction['nestingDepth']);
            $this->assertSame(['App\\Money'], $storedFunction['classDependencies']);
            $this->assertSame(['App\\Money'], $loaded['functionNodes'][0]->classDependencies);
            $this->assertArrayNotHasKey('nestingDepth', $storedClosure);
            $this->assertSame(0, $loaded['anonymousFunctionNodes'][0]->nestingDepth);
            $this->assertSame(2, $loaded['anonymousFunctionNodes'][1]->nestingDepth);

            // Function-likes also survive the file-analysis load path.
            $analysisResultCache->storeAnalysisNodes(
                $sourceFile,
                'config',
                [],
                new FileAnalysis($sourceFile, false, true, null, true, true, false, 0),
                [],
                [],
                [],
                $functionNodes,
                $anonymousFunctionNodes,
            );

            $loadedWithFileAnalysis = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config', true);

            $this->assertIsArray($loadedWithFileAnalysis);
            $this->assertEquals($functionNodes, $loadedWithFileAnalysis['functionNodes']);
            $this->assertEquals($anonymousFunctionNodes, $loadedWithFileAnalysis['anonymousFunctionNodes']);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testFilesWithoutFunctionLikesOmitTheirKeysAndLoadAsEmpty(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $fileHashProvider    = new FileHashProvider();
        $analysisResultCache = new AnalysisResultCache(__DIR__, $fileHashProvider, $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', []);

            $payload = json_decode((string) file_get_contents($this->firstJsonFile($cacheDirectory)), true);

            $this->assertIsArray($payload);
            $this->assertArrayNotHasKey('functionNodes', $payload);
            $this->assertArrayNotHasKey('anonymousFunctionNodes', $payload);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config');

            $this->assertIsArray($loaded);
            $this->assertSame([], $loaded['functionNodes']);
            $this->assertSame([], $loaded['anonymousFunctionNodes']);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('corruptedFunctionLikePayloadProvider')]
    public function testLoadClassNodesRejectsCorruptedFunctionLikePayload(array $override): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', []);

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true);

            $this->assertIsArray($payload);
            file_put_contents($cacheFile, json_encode($override + $payload, JSON_THROW_ON_ERROR));

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /** @return Iterator<string, array{0: array<string, mixed>}> */
    public static function corruptedFunctionLikePayloadProvider(): Iterator
    {
        $validFunction = [
            'functionName'         => 'App\\format',
            'isConditional'        => false,
            'file'                 => '/src/helpers.php',
            'line'                 => 1,
            'layer'                => null,
            'hasReturnType'        => true,
            'paramCount'           => 0,
            'cyclomaticComplexity' => 1,
            'lineCount'            => 0,
            'dependencies'         => [],
            'functionCalls'        => [],
            'superglobals'         => [],
            'languageConstructs'   => [],
            'layers'               => [],
        ];
        $validClosure  = [
            'isArrowFunction'       => false,
            'isStatic'              => false,
            'enclosingClassName'    => null,
            'enclosingFunctionName' => null,
            'usesThis'              => false,
            'requiresObjectBinding' => false,
        ] + $validFunction;

        yield 'function nodes not an array' => [['functionNodes' => 'invalid']];
        yield 'function node entry not an array' => [['functionNodes' => ['invalid']]];
        yield 'function node without name' => [['functionNodes' => [['functionName' => 1] + $validFunction]]];
        yield 'function node with invalid conditional flag' => [
            ['functionNodes' => [['isConditional' => 1] + $validFunction]],
        ];
        yield 'function node with invalid line' => [['functionNodes' => [['line' => '1'] + $validFunction]]];
        yield 'function node with invalid layer' => [['functionNodes' => [['layer' => 1] + $validFunction]]];
        yield 'function node with invalid dependencies' => [
            ['functionNodes' => [['dependencies' => [1]] + $validFunction]],
        ];
        yield 'function node with invalid class dependencies' => [
            ['functionNodes' => [['classDependencies' => [1]] + $validFunction]],
        ];
        yield 'function node with invalid nesting depth' => [
            ['functionNodes' => [['nestingDepth' => '2'] + $validFunction]],
        ];
        yield 'function node with non-array attributes' => [
            ['functionNodes' => [['attributes' => 'App\\Exported'] + $validFunction]],
        ];
        yield 'function node with non-string attribute' => [
            ['functionNodes' => [['attributes' => ['App\\Exported', 1]] + $validFunction]],
        ];
        yield 'anonymous function nodes not an array' => [['anonymousFunctionNodes' => 'invalid']];
        yield 'anonymous function node entry not an array' => [['anonymousFunctionNodes' => ['invalid']]];
        yield 'anonymous function node with invalid arrow flag' => [
            ['anonymousFunctionNodes' => [['isArrowFunction' => 'yes'] + $validClosure]],
        ];
        yield 'anonymous function node with invalid enclosing class' => [
            ['anonymousFunctionNodes' => [['enclosingClassName' => 1] + $validClosure]],
        ];
        yield 'anonymous function node with invalid usesThis flag' => [
            ['anonymousFunctionNodes' => [['usesThis' => 'no'] + $validClosure]],
        ];
        yield 'anonymous function node with invalid object binding flag' => [
            ['anonymousFunctionNodes' => [['requiresObjectBinding' => 'no'] + $validClosure]],
        ];
        yield 'anonymous function node with invalid enclosing function' => [
            ['anonymousFunctionNodes' => [['enclosingFunctionName' => 1] + $validClosure]],
        ];
        yield 'anonymous function node with invalid body' => [
            ['anonymousFunctionNodes' => [['lineCount' => '0'] + $validClosure]],
        ];
        yield 'anonymous function node with non-array attributes' => [
            ['anonymousFunctionNodes' => [['attributes' => 'App\\Exported'] + $validClosure]],
        ];
        yield 'anonymous function node with non-string attribute' => [
            ['anonymousFunctionNodes' => [['attributes' => ['App\\Exported', 1]] + $validClosure]],
        ];
    }

    public function testClassNodesLoadOldCachePayloadWithoutAnonymousClassNodes(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $classNodes          = [$this->makeClassNode($sourceFile)];

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);

            // Simulate a payload written before anonymous class nodes existed.
            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true);
            $this->assertIsArray($payload);
            unset($payload['anonymousClassNodes']);
            file_put_contents($cacheFile, json_encode($payload, JSON_THROW_ON_ERROR));

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config');

            $this->assertIsArray($loaded);
            $this->assertEquals($classNodes, $loaded['classNodes']);
            $this->assertSame([], $loaded['anonymousClassNodes']);
            $this->assertSame([], $loaded['fileReferences']);
            $this->assertSame([], $loaded['fileInstantiations']);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /**
     * @return Iterator<string, array{mixed}>
     */
    public static function corruptedAnonymousClassNodesProvider(): Iterator
    {
        yield 'not an array' => ['invalid'];
        yield 'entry not an array' => [['invalid']];
        yield 'entry with invalid field types' => [[['file' => 1, 'line' => 'x', 'extends' => null]]];
        yield 'entry with invalid implements' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'implements' => ['App\Contract', 1]]],
        ];
        yield 'entry with invalid traits' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'traits' => 'invalid']],
        ];
        yield 'entry with invalid isReadonly' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'isReadonly' => 'yes']],
        ];
        yield 'entry with invalid dependencies' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'dependencies' => [1]]],
        ];
        yield 'entry with non-array attributes' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'attributes' => 'App\\Exported']],
        ];
        yield 'entry with non-string attribute' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'attributes' => ['App\\Exported', 1]]],
        ];
        yield 'entry with invalid methods' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'methods' => ['invalid']]],
        ];
        yield 'entry with invalid method tuple' => [
            [['file' => '/Foo.php', 'line' => 7, 'extends' => null, 'methods' => [['x']]]],
        ];
    }

    public function testLoadClassNodesRejectsCorruptedFileReferencesPayload(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true);
            $this->assertIsArray($payload);
            $payload['fileReferences'] = ['App\Contract', 1];
            file_put_contents($cacheFile, json_encode($payload, JSON_THROW_ON_ERROR));

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testLoadClassNodesRejectsCorruptedFileInstantiationsPayload(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true);
            $this->assertIsArray($payload);
            $payload['fileInstantiations'] = ['App\Base', 1];
            file_put_contents($cacheFile, json_encode($payload, JSON_THROW_ON_ERROR));

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    #[DataProvider('corruptedAnonymousClassNodesProvider')]
    public function testLoadClassNodesRejectsCorruptedAnonymousClassNodesPayload(mixed $corrupted): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true);
            $this->assertIsArray($payload);
            $payload['anonymousClassNodes'] = $corrupted;
            file_put_contents($cacheFile, json_encode($payload, JSON_THROW_ON_ERROR));

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresClassNodesWithInvalidUtf8Text(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $classNodes          = [
            new ClassNode(
                className:   "App\\Invalid\xB1Name",
                file:        $sourceFile,
                line:        1,
                layer:       'Source',
                extends:     null,
                isAbstract:  false,
                isFinal:     true,
                isInterface: false,
                isReadonly:  false,
            ),
        ];

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertStringContainsString("\xEF\xBF\xBD", $loaded[0]->className);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesPreserveTraitFlag(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/FooTrait.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php trait FooTrait {}');

        $classNodes = [
            new ClassNode(
                className:   'App\FooTrait',
                file:        $sourceFile,
                line:        1,
                layer:       'Source',
                extends:     null,
                isAbstract:  false,
                isFinal:     false,
                isInterface: false,
                isReadonly:  false,
                isTrait:     true,
            ),
        ];

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertTrue($loaded[0]->isTrait);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesPreserveEnumFlag(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Status.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php enum Status: string { case Draft = "draft"; }');

        $classNodes = [
            new ClassNode(
                className:   'App\Status',
                file:        $sourceFile,
                line:        1,
                layer:       'Source',
                extends:     null,
                isAbstract:  false,
                isFinal:     false,
                isInterface: false,
                isReadonly:  false,
                isEnum:      true,
            ),
        ];

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertTrue($loaded[0]->isEnum);
            $this->assertFalse($loaded[0]->isClass());
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesPreserveInterfaceExtends(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Middleware.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php interface Middleware extends BaseMiddleware {}');

        $classNodes = [
            new ClassNode(
                className:        'App\Middleware',
                file:             $sourceFile,
                line:             1,
                layer:            'Source',
                extends:          null,
                isAbstract:       false,
                isFinal:          false,
                isInterface:      true,
                isReadonly:       false,
                interfaceExtends: ['App\BaseMiddleware'],
            ),
        ];

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertSame(['App\BaseMiddleware'], $loaded[0]->interfaceExtends);
            $this->assertEquals($classNodes, $loaded);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesLoadOldCachePayloadWithoutInterfaceExtends(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $this->writeCachePayload($cacheDirectory, [
                'metadata' => hash('xxh128', (string) file_get_contents($sourceFile)),
                'nodes'    => [
                    [
                        'className'          => Foo::class,
                        'file'               => $sourceFile,
                        'line'               => 1,
                        'layer'              => 'Source',
                        'extends'            => null,
                        'isAbstract'         => false,
                        'isFinal'            => true,
                        'isInterface'        => false,
                        'isTrait'            => false,
                        'isEnum'             => false,
                        'isReadonly'         => false,
                        'dependencies'       => [],
                        'implements'         => [],
                        'traits'             => [],
                        'methods'            => [],
                        'constants'          => [],
                        'properties'         => [],
                        'functionCalls'      => [],
                        'superglobals'       => [],
                        'languageConstructs' => [],
                        'layers'             => [],
                    ],
                ],
            ], 'analysis-nodes-' . hash('xxh128', "config\0" . $sourceFile) . '.json');

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertSame([], $loaded[0]->interfaceExtends);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesPreserveMethodMetadata(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        $classNodes = [
            new ClassNode(
                className:   Foo::class,
                file:        $sourceFile,
                line:        1,
                layer:       'Source',
                extends:     null,
                isAbstract:  false,
                isFinal:     true,
                isInterface: false,
                isReadonly:  false,
                methods:     [
                    new MethodNode(
                        name:                 '__invoke',
                        visibility:           'public',
                        hasReturnType:        true,
                        isStatic:             false,
                        paramCount:           0,
                        cyclomaticComplexity: 1,
                        lineCount:            3,
                        hasExplicitVisibility: true,
                        line:                 10,
                        isMagic:              true,
                        nestingDepth:         2,
                    ),
                ],
            ),
        ];

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertEquals($classNodes, $loaded);
            $this->assertTrue($loaded[0]->methods[0]->hasExplicitVisibility);
            $this->assertTrue($loaded[0]->methods[0]->isMagic);
            $this->assertSame(2, $loaded[0]->methods[0]->nestingDepth);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesPreserveConstants(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        $classNodes = [
            new ClassNode(
                className:   Foo::class,
                file:        $sourceFile,
                line:        1,
                layer:       'Source',
                extends:     null,
                isAbstract:  false,
                isFinal:     true,
                isInterface: false,
                isReadonly:  false,
                constants:   [
                    new ConstantNode(name: 'VERSION', visibility: 'public', hasExplicitVisibility: true, line: 5),
                    new ConstantNode(name: 'LEGACY', visibility: 'public', hasExplicitVisibility: false, line: 6),
                ],
            ),
        ];

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertEquals($classNodes, $loaded);
            $this->assertTrue($loaded[0]->constants[0]->hasExplicitVisibility);
            $this->assertFalse($loaded[0]->constants[1]->hasExplicitVisibility);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesPreserveProperties(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        $classNodes = [
            new ClassNode(
                className:   Foo::class,
                file:        $sourceFile,
                line:        1,
                layer:       'Source',
                extends:     null,
                isAbstract:  false,
                isFinal:     true,
                isInterface: false,
                isReadonly:  false,
                properties:  [
                    new PropertyNode(name: 'name', visibility: 'private', hasExplicitVisibility: true, line: 8),
                    new PropertyNode(name: 'legacy', visibility: 'public', hasExplicitVisibility: false, line: 9),
                ],
                isEnum:      true,
                enumCases:   [
                    new EnumCaseNode(name: 'Hearts', line: 4, value: 'H'),
                    new EnumCaseNode(name: 'Spades', line: 5, value: 7, sharesLine: true),
                    new EnumCaseNode(name: 'Joker', line: 6),
                ],
                enumBackingType: 'string',
            ),
        ];

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null;

            $this->assertIsArray($loaded);
            $this->assertEquals($classNodes, $loaded);
            $this->assertTrue($loaded[0]->properties[0]->hasExplicitVisibility);
            $this->assertFalse($loaded[0]->properties[1]->hasExplicitVisibility);
            $this->assertSame(['Hearts', 'Spades', 'Joker'], array_column($loaded[0]->enumCases, 'name'));
            $this->assertSame(['H', 7, null], array_column($loaded[0]->enumCases, 'value'));
            $this->assertSame([false, true, false], array_column($loaded[0]->enumCases, 'sharesLine'));
            $this->assertSame('string', $loaded[0]->enumBackingType);
        } finally {
            if (file_exists($sourceFile)) {
                unlink($sourceFile);
            }

            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoreClassNodesCreatesMissingCacheDirectory(): void
    {
        $basePath            = $this->createTempDirectory();
        $sourceFile          = $basePath . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider());

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->clear();
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);

            $this->assertInstanceOf(
                ClassNode::class,
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'][0] ?? null
            );
        } finally {
            $analysisResultCache->clear();
            unlink($sourceFile);
            $this->removeTempDirectory($basePath);
        }
    }

    public function testClassNodesMissWhenCacheFileDoesNotExist(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config', true));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testStoresAndLoadsClassNodesWithFileAnalysis(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $fileAnalysis        = new FileAnalysis(
            file: $sourceFile,
            hasUtf8Bom: false,
            hasValidUtf8: true,
            invalidPhpTagLine: null,
            hasValidAst: true,
            declaresSymbols: true,
            hasSideEffects: false,
            sideEffectLine: 1,
            nonCanonicalKeywordConstants: [[3, 'TRUE'], [5, '\\NULL']],
            largeNumericLiterals: [[7, '10000', 10000], [8, '1e10', 10000000000.0]],
            attributesWithEmptyParentheses: [[9, 'App\\Attr'], [9, 'Override']],
        );

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $classNodes = [$this->makeClassNode($sourceFile)];
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes, $fileAnalysis);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'config', true);

            $this->assertNotNull($loaded);
            $this->assertEquals($classNodes, $loaded['classNodes']);
            $this->assertEquals($fileAnalysis, $loaded['fileAnalysis']);
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testDocblockDependencyPayloadOnlyServesTheModeItWasBuiltIn(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $classNodes          = [$this->makeClassNode($sourceFile)];

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'with', $classNodes, withDocblockDependencies: true);
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'without', $classNodes);

            $this->assertNotNull(
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'with', withDocblockDependencies: true)
            );
            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'with'));
            $this->assertNotNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'without'));
            $this->assertNull(
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'without', withDocblockDependencies: true)
            );
            $this->assertNull(
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'missing', withDocblockDependencies: true)
            );

            // A run without the option stores the payload it always stored.
            $marked = array_filter(
                (array) glob($cacheDirectory . '/analysis-nodes-*'),
                static fn (mixed $payload): bool => str_contains(
                    (string) file_get_contents((string) $payload),
                    'withDocblockDependencies'
                )
            );

            $this->assertCount(1, $marked);

            $analysisCacheMetadataFactory = new AnalysisCacheMetadataFactory(new FileHashProvider());
            $without                      = $analysisCacheMetadataFactory->metadata(__DIR__, $sourceFile, [], []);
            $with                         = $analysisCacheMetadataFactory->metadata(__DIR__, $sourceFile, [], [], true);

            $this->assertArrayNotHasKey('withDocblockDependencies', $without);
            $this->assertSame($without + ['withDocblockDependencies' => true], $with);
            $this->assertSame(
                $analysisCacheMetadataFactory->key($without),
                $analysisCacheMetadataFactory->key($with)
            );

            // The circular dependency check and its allowed pairs are part of
            // both, so that no mode reads the violations of another.
            $forbidden = $analysisCacheMetadataFactory->metadata(__DIR__, $sourceFile, [], [], false, true);
            $allowing  = $analysisCacheMetadataFactory->metadata(
                __DIR__,
                $sourceFile,
                [],
                [],
                false,
                true,
                [['Analyser', 'Cache']]
            );

            $this->assertSame(
                $without,
                $analysisCacheMetadataFactory->metadata(__DIR__, $sourceFile, [], [], false, false, [['A', 'B']])
            );
            $this->assertSame($without + ['circularDependencies' => []], $forbidden);
            $this->assertSame($without + ['circularDependencies' => [['Analyser', 'Cache']]], $allowing);
            $this->assertCount(3, array_unique([
                $analysisCacheMetadataFactory->key($without),
                $analysisCacheMetadataFactory->key($forbidden),
                $analysisCacheMetadataFactory->key($allowing),
            ]));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testSignaturesRoundTripAndFollowTheCapabilityOfThePayload(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $withoutSignatures   = $this->makeClassNode($sourceFile);
        $withSignatures      = new ClassNode(
            className:   $withoutSignatures->className,
            file:        $sourceFile,
            line:        1,
            layer:       'Source',
            extends:     null,
            isAbstract:  false,
            isFinal:     true,
            isInterface: false,
            isReadonly:  false,
            signatures:  [
                new ClassSignature('App\Money', 'value', ClassSignature::PARAM, 'public', 3),
                new ClassSignature('App\Money', 'value', ClassSignature::PROPERTY, 'private', 3, true),
            ],
        );

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            // Collected: reused whether or not the run needs them.
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'with', [$withSignatures], withSignatures: true);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'with', withSignatures: true);
            $this->assertNotNull($loaded);
            $this->assertEquals([$withSignatures], $loaded['classNodes']);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'with');
            $this->assertNotNull($loaded);
            $this->assertSame([], $loaded['classNodes'][0]->signatures);

            // Not collected: a run that needs them must extract again.
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'without', [$withoutSignatures]);

            $this->assertNotNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'without'));
            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'without', withSignatures: true));

            // Collected but none declared: an empty list is still a hit.
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'empty', [$withoutSignatures], withSignatures: true);

            $this->assertNotNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'empty', withSignatures: true));

            // A file without any class-like records the capability as well.
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'no-nodes', [], withSignatures: true);

            $this->assertNotNull(
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'no-nodes', withSignatures: true)
            );
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testFileReferencesFollowTheCapabilityOfThePayload(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $store               = static function (
            string $namespace,
            bool $withFileReferences
        ) use (
            $analysisResultCache,
            $sourceFile,
        ): void {
            $analysisResultCache->storeAnalysisNodes(
                $sourceFile,
                $namespace,
                [],
                fileReferences: $withFileReferences ? ['App\Referenced'] : [],
                fileInstantiations: $withFileReferences ? ['App\Instantiated'] : [],
                withFileReferences: $withFileReferences,
            );
        };

        file_put_contents($sourceFile, '<?php new App\Instantiated();');

        try {
            // Collected: reused whether or not the run needs them.
            $store('with', true);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'with');
            $this->assertNotNull($loaded);
            $this->assertSame(['App\Referenced'], $loaded['fileReferences']);
            $this->assertSame(['App\Instantiated'], $loaded['fileInstantiations']);

            $loaded = $analysisResultCache->loadAnalysisNodes($sourceFile, 'with', withFileReferences: false);
            $this->assertNotNull($loaded);
            $this->assertSame([], $loaded['fileReferences']);
            $this->assertSame([], $loaded['fileInstantiations']);

            // Not collected: a run that needs them must extract again.
            $store('without', false);

            $this->assertNotNull(
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'without', withFileReferences: false)
            );
            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'without'));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMalformedSignatureTupleIsACacheMissOnlyWhenSignaturesAreNeeded(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            foreach (
                [
                    'not a list'       => ['App\Money'],
                    'wrong length'     => [['App\Money', 'money']],
                    'wrong type name'  => [[1, 'money', 'param', 'public', 3, false]],
                    'wrong name'       => [['App\Money', 1, 'param', 'public', 3, false]],
                    'wrong kind'       => [['App\Money', 'money', 1, 'public', 3, false]],
                    'wrong visibility' => [['App\Money', 'money', 'param', 1, 3, false]],
                    'wrong line'       => [['App\Money', 'money', 'param', 'public', '3', false]],
                    'wrong promoted'   => [['App\Money', 'money', 'param', 'public', 3, 0]],
                    'not a tuple'      => [
                        [
                            'type'       => 'App\Money',
                            'name'       => 'money',
                            'kind'       => 'param',
                            'visibility' => 'public',
                            'line'       => 3,
                            'isPromoted' => false,
                        ],
                    ],
                ] as $signatures
            ) {
                $analysisResultCache->storeAnalysisNodes(
                    $sourceFile,
                    'config',
                    [$this->makeClassNode($sourceFile)],
                    withSignatures: true,
                );

                $path    = $this->firstJsonFile($cacheDirectory);
                $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($payload);
                $this->assertIsArray($payload['nodes']);
                $this->assertIsArray($payload['nodes'][0]);
                $payload['nodes'][0]['signatures'] = $signatures;
                file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

                $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config', withSignatures: true));
                $this->assertNotNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
            }
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesWithFileAnalysisMissesLegacyEntryWithoutFileFacts(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config', true));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /**
     * @return iterable<string, array{
     *     list<array{int, string}>,
     *     list<array{int, string, int|float}>,
     *     list<array{int, string}>,
     * }>
     */
    public static function optionalFileAnalysisListsProvider(): iterable
    {
        yield 'all omitted' => [[], [], []];
        yield 'only keyword constants' => [[[3, 'TRUE'], [5, '\\NULL']], [], []];
        yield 'only numeric literals' => [[], [[7, '10000', 10000], [8, '1.25', 1.25]], []];
        yield 'numeric literal types' => [
            [],
            [
                [1, '0', 0],
                [2, '10000', 10000],
                [3, '0.0', 0.0],
                [4, '1.0', 1.0],
                [5, '1.25', 1.25],
                [6, '1e10', 1e10],
                [7, '2.5e-3', 2.5e-3],
                [8, '1e25', 1e25],
            ],
            [],
        ];
        yield 'only attributes' => [[], [], [[9, 'App\\Attr'], [9, 'Override']]];
        yield 'all present' => [[[3, 'TRUE']], [[7, '10000', 10000]], [[9, 'Override']]];
    }

    /**
     * @param list<array{int, string}> $nonCanonicalKeywordConstants
     * @param list<array{int, string, int|float}> $largeNumericLiterals
     * @param list<array{int, string}> $attributesWithEmptyParentheses
     */
    #[DataProvider('optionalFileAnalysisListsProvider')]
    public function testFileAnalysisUsesCompactScalarsAndSparseLists(
        array $nonCanonicalKeywordConstants,
        array $largeNumericLiterals,
        array $attributesWithEmptyParentheses,
    ): void {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $fileAnalysis        = new FileAnalysis(
            file: $sourceFile,
            hasUtf8Bom: true,
            hasValidUtf8: false,
            invalidPhpTagLine: 3,
            hasValidAst: false,
            declaresSymbols: false,
            hasSideEffects: true,
            sideEffectLine: 5,
            nonCanonicalKeywordConstants: $nonCanonicalKeywordConstants,
            largeNumericLiterals: $largeNumericLiterals,
            attributesWithEmptyParentheses: $attributesWithEmptyParentheses,
        );

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [], $fileAnalysis);

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($payload);
            $expected = ['scalars' => [true, false, 3, false, false, true, 5]];

            if ($nonCanonicalKeywordConstants !== []) {
                $expected['nonCanonicalKeywordConstants'] = $nonCanonicalKeywordConstants;
            }

            if ($largeNumericLiterals !== []) {
                $expected['largeNumericLiterals'] = $largeNumericLiterals;
            }

            if ($attributesWithEmptyParentheses !== []) {
                $expected['attributesWithEmptyParentheses'] = $attributesWithEmptyParentheses;
            }

            $this->assertSame($expected, $payload['fileAnalysis']);

            $nextRunCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
            $loaded       = $nextRunCache->loadAnalysisNodes($sourceFile, 'config', true);
            $this->assertNotNull($loaded);
            $this->assertEquals($fileAnalysis, $loaded['fileAnalysis']);
            $this->assertSame($sourceFile, $loaded['fileAnalysis']->file);
            $this->assertSame($nonCanonicalKeywordConstants, $loaded['fileAnalysis']->nonCanonicalKeywordConstants);
            $this->assertSame($largeNumericLiterals, $loaded['fileAnalysis']->largeNumericLiterals);
            $this->assertSame(
                $attributesWithEmptyParentheses,
                $loaded['fileAnalysis']->attributesWithEmptyParentheses
            );

            // Explicit empty lists hydrate just like omitted lists.
            $payload['fileAnalysis'] = $expected + [
                'nonCanonicalKeywordConstants'   => [],
                'largeNumericLiterals'           => [],
                'attributesWithEmptyParentheses' => [],
            ];
            $this->writeCachePayload($cacheDirectory, $payload, $cacheFile);
            $this->assertEquals($loaded, $nextRunCache->loadAnalysisNodes($sourceFile, 'config', true));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    private function malformedFileAnalyses(): iterable
    {
        $scalars = [false, true, null, true, true, false, 1];
        $valid   = ['scalars' => $scalars];

        yield 'null facts' => [null];
        yield 'string facts' => ['bad'];
        yield 'boolean facts' => [false];
        yield 'integer facts' => [1];
        yield 'missing scalars' => [[]];
        yield 'numeric keys' => [[0 => 'bad']];
        yield 'bare scalar list' => [$scalars];
        yield 'null scalars' => [['scalars' => null]];
        yield 'string scalars' => [['scalars' => 'bad']];
        yield 'empty scalar list' => [['scalars' => []]];
        yield 'missing scalar entry' => [['scalars' => [false, true, null, true, true, false]]];
        yield 'extra scalar entry' => [['scalars' => [...$scalars, 2]]];
        yield 'scalar list with gap' => [['scalars' => [false, true, null, true, true, false, 7 => 1]]];
        yield 'scalar list with string key' => [
            ['scalars' => [false, true, null, true, true, false, 'sideEffectLine' => 1]],
        ];
        yield 'scalar list with reordered keys' => [['scalars' => [1 => true, 0 => false] + $scalars]];
        yield 'legacy associative scalars' => [
            [
                'hasUtf8Bom'        => false,
                'hasValidUtf8'      => true,
                'invalidPhpTagLine' => null,
                'hasValidAst'       => true,
                'declaresSymbols'   => true,
                'hasSideEffects'    => false,
                'sideEffectLine'    => 1,
            ],
        ];

        foreach ([0, 1, 3, 4, 5] as $index) {
            foreach (['string' => 'true', 'integer' => 1, 'null' => null, 'array' => []] as $type => $value) {
                $invalid         = $scalars;
                $invalid[$index] = $value;
                yield 'boolean scalar ' . $index . ' with ' . $type => [['scalars' => $invalid]];
            }
        }

        foreach ([2, 6] as $index) {
            foreach (['string' => '1', 'float' => 1.5, 'boolean' => false, 'array' => []] as $type => $value) {
                $invalid         = $scalars;
                $invalid[$index] = $value;
                yield 'line scalar ' . $index . ' with ' . $type => [['scalars' => $invalid]];
            }
        }

        yield 'null side-effect line' => [['scalars' => [false, true, null, true, true, false, null]]];
        yield 'invalid keyword constants type' => [[...$valid, 'nonCanonicalKeywordConstants' => 'bad']];
        yield 'keyword constants not a list' => [[...$valid, 'nonCanonicalKeywordConstants' => ['a' => [1, 'TRUE']]]];
        yield 'keyword constant not an array' => [[...$valid, 'nonCanonicalKeywordConstants' => ['bad']]];
        yield 'keyword constant not a pair' => [[...$valid, 'nonCanonicalKeywordConstants' => [[1]]]];
        yield 'keyword constant with extra entry' => [
            [...$valid, 'nonCanonicalKeywordConstants' => [[1, 'TRUE', 'extra']]],
        ];
        yield 'keyword constant with invalid line' => [[...$valid, 'nonCanonicalKeywordConstants' => [['1', 'TRUE']]]];
        yield 'keyword constant with invalid spelling' => [[...$valid, 'nonCanonicalKeywordConstants' => [[1, 1]]]];
        yield 'invalid numeric literals type' => [[...$valid, 'largeNumericLiterals' => 'bad']];
        yield 'numeric literals not a list' => [[...$valid, 'largeNumericLiterals' => ['bad' => [1, '10000', 10000]]]];
        yield 'numeric literal not an array' => [[...$valid, 'largeNumericLiterals' => ['bad']]];
        yield 'numeric literal not a triple' => [[...$valid, 'largeNumericLiterals' => [[1, '10000']]]];
        yield 'numeric literal with extra entry' => [
            [...$valid, 'largeNumericLiterals' => [[1, '10000', 10000, 'extra']]],
        ];
        yield 'numeric literal with invalid line' => [[...$valid, 'largeNumericLiterals' => [['1', '10000', 10000]]]];
        yield 'numeric literal with invalid spelling' => [[...$valid, 'largeNumericLiterals' => [[1, 10000, 10000]]]];
        yield 'numeric literal with invalid value' => [[...$valid, 'largeNumericLiterals' => [[1, '10000', '10000']]]];
        yield 'invalid attributes type' => [[...$valid, 'attributesWithEmptyParentheses' => 'bad']];
        yield 'attributes not a list' => [[...$valid, 'attributesWithEmptyParentheses' => ['a' => [1, 'Attr']]]];
        yield 'attribute not an array' => [[...$valid, 'attributesWithEmptyParentheses' => ['bad']]];
        yield 'attribute not a pair' => [[...$valid, 'attributesWithEmptyParentheses' => [[1]]]];
        yield 'attribute with extra entry' => [
            [...$valid, 'attributesWithEmptyParentheses' => [[1, 'Attr', 'extra']]],
        ];
        yield 'attribute with invalid line' => [[...$valid, 'attributesWithEmptyParentheses' => [['1', 'Attr']]]];
        yield 'attribute with invalid name' => [[...$valid, 'attributesWithEmptyParentheses' => [[1, 1]]]];
    }

    public function testClassNodesWithFileAnalysisMissesMalformedFacts(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes(
                $sourceFile,
                'config',
                [$this->makeClassNode($sourceFile)],
                new FileAnalysis($sourceFile, false, true, null, true, true, false, 1),
            );

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($payload);

            foreach ($this->malformedFileAnalyses() as $description => [$fileAnalysis]) {
                $payload['fileAnalysis'] = $fileAnalysis;
                $this->writeCachePayload($cacheDirectory, $payload, $cacheFile);

                $this->assertNull(
                    $analysisResultCache->loadAnalysisNodes($sourceFile, 'config', true),
                    $description,
                );
            }
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesWithFileAnalysisMissesMalformedNodesWhenFactsAreValid(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes(
                $sourceFile,
                'config',
                [$this->makeClassNode($sourceFile)],
                new FileAnalysis($sourceFile, false, true, null, true, true, false, 1),
            );

            $cacheFile = $this->firstJsonFile($cacheDirectory);
            $payload   = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($payload);
            $payload['nodes'] = 'invalid';
            $this->writeCachePayload($cacheDirectory, $payload, $cacheFile);

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config', true));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesMissWhenFileMetadataChanges(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);
            file_put_contents($sourceFile, '<?php class Foo { public function changed(): void {} }');

            $nextRunCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

            $this->assertNull($nextRunCache->loadAnalysisNodes($sourceFile, 'config'));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClearResetsSharedFileHashes(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceDirectory     = $this->createTempDirectory();
        $sourceFile          = $sourceDirectory . '/Foo.php';
        $fileHashProvider    = new FileHashProvider();
        $analysisResultCache = new AnalysisResultCache(__DIR__, $fileHashProvider, $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $originalHash = $fileHashProvider->hash($sourceFile);
            file_put_contents($sourceFile, '<?php final class Foo {}');

            $this->assertSame($originalHash, $fileHashProvider->hash($sourceFile));

            $analysisResultCache->clear();

            $this->assertSame(hash_file('xxh128', $sourceFile), $fileHashProvider->hash($sourceFile));
            $this->assertNotSame($originalHash, $fileHashProvider->hash($sourceFile));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($sourceDirectory);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testClassNodesHitWhenOnlyFileMtimeChanges(): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);
        $classNodes          = [$this->makeClassNode($sourceFile)];

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', $classNodes);
            touch($sourceFile, 1234567890);

            $this->assertEquals(
                $classNodes,
                $analysisResultCache->loadAnalysisNodes($sourceFile, 'config')['classNodes'] ?? null
            );
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedClassNodePayloadProvider(): iterable
    {
        yield 'nodes is not an array' => [['nodes' => 'bad']];
        yield 'node is not an array' => [['nodes' => ['bad']]];
        yield 'node has numeric keys' => [['nodes' => [['bad']]]];
        yield 'node has invalid scalar types' => [
            [
                'nodes' => [
                    [
                        'className'     => 10,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'constants'     => [],
                        'properties'    => [],
                        'methods'       => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'node has missing isEnum field' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'node has missing isTrait field' => [
            [
                'nodes' => [
                    [
                        'className'   => Foo::class,
                        'file'        => __FILE__,
                        'line'        => 1,
                        'layer'       => null,
                        'extends'     => null,
                        'isAbstract'  => false,
                        'isFinal'     => true,
                        'isInterface' => false,
                        'isEnum'      => false,
                        'isReadonly'  => false,
                        // 'isTrait' intentionally absent — simulates an old cache entry
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'node has invalid isApi field' => [
            [
                'nodes' => [
                    [
                        'className'   => Foo::class,
                        'line'        => 1,
                        'layer'       => null,
                        'extends'     => null,
                        'isAbstract'  => false,
                        'isFinal'     => true,
                        'isInterface' => false,
                        'isTrait'     => false,
                        'isEnum'      => false,
                        'isReadonly'  => false,
                        'isApi'       => 'yes',
                    ],
                ],
            ],
        ];
        yield 'node has invalid attributes field' => [
            [
                'nodes' => [
                    [
                        'className'   => Foo::class,
                        'line'        => 1,
                        'layer'       => null,
                        'extends'     => null,
                        'isAbstract'  => false,
                        'isFinal'     => true,
                        'isInterface' => false,
                        'isTrait'     => false,
                        'isEnum'      => false,
                        'isReadonly'  => false,
                        'attributes'  => [1],
                    ],
                ],
            ],
        ];
        yield 'node has invalid string array key' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => ['bad' => 'App\Bar'],
                        'implements'    => [],
                        'traits'        => [],
                        'constants'     => [],
                        'properties'    => [],
                        'methods'       => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'node has invalid interfaceExtends field' => [
            [
                'nodes' => [
                    [
                        'className'          => Foo::class,
                        'file'               => __FILE__,
                        'line'               => 1,
                        'layer'              => null,
                        'extends'            => null,
                        'isAbstract'         => false,
                        'isFinal'            => true,
                        'isInterface'        => false,
                        'isTrait'            => false,
                        'isEnum'             => false,
                        'isReadonly'         => false,
                        'dependencies'       => [],
                        'implements'         => [],
                        'interfaceExtends'   => [10],
                        'traits'             => [],
                        'constants'          => [],
                        'properties'         => [],
                        'methods'            => [],
                        'functionCalls'      => [],
                        'superglobals'       => [],
                        'languageConstructs' => [],
                        'layers'             => [],
                    ],
                ],
            ],
        ];
        yield 'node has non-array string array field' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => 'bad',
                        'implements'    => [],
                        'traits'        => [],
                        'constants'     => [],
                        'properties'    => [],
                        'methods'       => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'node has non-string list item' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [10],
                        'implements'    => [],
                        'traits'        => [],
                        'constants'     => [],
                        'properties'    => [],
                        'methods'       => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'method is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => ['bad'],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'method is not a tuple' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [['bad']],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'method has invalid types' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [['run', 'public', true, false, 0, 1, 1, true, 'bad', false, [], 0]],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'method has invalid parameter names' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [['run', 'public', true, false, 0, 1, 1, true, 1, false, ['id', 1], 0]],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'method has invalid nesting depth' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [['run', 'public', true, false, 0, 1, 1, true, 1, false, ['id'], '2']],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'method tuple is too short' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [['run', 'public', true, false, 0, 1, 1, 1, false]],
                        'constants'     => [],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'constants is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => 'bad',
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'constant is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => ['bad'],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'constant is not a tuple' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [['bad']],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'constant has invalid types' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [['VERSION', 'public', true, 'bad']],
                        'properties'    => [],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'properties is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => 'bad',
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'property is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => ['bad'],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'property is not a tuple' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [['bad']],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'property has invalid types' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => false,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [['name', 'private', true, 'bad']],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum cases is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => true,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'enumCases'     => 'bad',
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum case is not an array' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => true,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'enumCases'     => ['bad'],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum case is not a tuple' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => true,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'enumCases'     => [['Hearts', 4]],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum case has invalid types' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => true,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'enumCases'     => [['Hearts', 'bad', null, false]],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum case value has invalid type' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => true,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'enumCases'     => [['Hearts', 4, ['bad'], false]],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum case shared-line flag has invalid type' => [
            [
                'nodes' => [
                    [
                        'className'     => Foo::class,
                        'file'          => __FILE__,
                        'line'          => 1,
                        'layer'         => null,
                        'extends'       => null,
                        'isAbstract'    => false,
                        'isFinal'       => true,
                        'isInterface'   => false,
                        'isTrait'       => false,
                        'isEnum'        => true,
                        'isReadonly'    => false,
                        'dependencies'  => [],
                        'implements'    => [],
                        'traits'        => [],
                        'methods'       => [],
                        'constants'     => [],
                        'properties'    => [],
                        'enumCases'     => [['Hearts', 4, null, 'yes']],
                        'functionCalls' => [],
                        'superglobals'  => [],
                        'layers'        => [],
                    ],
                ],
            ],
        ];
        yield 'enum backing type has invalid type' => [
            [
                'nodes' => [
                    [
                        'className'       => Foo::class,
                        'file'            => __FILE__,
                        'line'            => 1,
                        'layer'           => null,
                        'extends'         => null,
                        'isAbstract'      => false,
                        'isFinal'         => true,
                        'isInterface'     => false,
                        'isTrait'         => false,
                        'isEnum'          => true,
                        'isReadonly'      => false,
                        'dependencies'    => [],
                        'implements'      => [],
                        'traits'          => [],
                        'methods'         => [],
                        'constants'       => [],
                        'properties'      => [],
                        'enumCases'       => [],
                        'enumBackingType' => 1,
                        'functionCalls'   => [],
                        'superglobals'    => [],
                        'layers'          => [],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payloadOverride
     */
    #[DataProvider('malformedClassNodePayloadProvider')]
    public function testClassNodesMissWhenPayloadIsMalformed(array $payloadOverride): void
    {
        $cacheDirectory      = $this->createTempDirectory();
        $sourceFile          = $cacheDirectory . '/Foo.php';
        $analysisResultCache = new AnalysisResultCache(__DIR__, new FileHashProvider(), $cacheDirectory);

        file_put_contents($sourceFile, '<?php class Foo {}');

        try {
            $analysisResultCache->storeAnalysisNodes($sourceFile, 'config', [$this->makeClassNode($sourceFile)]);
            $cacheFile = $this->firstJsonFile($cacheDirectory);

            $this->writeCachePayload($cacheDirectory, [
                'metadata' => hash('xxh128', (string) file_get_contents($sourceFile)),
                ...$payloadOverride,
            ], $cacheFile);

            $this->assertNull($analysisResultCache->loadAnalysisNodes($sourceFile, 'config'));
        } finally {
            unlink($sourceFile);
            $this->removeTempDirectory($cacheDirectory);
        }
    }

    public function testMetadataIncludesConfigAndAnalysedFiles(): void
    {
        $directory = $this->createTempDirectory();
        $config    = $directory . '/structarmed.php';
        $source    = $directory . '/Example.php';

        file_put_contents($config, '<?php return null;');
        file_put_contents($source, '<?php class Example {}');

        try {
            $metadata = (new AnalysisCacheMetadataFactory(new FileHashProvider()))->metadata(
                $directory,
                $config,
                ['src'],
                [$source]
            );

            $this->assertSame($directory, $metadata['basePath']);
            $this->assertSame($config, $metadata['configPath']);
            $this->assertSame(['src'], $metadata['scanPaths']);
            $this->assertSame(5, $metadata['version']);
            $this->assertIsString($metadata['configHash']);
            $this->assertIsString($metadata['composerGeneratedVersionHash']);

            $filesHashContext = hash_init('xxh128');
            hash_update($filesHashContext, $source . "\0" . hash_file('xxh128', $source) . "\0");

            $this->assertSame(hash_final($filesHashContext), $metadata['filesHash']);
            $this->assertSame(
                (new AnalysisCacheMetadataFactory(new FileHashProvider()))->key($metadata),
                (new AnalysisCacheMetadataFactory(new FileHashProvider()))->key($metadata)
            );
        } finally {
            if (file_exists($config)) {
                unlink($config);
            }

            if (file_exists($source)) {
                unlink($source);
            }

            $this->removeTempDirectory($directory);
        }
    }

    public function testMetadataKeyHandlesInvalidUtf8Text(): void
    {
        $metadata = [
            'version'                      => 1,
            'basePath'                     => "/tmp/project\xB1",
            'configPath'                   => "/tmp/project\xB1/structarmed.php",
            'composerGeneratedVersionHash' => 'same',
            'scanPaths'                    => ["src\xB1"],
        ];

        $this->assertMatchesRegularExpression(
            '/^[a-f0-9]{32}$/',
            (new AnalysisCacheMetadataFactory(new FileHashProvider()))->key($metadata)
        );
    }

    public function testMetadataIncludesComposerGeneratedVersionHash(): void
    {
        $directory = $this->createTempDirectory();
        $config    = $directory . '/structarmed.php';
        $source    = $directory . '/Example.php';

        file_put_contents($config, '<?php return null;');
        file_put_contents($source, '<?php class Example {}');

        try {
            $metadata = (new AnalysisCacheMetadataFactory(new FileHashProvider()))->metadata(
                $directory,
                $config,
                ['src'],
                [$source]
            );

            $this->assertIsString($metadata['composerGeneratedVersionHash']);
        } finally {
            foreach ([$config, $source] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }

            $this->removeTempDirectory($directory);
        }
    }

    public function testComposerGeneratedVersionHashUsesRootPackageWhenStructarmedIsNotInstalled(): void
    {
        $canGetVendors = new ReflectionProperty(InstalledVersions::class, 'canGetVendors');
        $installed     = new ReflectionProperty(InstalledVersions::class, 'installed');
        $isLocalDir    = new ReflectionProperty(InstalledVersions::class, 'installedIsLocalDir');

        $origCanGetVendors = $canGetVendors->getValue();
        $origInstalled     = $installed->getValue();
        $origIsLocalDir    = $isLocalDir->getValue();

        try {
            $canGetVendors->setValue(null, false);
            InstalledVersions::reload([
                'root'     => [
                    'name'           => 'some/project',
                    'pretty_version' => 'dev-main',
                    'version'        => 'dev-main',
                    'reference'      => null,
                    'type'           => 'project',
                    'install_path'   => __DIR__,
                    'aliases'        => [],
                    'dev'            => true,
                ],
                'versions' => [],
            ]);

            $this->assertSame(
                hash('xxh128', json_encode(InstalledVersions::getRootPackage(), JSON_THROW_ON_ERROR)),
                (new AnalysisCacheMetadataFactory(new FileHashProvider()))->composerGeneratedVersionHash()
            );
        } finally {
            $installed->setValue(null, $origInstalled);
            $isLocalDir->setValue(null, $origIsLocalDir);
            $canGetVendors->setValue(null, $origCanGetVendors);
        }
    }

    public function testMetadataFileHashDoesNotChangeWhenOnlyFileMtimeChanges(): void
    {
        $directory = $this->createTempDirectory();
        $config    = $directory . '/structarmed.php';
        $source    = $directory . '/Example.php';

        file_put_contents($config, '<?php return null;');
        file_put_contents($source, '<?php class Example {}');

        try {
            $analysisCacheMetadataFactory = new AnalysisCacheMetadataFactory(new FileHashProvider());
            $metadataBefore               = $analysisCacheMetadataFactory->metadata(
                $directory,
                $config,
                ['src'],
                [$source]
            );

            touch($source, 1234567890);

            $metadataAfter = $analysisCacheMetadataFactory->metadata(
                $directory,
                $config,
                ['src'],
                [$source]
            );

            $this->assertSame($metadataBefore['filesHash'], $metadataAfter['filesHash']);
        } finally {
            foreach ([$config, $source] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }

            $this->removeTempDirectory($directory);
        }
    }

    public function testConfigHashChangesWhenImportedFileChanges(): void
    {
        $directory = $this->createTempDirectory();
        $config    = $directory . '/structarmed.php';
        $imported  = $directory . '/module.php';

        file_put_contents($config, '<?php return null;');
        file_put_contents($imported, '<?php return null;');

        try {
            $configHash = (new AnalysisCacheMetadataFactory(new FileHashProvider()))->configHash($config, [$imported]);

            $this->assertNotSame(
                (new AnalysisCacheMetadataFactory(new FileHashProvider()))->configHash($config, []),
                $configHash
            );

            file_put_contents($imported, '<?php return false;');

            $this->assertNotSame(
                (new AnalysisCacheMetadataFactory(new FileHashProvider()))->configHash($config, [$imported]),
                $configHash
            );
        } finally {
            foreach ([$config, $imported] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }

            $this->removeTempDirectory($directory);
        }
    }

    public function testCacheMissesWhenComposerGeneratedVersionChanges(): void
    {
        $directory = $this->createTempDirectory();
        $config    = $directory . '/structarmed.php';
        $source    = $directory . '/Example.php';
        $cacheDir  = $this->createTempDirectory();

        file_put_contents($config, '<?php return null;');
        file_put_contents($source, '<?php class Example {}');

        try {
            $analysisCacheMetadataFactory = new AnalysisCacheMetadataFactory(new FileHashProvider());
            $analysisResultCache          = new AnalysisResultCache($directory, new FileHashProvider(), $cacheDir);
            $metadataBefore               = $analysisCacheMetadataFactory->metadata(
                $directory,
                $config,
                ['src'],
                [$source]
            );
            $key                          = $analysisCacheMetadataFactory->key($metadataBefore);

            $analysisResultCache->store($key, $metadataBefore, new RuleViolationCollection());

            $this->assertInstanceOf(RuleViolationCollection::class, $analysisResultCache->load($key, $metadataBefore));

            $metadataAfter                                 = $analysisCacheMetadataFactory->metadata(
                $directory,
                $config,
                ['src'],
                [$source]
            );
            $metadataAfter['composerGeneratedVersionHash'] = 'changed';

            $this->assertNotSame($key, $analysisCacheMetadataFactory->key($metadataAfter));
            $this->assertNotInstanceOf(
                RuleViolationCollection::class,
                $analysisResultCache->load($key, $metadataAfter)
            );
        } finally {
            foreach ([$config, $source] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }

            $this->removeTempDirectory($directory);
            $this->removeTempDirectory($cacheDir);
        }
    }

    private function createTempDirectory(): string
    {
        $path = str_replace('\\', '/', sys_get_temp_dir()) . '/structarmed-cache-test-' . bin2hex(random_bytes(6));
        mkdir($path);

        return $path;
    }

    private function makeClassNode(string $file): ClassNode
    {
        return new ClassNode(
            className:     Foo::class,
            file:          $file,
            line:          1,
            layer:         'Source',
            extends:       null,
            isAbstract:    false,
            isFinal:       true,
            isInterface:   false,
            isReadonly:    false,
            dependencies:  ['App\Bar'],
            implements:    ['Stringable'],
            methods:       [
                new MethodNode(
                    name:                 'run',
                    visibility:           'public',
                    hasReturnType:        true,
                    isStatic:             false,
                    paramCount:           0,
                    cyclomaticComplexity: 1,
                    lineCount:            1,
                    hasExplicitVisibility: true,
                    line:                 1,
                ),
            ],
            constants:     [
                new ConstantNode(name: 'VERSION', visibility: 'public', hasExplicitVisibility: true, line: 3),
            ],
            properties:    [
                new PropertyNode(name: 'name', visibility: 'private', hasExplicitVisibility: true, line: 5),
            ],
            functionCalls: ['sprintf'],
            superglobals:  ['_SERVER'],
            constantFetches: ['PHP_EOL'],
            isApi:         true,
            isInternal:    true,
            attributes:    ['App\Exported'],
        );
    }

    private function firstJsonFile(string $cacheDirectory): string
    {
        $files = array_values(array_filter(
            glob($cacheDirectory . '/*.json') ?: [],
            static fn (string $file): bool => basename($file) !== '_metadata.json'
        ));
        $this->assertNotSame([], $files);

        return $files[0];
    }

    private function removeTempDirectory(string $path): void
    {
        foreach (glob($path . '/*.json') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($path . '/nested')) {
            rmdir($path . '/nested');
        }

        if (is_dir($path)) {
            rmdir($path);
        }
    }

    /**
     * @param array<mixed, mixed> $payload
     */
    private function writeCachePayload(string $cacheDirectory, array $payload, string $filename = 'key.json'): void
    {
        $isAbsolute = str_starts_with($filename, '/')
            || str_starts_with($filename, '\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $filename) === 1;
        $path       = $isAbsolute ? $filename : $cacheDirectory . '/' . $filename;

        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        if ($filename === 'key.json') {
            $json = substr($json, 0, -1) . ',"violations":[' . "\n]}\n";
        }

        file_put_contents($path, $json);
    }
}
