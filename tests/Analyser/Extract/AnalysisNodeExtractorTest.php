<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Extract;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\Analyser\Capture\FileAnalysisProvider;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\Extract\ExtractionResult;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\LayerResolver\Resolvers\NamespaceLayerResolver;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function count;
use function file_put_contents;

#[CoversClass(AnalysisNodeExtractor::class)]
#[CoversClass(AnalysisNodeVisitor::class)]
#[CoversClass(ExtractionResult::class)]
final class AnalysisNodeExtractorTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testExtractReturnsEmptyArrayForNoFiles(): void
    {
        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], '/tmp');
        $analysisNodeExtractor  = new AnalysisNodeExtractor($namespaceLayerResolver);

        $extractionResult = $analysisNodeExtractor->extract([]);

        $this->assertSame([], $extractionResult->classNodes);
        $this->assertSame([], $extractionResult->fileAnalyses);
    }

    public function testExtractReturnsClassNodesFromPhpFile(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class Foo
{
}
PHP);

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $analysisNodeExtractor  = new AnalysisNodeExtractor($namespaceLayerResolver);

        $extractionResult = $analysisNodeExtractor->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertInstanceOf(ClassNode::class, $extractionResult->classNodes[0]);
        $this->assertSame('App\\Domain\\Foo', $extractionResult->classNodes[0]->className);
    }

    public function testExtractRecordsKeywordConstantSpellingsInFileAnalysis(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, "<?php\n\nreturn TRUE ? \\NULL : false;\n");

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver))->extract([$file]);

        $this->assertSame(
            [[3, 'TRUE'], [3, '\\NULL']],
            $extractionResult->fileAnalyses[$file]->nonCanonicalKeywordConstants
        );
        $this->assertTrue($extractionResult->fileAnalyses[$file]->hasSideEffects);
    }

    public function testExtractRecordsLargeNumericLiteralsInFileAnalysis(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, "<?php\n\nreturn 10000 + 10_000 + 1e10;\n");

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver))->extract([$file]);

        $this->assertSame(
            [[3, '10000', 10000], [3, '10_000', 10000], [3, '1e10', 10000000000.0]],
            $extractionResult->fileAnalyses[$file]->largeNumericLiterals,
        );
    }

    public function testExtractRecordsAttributesWithEmptyParenthesesInFileAnalysis(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, "<?php\n\n#[Foo(), Bar]\nfunction run(): void\n{\n}\n");

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver))->extract([$file]);

        $this->assertSame([[3, 'Foo']], $extractionResult->fileAnalyses[$file]->attributesWithEmptyParentheses);
    }

    public function testExtractSkipsFilesWithParseErrors(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Invalid.php';

        file_put_contents($file, '<?php this is not valid php !!!!!');

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $analysisNodeExtractor  = new AnalysisNodeExtractor($namespaceLayerResolver);

        $extractionResult = $analysisNodeExtractor->extract([$file]);

        $this->assertSame([], $extractionResult->classNodes);
    }

    public function testExtractSkipsFilesWithEmptyAst(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Empty.php';

        file_put_contents($file, '<?php');

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $analysisNodeExtractor  = new AnalysisNodeExtractor($namespaceLayerResolver);

        $extractionResult = $analysisNodeExtractor->extract([$file]);

        $this->assertSame([], $extractionResult->classNodes);
    }

    public function testExtractReturnsFactsFromTheSameParse(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, '<?php final class Foo {} echo "side effect";');

        $namespaceLayerResolver = new NamespaceLayerResolver(['Source' => ''], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver))
            ->extract([$file]);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertArrayHasKey($file, $extractionResult->fileAnalyses);
        $this->assertTrue($extractionResult->fileAnalyses[$file]->declaresSymbols);
        $this->assertTrue($extractionResult->fileAnalyses[$file]->hasSideEffects);
    }

    public function testExtractAnalysesTheNameResolvedAstOfItsOwnTraversal(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Service.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

use function Vendor\define;

final class Service
{
    public function run(): void
    {
        define('BAR', TRUE);
    }
}

define('FOO', 'bar');
PHP);

        $fileAnalysisProvider   = new FileAnalysisProvider();
        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver, $fileAnalysisProvider))
            ->extract([$file]);

        // The imported define() resolves to Vendor\define, so it is a side effect
        // rather than a constant declaration for the file analysis ...
        $fileAnalysis = $extractionResult->fileAnalyses[$file];

        $this->assertTrue($fileAnalysis->declaresSymbols);
        $this->assertTrue($fileAnalysis->hasSideEffects);
        $this->assertSame(15, $fileAnalysis->sideEffectLine);

        // ... and the collector resolved it the same way on the same AST.
        $this->assertSame('App\\Domain\\Service', $extractionResult->classNodes[0]->className);
        $this->assertContains('Vendor\\define', $extractionResult->classNodes[0]->functionCalls);

        // Token-dependent facts were recorded from the parse behind the replaced AST.
        $this->assertSame([[11, 'TRUE']], $fileAnalysis->nonCanonicalKeywordConstants);

        // The provider dropped the file once analysed.
        $this->assertNull($fileAnalysisProvider->ast($file));
        $this->assertSame($fileAnalysis, $fileAnalysisProvider->analyse($file));
    }

    public function testExtractResolvesLocalFunctionsForTheFileAnalysisFromItsOwnTraversal(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/functions.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

function define(string $name, mixed $value): void
{
}

define('FOO', 'bar');
PHP);

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver))->extract([$file]);

        // The unqualified call resolves to the local App\Domain\define(), not the
        // built-in, so it is a side effect and the file only declares that function.
        $fileAnalysis = $extractionResult->fileAnalyses[$file];

        $this->assertTrue($fileAnalysis->declaresSymbols);
        $this->assertTrue($fileAnalysis->hasSideEffects);
        $this->assertSame(9, $fileAnalysis->sideEffectLine);

        // The function names the collector handed over match what a standalone
        // provider gathers from the AST itself.
        $this->assertEquals($fileAnalysis, (new FileAnalysisProvider())->analyse($file));
    }

    public function testExtractSkipsFileAnalysisWhenItIsNotRequested(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Foo.php';

        file_put_contents($file, '<?php final class Foo {}');

        $namespaceLayerResolver = new NamespaceLayerResolver(['Source' => ''], $dir);
        $extractionResult       = (new AnalysisNodeExtractor($namespaceLayerResolver))
            ->extract([$file], withFileAnalysis: false);

        $this->assertCount(1, $extractionResult->classNodes);
        $this->assertSame([], $extractionResult->fileAnalyses);
    }

    public function testSignatureCacheTransitionsBetweenCollectionEnabledAndDisabled(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-extractor-cache');
        $file     = $dir . '/Foo.php';

        file_put_contents($file, <<<'PHP'
<?php

final class Foo
{
    public function run(Bar $bar): void
    {
    }
}
PHP);

        $analysisNodeExtractor = new AnalysisNodeExtractor(
            new NamespaceLayerResolver(['Source' => ''], $dir),
            analysisResultCache: new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            analysisNodeCacheNamespace: 'config',
        );
        $extract               = static function (bool $withSignatures) use ($analysisNodeExtractor, $file): array {
            $totals          = [];
            $progressHandler = new class ($totals) implements ProgressHandlerInterface {
                /** @param list<int> $totals */
                public function __construct(
                    private array &$totals
                ) {
                }

                public function start(int $total): void
                {
                    $this->totals[] = $total;
                }

                public function advance(string $file): void
                {
                }

                public function finish(): void
                {
                }
            };

            $extractionResult = $analysisNodeExtractor->extract([$file], $progressHandler, false, $withSignatures);

            return [$totals[0], count($extractionResult->classNodes[0]->signatures)];
        };

        // [files parsed, signatures seen]
        $this->assertSame([1, 0], $extract(false));
        $this->assertSame([0, 0], $extract(false));
        $this->assertSame([1, 1], $extract(true));
        $this->assertSame([0, 1], $extract(true));
        $this->assertSame([0, 0], $extract(false));
    }

    public function testFileReferenceCacheTransitionsBetweenCollectionEnabledAndDisabled(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-extractor-cache');
        $file     = $dir . '/bootstrap.php';

        file_put_contents($file, <<<'PHP'
<?php

new \App\Kernel();
PHP);

        $analysisNodeExtractor = new AnalysisNodeExtractor(
            new NamespaceLayerResolver(['Source' => ''], $dir),
            analysisResultCache: new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            analysisNodeCacheNamespace: 'config',
        );
        $extract               = static function (bool $withFileReferences) use ($analysisNodeExtractor, $file): array {
            $extractionResult = $analysisNodeExtractor->extract(
                [$file],
                withFileAnalysis: false,
                withFileReferences: $withFileReferences,
            );

            return [array_keys($extractionResult->references), array_keys($extractionResult->instantiations)];
        };
        $isCached              = static fn (bool $withFileReferences): bool
            => (new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir))
                ->loadAnalysisNodes($file, 'config', withFileReferences: $withFileReferences) !== null;

        // Not collected: a run that needs them must extract again.
        $this->assertSame([[], []], $extract(false));
        $this->assertTrue($isCached(false));
        $this->assertFalse($isCached(true));

        // Collected: reused whether or not the run needs them.
        $this->assertSame([['App\Kernel'], ['App\Kernel']], $extract(true));
        $this->assertTrue($isCached(true));
        $this->assertSame([['App\Kernel'], ['App\Kernel']], $extract(true));
        $this->assertSame([[], []], $extract(false));
    }

    public function testExtractKeepsReferencesSharedByParsedAndCachedFilesOnce(): void
    {
        $dir           = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $cacheDir      = $this->makeTemporaryDirectory('structarmed-extractor-cache');
        $emptyFile     = $dir . '/Plain.php';
        $referenceFile = $dir . '/reference.php';
        $newFile       = $dir . '/bootstrap.php';

        file_put_contents($emptyFile, <<<'PHP'
<?php

namespace App;

final class Plain
{
}
PHP);
        file_put_contents($referenceFile, <<<'PHP'
<?php

echo \App\Plain::class;
PHP);
        file_put_contents($newFile, <<<'PHP'
<?php

new \App\Plain();
PHP);

        $files                 = [$emptyFile, $referenceFile, $newFile];
        $analysisNodeExtractor = new AnalysisNodeExtractor(
            new NamespaceLayerResolver(['Source' => ''], $dir),
            analysisResultCache: new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            analysisNodeCacheNamespace: 'config',
        );
        $extract               = static function (bool $withReferences) use ($analysisNodeExtractor, $files): array {
            $extractionResult = $analysisNodeExtractor->extract(
                $files,
                withFileAnalysis: false,
                withFileReferences: $withReferences,
            );

            return [$extractionResult->references, $extractionResult->instantiations];
        };
        $expected              = [
            ['App\Plain' => true],
            ['App\Plain' => true],
        ];

        // Parsed: a name two files share is kept once.
        $this->assertSame($expected, $extract(true));

        // The cache still holds the full list of each file.
        foreach ([$emptyFile, $referenceFile, $newFile] as $file) {
            $cached = (new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir))
                ->loadAnalysisNodes($file, 'config');

            $this->assertIsArray($cached);
            $this->assertSame($file === $emptyFile ? [] : ['App\Plain'], $cached['fileReferences']);
            $this->assertSame($file === $newFile ? ['App\Plain'] : [], $cached['fileInstantiations']);
        }

        // Hydrated from the cache, not requested: nothing comes back, whatever the cache holds.
        $this->assertSame([[], []], $extract(false));

        // Hydrated from the cache, requested: the same as the parsed run.
        $this->assertSame($expected, $extract(true));
    }

    public function testExtractAdvancesProgressHandler(): void
    {
        $dir  = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $file = $dir . '/Bar.php';

        file_put_contents($file, <<<'PHP'
<?php

namespace App\Domain;

final class Bar
{
}
PHP);

        $namespaceLayerResolver = new NamespaceLayerResolver(['Domain' => 'App\\Domain'], $dir);
        $analysisNodeExtractor  = new AnalysisNodeExtractor($namespaceLayerResolver);

        $advanced = [];

        $progressHandler = new class ($advanced) implements ProgressHandlerInterface {
            /** @param list<string> $advanced */
            public function __construct(
                private array &$advanced
            ) {
            }

            public function advance(string $file): void
            {
                $this->advanced[] = $file;
            }

            public function start(int $total): void
            {
            }

            public function finish(): void
            {
            }
        };

        $analysisNodeExtractor->extract([$file], $progressHandler);

        $this->assertCount(1, $advanced);
        $this->assertSame($file, $advanced[0]);
    }

    public function testExtractHydratesCachedFilesAndStartsProgressWithFilesNeedingParse(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-extractor-cache');
        $fooFile  = $dir . '/Foo.php';
        $barFile  = $dir . '/Bar.php';

        file_put_contents($fooFile, '<?php namespace App; final class Foo {}');
        file_put_contents($barFile, '<?php namespace App; final class Bar {}');

        $extractor = static fn (): AnalysisNodeExtractor => new AnalysisNodeExtractor(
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

        $this->assertSame(1, $progress->total);
        $this->assertSame([$fooFile], $progress->files);
        $this->assertCount(2, $extractionResult->classNodes);
        // Cached nodes first, then the freshly parsed ones.
        $this->assertStringEndsWith('\\Bar', $extractionResult->classNodes[0]->className);
        $this->assertStringEndsWith('\\Foo', $extractionResult->classNodes[1]->className);
        $this->assertCount(1, $extractionResult->classNodes[1]->methods);
    }

    public function testExtractReturnsCachedNodesAndStartsProgressWithZeroOnFullCacheHit(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-extractor-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-extractor-cache');
        $fooFile  = $dir . '/Foo.php';
        $barFile  = $dir . '/Bar.php';

        file_put_contents($fooFile, <<<'PHP'
<?php

namespace App;

final class Foo
{
    public function bar(): Bar
    {
        return new Bar();
    }
}
PHP);
        file_put_contents($barFile, <<<'PHP'
<?php

namespace App;

final class Bar
{
}
PHP);

        $extractor = static fn (): AnalysisNodeExtractor => new AnalysisNodeExtractor(
            analysisResultCache: new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            analysisNodeCacheNamespace: 'config',
        );

        $parsedResult = $extractor()->extract([$fooFile, $barFile]);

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

        $cachedResult = $extractor()->extract([$fooFile, $barFile], $progress);

        $this->assertSame(0, $progress->total);
        $this->assertSame([], $progress->files);
        $this->assertEquals($parsedResult->classNodes, $cachedResult->classNodes);
        $this->assertSame(array_keys($parsedResult->fileAnalyses), array_keys($cachedResult->fileAnalyses));
    }
}
