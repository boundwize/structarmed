<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Parallel;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Analyser\Parallel\AnalysisNodeWorker;
use Boundwize\StructArmed\Analyser\Parallel\WorkerFailedException;
use Boundwize\StructArmed\Analyser\Parallel\WorkerProgressHandler;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_fill_keys;
use function array_keys;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function unserialize;

#[CoversClass(AnalysisNodeWorker::class)]
#[CoversClass(WorkerProgressHandler::class)]
#[CoversClass(WorkerFailedException::class)]
final class AnalysisNodeWorkerTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const RESULT_KEYS = [
        'nodes',
        'fileAnalyses',
        'anonymousClassNodes',
        'fileReferences',
        'fileInstantiations',
        'functionNodes',
        'anonymousFunctionNodes',
        'error',
    ];

    public function testRunWithValidPayloadReturnsZeroAndWritesNodes(): void
    {
        $dir     = $this->makeTemporaryDirectory('structarmed-worker-test');
        $srcFile = $dir . '/Foo.php';

        file_put_contents($srcFile, <<<'PHP'
<?php

namespace App\Domain;

final class Foo
{
}
PHP);

        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');

        $exitCode = AnalysisNodeWorker::run([
            'basePath'      => $dir,
            'layers'        => ['Domain' => 'App\\Domain'],
            'layerPatterns' => [],
            'files'         => [$srcFile],
        ], $outputFile, $this->silentStream());

        $this->assertSame(0, $exitCode);

        $result = unserialize((string) file_get_contents($outputFile));

        $this->assertIsArray($result);
        $this->assertArrayHasKey('nodes', $result);
        $this->assertArrayHasKey('error', $result);
        $this->assertNull($result['error']);
        $this->assertIsArray($result['nodes']);
    }

    public function testRunStoresAnalysisNodesInSuppliedCache(): void
    {
        $dir      = $this->makeTemporaryDirectory('structarmed-worker-test');
        $cacheDir = $this->makeTemporaryDirectory('structarmed-worker-cache');
        $srcFile  = $dir . '/Foo.php';

        file_put_contents($srcFile, <<<'PHP'
<?php

namespace App\Domain;

final class Foo
{
}
PHP);

        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');

        $this->assertSame(0, AnalysisNodeWorker::run([
            'basePath'       => $dir,
            'layers'         => ['Domain' => 'App\\Domain'],
            'layerPatterns'  => [],
            'files'          => [$srcFile],
            'cache'          => new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir),
            'cacheNamespace' => 'namespace',
        ], $outputFile, $this->silentStream()));

        $cached = (new AnalysisResultCache($dir, new FileHashProvider(), $cacheDir))
            ->loadAnalysisNodes($srcFile, 'namespace', true);

        $this->assertNotNull($cached);
        $this->assertCount(1, $cached['classNodes']);
        $this->assertSame('App\\Domain\\Foo', $cached['classNodes'][0]->className);
    }

    public function testRunCollectsSignaturesOnlyWhenThePayloadAsksForThem(): void
    {
        $dir     = $this->makeTemporaryDirectory('structarmed-worker-test');
        $srcFile = $dir . '/Foo.php';

        file_put_contents($srcFile, <<<'PHP'
<?php

final class Foo
{
    public function run(Bar $bar): void
    {
    }
}
PHP);

        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');
        $payload    = ['basePath' => $dir, 'layers' => [], 'layerPatterns' => [], 'files' => [$srcFile]];

        foreach ([[[], 0], [['withSignatures' => true], 1]] as [$option, $signatureCount]) {
            $this->assertSame(0, AnalysisNodeWorker::run($payload + $option, $outputFile, $this->silentStream()));

            $result = unserialize((string) file_get_contents($outputFile));

            $this->assertIsArray($result);
            $this->assertIsArray($result['nodes']);
            $this->assertInstanceOf(ClassNode::class, $result['nodes'][0]);
            $this->assertCount($signatureCount, $result['nodes'][0]->signatures);
        }
    }

    public function testRunCollectsDocblockDependenciesOnlyWhenThePayloadAsksForThem(): void
    {
        $dir     = $this->makeTemporaryDirectory('structarmed-worker-test');
        $srcFile = $dir . '/Foo.php';

        file_put_contents($srcFile, <<<'PHP'
<?php

final class Foo
{
    /** @return list<\Acme\Entity\User> */
    public function run(): array
    {
        return [];
    }
}
PHP);

        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');
        $payload    = ['basePath' => $dir, 'layers' => [], 'layerPatterns' => [], 'files' => [$srcFile]];
        $options    = [
            [[], []],
            [['withDocblockDependencies' => false], []],
            [['withDocblockDependencies' => true], ['Acme\Entity\User']],
        ];

        foreach ($options as [$option, $dependencies]) {
            $this->assertSame(0, AnalysisNodeWorker::run($payload + $option, $outputFile, $this->silentStream()));

            $result = unserialize((string) file_get_contents($outputFile));

            $this->assertIsArray($result);
            $this->assertIsArray($result['nodes']);
            $this->assertInstanceOf(ClassNode::class, $result['nodes'][0]);
            $this->assertSame($dependencies, $result['nodes'][0]->dependencies);
        }
    }

    /**
     * @param array<string, bool> $payloadFlags
     */
    #[DataProvider('anonymousNodeFlagProvider')]
    public function testRunReturnsAnonymousNodesOnlyWhenThePayloadKeepsThem(
        array $payloadFlags,
        int $expectedAnonymousClassNodes,
        int $expectedAnonymousFunctionNodes,
    ): void {
        $dir     = $this->makeTemporaryDirectory('structarmed-worker-test');
        $srcFile = $dir . '/Foo.php';

        file_put_contents($srcFile, <<<'PHP'
<?php

namespace App\Domain;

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

$closure = function (): void {
};

PHP);

        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');

        $exitCode = AnalysisNodeWorker::run([
            'basePath'      => $dir,
            'layers'        => ['Domain' => 'App\\Domain'],
            'layerPatterns' => [],
            'files'         => [$srcFile],
            ...$payloadFlags,
        ], $outputFile, $this->silentStream());

        $this->assertSame(0, $exitCode);

        $result = unserialize((string) file_get_contents($outputFile));

        $this->assertIsArray($result);
        $this->assertSame(self::RESULT_KEYS, array_keys($result));
        $this->assertNull($result['error']);

        // Named classes and functions are returned whatever the flags say.
        $this->assertIsArray($result['nodes']);
        $this->assertCount(1, $result['nodes']);
        $this->assertInstanceOf(ClassNode::class, $result['nodes'][0]);
        $this->assertSame('App\Domain\Foo', $result['nodes'][0]->className);
        $this->assertIsArray($result['functionNodes']);
        $this->assertCount(1, $result['functionNodes']);
        $this->assertInstanceOf(FunctionNode::class, $result['functionNodes'][0]);
        $this->assertSame('App\Domain\helper', $result['functionNodes'][0]->functionName);

        $this->assertIsArray($result['anonymousClassNodes']);
        $this->assertCount($expectedAnonymousClassNodes, $result['anonymousClassNodes']);
        $this->assertIsArray($result['anonymousFunctionNodes']);
        $this->assertCount($expectedAnonymousFunctionNodes, $result['anonymousFunctionNodes']);
    }

    /**
     * @return iterable<string, array{array<string, bool>, int, int}>
     */
    public static function anonymousNodeFlagProvider(): iterable
    {
        yield 'flags missing' => [[], 1, 2];
        yield 'both kept' => [['withAnonymousClasses' => true, 'withAnonymousFunctions' => true], 1, 2];
        yield 'both left out' => [['withAnonymousClasses' => false, 'withAnonymousFunctions' => false], 0, 0];
        yield 'classes left out' => [['withAnonymousClasses' => false, 'withAnonymousFunctions' => true], 0, 2];
        yield 'functions left out' => [['withAnonymousClasses' => true, 'withAnonymousFunctions' => false], 1, 0];
        yield 'only classes flag, left out' => [['withAnonymousClasses' => false], 0, 2];
        yield 'only functions flag, left out' => [['withAnonymousFunctions' => false], 1, 0];
    }

    public function testRunWithInvalidPayloadReturnsOneAndWritesError(): void
    {
        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');

        $exitCode = AnalysisNodeWorker::run('not-an-array', $outputFile, $this->silentStream());

        $this->assertSame(1, $exitCode);

        $result = unserialize((string) file_get_contents($outputFile));

        $this->assertIsArray($result);
        $this->assertSame(self::RESULT_KEYS, array_keys($result));
        $this->assertSame(WorkerFailedException::class . ': Invalid worker payload.', $result['error']);

        unset($result['error']);

        $this->assertSame(array_fill_keys(array_keys($result), []), $result);
    }

    public function testWorkerFailedExceptionExtendsRuntimeException(): void
    {
        $workerFailedException = new WorkerFailedException('test error');

        $this->assertInstanceOf(RuntimeException::class, $workerFailedException);
        $this->assertSame('test error', $workerFailedException->getMessage());
    }

    public function testRunWithLayerPatternsUsesClassNameRegexResolver(): void
    {
        $dir     = $this->makeTemporaryDirectory('structarmed-worker-test');
        $srcFile = $dir . '/FooService.php';

        file_put_contents($srcFile, <<<'PHP'
<?php

namespace App\Domain;

final class FooService
{
}
PHP);

        $outputFile = $this->makeTemporaryFile('structarmed-worker-output');

        $exitCode = AnalysisNodeWorker::run([
            'basePath'      => $dir,
            'layers'        => ['Domain' => 'App\\Domain'],
            'layerPatterns' => ['Domain' => ['pattern' => '/Service$/', 'excludePattern' => null]],
            'files'         => [$srcFile],
        ], $outputFile, $this->silentStream());

        $this->assertSame(0, $exitCode);

        $result = unserialize((string) file_get_contents($outputFile));

        $this->assertIsArray($result);
        $this->assertNull($result['error']);
        $this->assertIsArray($result['nodes']);
        $this->assertCount(1, $result['nodes']);
    }

    /** @return resource */
    private function silentStream(): mixed
    {
        $stream = fopen('php://memory', 'w');
        $this->assertNotFalse($stream);

        return $stream;
    }
}
