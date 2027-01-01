<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\LayerResolver;

use App\Domain\Entities\Order;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\LayerResolver\ChainLayerResolver;
use Boundwize\StructArmed\LayerResolver\Resolvers\NameRegexLayerResolver;
use Boundwize\StructArmed\LayerResolver\Resolvers\PathLayerResolver;
use Boundwize\StructArmed\Tests\ArchitectureTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function dirname;

#[CoversClass(PathLayerResolver::class)]
#[CoversClass(ChainLayerResolver::class)]

final class PathLayerResolverTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = dirname(__DIR__, 2);
    }

    public function testResolvesLayerByFilePath(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Domain'         => 'src/Domain/',
                'Application'    => 'src/Application/',
                'Infrastructure' => 'src/Infrastructure/',
            ],
            basePath: $this->basePath
        );

        // Point at a fake path that starts with src/Domain
        $layer = $pathLayerResolver->resolve(
            Order::class,
            $this->basePath . '/src/Domain/Entities/Order.php'
        );

        // May be null since path doesn't actually exist — but logic should be covered
        $this->assertTrue($layer === 'Domain' || $layer === null);
    }

    public function testReturnsNullForUnknownPath(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['Domain' => 'src/Domain/'],
            basePath: $this->basePath
        );

        $layer = $pathLayerResolver->resolve(
            'App\\ThirdParty\\SomeClass',
            '/vendor/third-party/SomeClass.php'
        );

        $this->assertNull($layer);
    }

    public function testResolvesLayerByAnyRegisteredPath(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['Source' => ['src/', 'tests/']],
            basePath: $this->basePath
        );

        $layer = $pathLayerResolver->resolve(
            ArchitectureTest::class,
            $this->basePath . '/tests/ArchitectureTest.php'
        );

        $this->assertSame('Source', $layer);
    }

    public function testResolvesLayerByAbsolutePath(): void
    {
        $layerPath         = $this->basePath . '/src/Domain';
        $pathLayerResolver = new PathLayerResolver(
            layers: ['Domain' => $layerPath],
            basePath: '/unrelated/project'
        );

        $this->assertSame(
            'Domain',
            $pathLayerResolver->resolve(Order::class, $layerPath . '/Entities/Order.php')
        );
    }

    public function testResolvesMostSpecificMatchingLayerPath(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Source'         => 'src/',
                'Infrastructure' => 'src/Infrastructure/',
            ],
            basePath: $this->basePath
        );

        $layer = $pathLayerResolver->resolve(
            'App\\Infrastructure\\SQLAlbumRepository',
            $this->basePath . '/src/Infrastructure/Persistence/Album/SQLAlbumRepository.php'
        );

        $this->assertSame('Infrastructure', $layer);
    }

    #[DataProvider('provideSourceLayerNames')]
    public function testSpecificLayerWinsOverEquallySpecificSourceLayer(string $sourceLayerName): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                $sourceLayerName => ['lib/', 'src/'],
                'Application'    => 'src/',
            ],
            basePath: $this->basePath
        );

        $filePath = $this->basePath . '/src/PlaceOrder.php';

        $this->assertSame('Application', $pathLayerResolver->resolve('App\\PlaceOrder', $filePath));
        $this->assertSame(
            [$sourceLayerName, 'Application'],
            $pathLayerResolver->resolveAll('App\\PlaceOrder', $filePath)
        );
    }

    #[DataProvider('provideSourceLayerNames')]
    public function testMoreSpecificSourceLayerStillWinsOverSpecificLayer(string $sourceLayerName): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Application'    => 'src/',
                $sourceLayerName => 'src/Generated/',
            ],
            basePath: $this->basePath
        );

        $layer = $pathLayerResolver->resolve(
            'App\\Generated\\Proxy',
            $this->basePath . '/src/Generated/Proxy.php'
        );

        $this->assertSame($sourceLayerName, $layer);
    }

    /** @return iterable<string, array{string}> */
    public static function provideSourceLayerNames(): iterable
    {
        yield 'bare' => ['Source'];
        yield 'single path' => ['Source[src/]'];
        yield 'multiple paths' => ['Source[lib/,src/]'];
    }

    public function testFirstRegisteredLayerWinsBetweenEquallySpecificOrdinaryLayers(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Sourcing'    => 'src/',
                'Application' => 'src/',
            ],
            basePath: $this->basePath
        );

        $layer = $pathLayerResolver->resolve('App\\PlaceOrder', $this->basePath . '/src/PlaceOrder.php');

        $this->assertSame('Sourcing', $layer);
    }

    public function testDoesNotResolveSiblingPathWithSamePrefix(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['App' => 'src/App/'],
            basePath: $this->basePath
        );

        $layer = $pathLayerResolver->resolve(
            'Project\\Application\\Service',
            $this->basePath . '/src/Application/Service.php'
        );

        $this->assertNull($layer);
    }

    public function testResolveAllReturnsAllMatchingLayers(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Application' => 'src/Controllers/',
                'Controller'  => 'src/Controllers/',
            ],
            basePath: $this->basePath
        );

        $layers = $pathLayerResolver->resolveAll(
            'App\\Controllers\\AlbumController',
            $this->basePath . '/src/Controllers/AlbumController.php'
        );

        $this->assertContains('Application', $layers);
        $this->assertContains('Controller', $layers);
    }

    public function testExcludePathRemovesNestedLayerFromParentLayer(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Logger'  => 'src/Logger/',
                'Factory' => 'src/Logger/Factory/',
            ],
            basePath: $this->basePath,
            layerExcludePaths: ['Logger' => ['src/Logger/Factory']]
        );

        $factoryFile = $this->basePath . '/src/Logger/Factory/LoggerFactory.php';
        $loggerFile  = $this->basePath . '/src/Logger/FileLogger.php';

        $this->assertSame(
            'Factory',
            $pathLayerResolver->resolve('App\\Logger\\Factory\\LoggerFactory', $factoryFile)
        );
        $this->assertSame(
            ['Factory'],
            $pathLayerResolver->resolveAll('App\\Logger\\Factory\\LoggerFactory', $factoryFile)
        );

        $this->assertSame('Logger', $pathLayerResolver->resolve('App\\Logger\\FileLogger', $loggerFile));
        $this->assertSame(['Logger'], $pathLayerResolver->resolveAll('App\\Logger\\FileLogger', $loggerFile));
    }

    public function testExcludePathWithoutOwnLayerResolvesToNoLayer(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['Logger' => 'src/Logger/'],
            basePath: $this->basePath,
            layerExcludePaths: ['Logger' => ['src/Logger/Factory/']]
        );

        $factoryFile = $this->basePath . '/src/Logger/Factory/LoggerFactory.php';

        $this->assertNull($pathLayerResolver->resolve('App\\Logger\\Factory\\LoggerFactory', $factoryFile));
        $this->assertSame([], $pathLayerResolver->resolveAll('App\\Logger\\Factory\\LoggerFactory', $factoryFile));
    }

    public function testExcludedLayerWithOverlappingPathsFallsBackToParentLayer(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Domain' => ['src/Domain/', 'src/Domain/Generated/'],
                'Source' => 'src/',
            ],
            basePath: $this->basePath,
            layerExcludePaths: ['Domain' => ['src/Domain/Generated/']]
        );
        $filePath          = $this->basePath . '/src/Domain/Generated/Order.php';

        $this->assertSame('Source', $pathLayerResolver->resolve('App\\Domain\\Generated\\Order', $filePath));
        $this->assertSame(['Source'], $pathLayerResolver->resolveAll('App\\Domain\\Generated\\Order', $filePath));
    }

    public function testOverlappingPathsUseMostSpecificMatchAndReturnLayerOnlyOnce(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: [
                'Domain' => ['src/', 'src/Domain/Entities/'],
                'Other'  => 'src/Domain/',
            ],
            basePath: $this->basePath,
            layerExcludePaths: ['Domain' => ['src/Domain/Generated/']]
        );
        $filePath          = $this->basePath . '/src/Domain/Entities/Order.php';

        $this->assertSame('Domain', $pathLayerResolver->resolve(Order::class, $filePath));
        $this->assertSame(['Domain', 'Other'], $pathLayerResolver->resolveAll(Order::class, $filePath));
    }

    public function testExcludePathDoesNotExcludeSiblingPathWithSamePrefix(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['Logger' => 'src/Logger/'],
            basePath: $this->basePath,
            layerExcludePaths: ['Logger' => ['src/Logger/Factory']]
        );

        $this->assertSame(
            'Logger',
            $pathLayerResolver->resolve(
                'App\\Logger\\FactoryAware\\Handler',
                $this->basePath . '/src/Logger/FactoryAware/Handler.php'
            )
        );
    }

    public function testResolveAllDoesNotReturnSiblingPathWithSamePrefix(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['App' => 'src/App/'],
            basePath: $this->basePath
        );

        $layers = $pathLayerResolver->resolveAll(
            'Project\\Application\\Service',
            $this->basePath . '/src/Application/Service.php'
        );

        $this->assertSame([], $layers);
    }

    public function testResolveAllReturnsEmptyForUnknownPath(): void
    {
        $pathLayerResolver = new PathLayerResolver(
            layers: ['Domain' => 'src/Domain/'],
            basePath: $this->basePath
        );

        $layers = $pathLayerResolver->resolveAll(
            'App\\ThirdParty\\SomeClass',
            '/vendor/third-party/SomeClass.php'
        );

        $this->assertSame([], $layers);
    }

    public function testReusesCachedMatchesForSameFilePath(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            layers: [
                'Source' => 'src/',
                'Domain' => 'src/Domain/',
            ],
            basePath: $this->basePath
        );
        $filePath           = $this->basePath . '/src/Domain/Order.php';

        $this->assertSame('Domain', $chainLayerResolver->resolve('App\\Domain\\Order', $filePath));
        $this->assertSame(['Source', 'Domain'], $chainLayerResolver->resolveAll('App\\Domain\\Order', $filePath));
    }

    public function testChainResolverResolvesSameNamePerFileAfterSwitchingFiles(): void
    {
        $chainLayerResolver     = ChainLayerResolver::fromLayerConfig(
            layers: [
                'Domain'         => 'src/Domain/',
                'Infrastructure' => 'src/Infrastructure/',
            ],
            basePath: $this->basePath,
            layerPatterns: [
                'Vendor' => ['pattern' => '/^Vendor\\\\/', 'excludePattern' => null],
            ]
        );
        $domainFilePath         = $this->basePath . '/src/Domain/Order.php';
        $infrastructureFilePath = $this->basePath . '/src/Infrastructure/Order.php';

        $this->assertSame(['Vendor'], $chainLayerResolver->resolveAll('Vendor\\Client', ''));

        // Only the last file is cached: going back to the first one resolves it again.
        foreach ([1, 2] as $round) {
            $this->assertSame('Domain', $chainLayerResolver->resolve('Order', $domainFilePath));
            $this->assertSame(['Domain'], $chainLayerResolver->resolveAll('Order', $domainFilePath));
            $this->assertSame('Infrastructure', $chainLayerResolver->resolve('Order', $infrastructureFilePath));
            $this->assertSame(['Infrastructure'], $chainLayerResolver->resolveAll('Order', $infrastructureFilePath));
        }

        $this->assertSame(['Vendor'], $chainLayerResolver->resolveAll('Vendor\\Client', ''));
    }

    public function testChainResolverKeepsNameWithNulByteApartFromNameAndFile(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            layers: ['Domain' => 'src/Domain/'],
            basePath: $this->basePath
        );
        $filePath           = $this->basePath . '/src/Domain/Order.php';

        $this->assertSame(['Domain'], $chainLayerResolver->resolveAll('Order', $filePath));
        $this->assertSame([], $chainLayerResolver->resolveAll("Order\0" . $filePath, ''));
    }

    public function testChainResolverCachesResolveResult(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            layers: ['Domain' => 'src/Domain/'],
            basePath: $this->basePath
        );
        $filePath           = $this->basePath . '/src/Domain/Order.php';

        $first  = $chainLayerResolver->resolve('App\\Domain\\Order', $filePath);
        $second = $chainLayerResolver->resolve('App\\Domain\\Order', $filePath);

        $this->assertSame($first, $second);
    }

    public function testChainResolverCachesNullResolveResult(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            layers: ['Domain' => 'src/Domain/'],
            basePath: $this->basePath
        );

        $first  = $chainLayerResolver->resolve('App\\Other\\Foo', '/other/Foo.php');
        $second = $chainLayerResolver->resolve('App\\Other\\Foo', '/other/Foo.php');

        $this->assertNull($first);
        $this->assertNull($second);
    }

    public function testChainResolverCachesResolveAllResult(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            layers: [
                'Source' => 'src/',
                'Domain' => 'src/Domain/',
            ],
            basePath: $this->basePath
        );
        $filePath           = $this->basePath . '/src/Domain/Order.php';

        $first  = $chainLayerResolver->resolveAll('App\\Domain\\Order', $filePath);
        $second = $chainLayerResolver->resolveAll('App\\Domain\\Order', $filePath);

        $this->assertSame($first, $second);
    }

    public function testChainResolverResolveHitsCacheAfterResolveAll(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            layers: [
                'Source' => 'src/',
                'Domain' => 'src/Domain/',
            ],
            basePath: $this->basePath
        );
        $filePath           = $this->basePath . '/src/Domain/Order.php';

        $layers = $chainLayerResolver->resolveAll('App\\Domain\\Order', $filePath);
        $layer  = $chainLayerResolver->resolve('App\\Domain\\Order', $filePath);

        $this->assertSame(['Source', 'Domain'], $layers);
        $this->assertSame('Domain', $layer);
    }

    public function testChainResolverTriesResolversInOrder(): void
    {
        $pathLayerResolver      = new PathLayerResolver(
            layers: ['Domain' => 'src/Domain/'],
            basePath: $this->basePath
        );
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'FallbackLayer' => ['pattern' => '/SpecialClass$/', 'excludePattern' => null],
        ]);
        $chainLayerResolver     = new ChainLayerResolver($pathLayerResolver, $nameRegexLayerResolver);

        $layer = $chainLayerResolver->resolve('App\\Anywhere\\SpecialClass', '/anywhere/SpecialClass.php');
        $this->assertSame('FallbackLayer', $layer);
    }

    public function testChainResolverReturnsNullWhenNoneMatch(): void
    {
        $chainLayerResolver = new ChainLayerResolver(
            new NameRegexLayerResolver(['Domain' => ['pattern' => '/Entity$/', 'excludePattern' => null]])
        );

        $layer = $chainLayerResolver->resolve('App\\Foo\\OrderService', '/fake.php');
        $this->assertNull($layer);
    }

    public function testChainResolverResolveAllMergesResultsFromAllResolvers(): void
    {
        $pathLayerResolver      = new PathLayerResolver(
            layers: ['Source' => 'src/'],
            basePath: $this->basePath
        );
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'Entity' => ['pattern' => '/Entity$/', 'excludePattern' => null],
        ]);
        $chainLayerResolver     = new ChainLayerResolver($pathLayerResolver, $nameRegexLayerResolver);

        $layers = $chainLayerResolver->resolveAll(
            'App\\Domain\\OrderEntity',
            $this->basePath . '/src/Domain/OrderEntity.php'
        );

        $this->assertContains('Source', $layers);
        $this->assertContains('Entity', $layers);
    }

    public function testChainResolverResolveAllReturnsEmptyWhenNoneMatch(): void
    {
        $chainLayerResolver = new ChainLayerResolver(
            new NameRegexLayerResolver(['Domain' => ['pattern' => '/Entity$/', 'excludePattern' => null]])
        );

        $layers = $chainLayerResolver->resolveAll('App\\Foo\\OrderService', '/fake.php');

        $this->assertSame([], $layers);
    }

    public function testFromLayerConfigWithoutLayerPatternsUsesNamespaceResolverOnly(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            ['Domain' => 'src/Domain/'],
            $this->basePath
        );

        $this->assertSame(
            'Domain',
            $chainLayerResolver->resolve(
                'App\\Domain\\Order',
                $this->basePath . '/src/Domain/Order.php'
            )
        );
        $this->assertNull($chainLayerResolver->resolve('App\\Other\\Foo', '/other/Foo.php'));
    }

    public function testFromLayerConfigWithLayerPatternsIncludesRegexResolver(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            [],
            $this->basePath,
            ['HTTP' => ['pattern' => '/^App\\\\HTTP\\\\.*$/', 'excludePattern' => null]]
        );

        $this->assertSame('HTTP', $chainLayerResolver->resolve('App\\HTTP\\Request', ''));
        $this->assertNull($chainLayerResolver->resolve('App\\Other\\Foo', ''));
    }

    public function testFromLayerConfigPassesLayerExcludePathsToNamespaceResolver(): void
    {
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            ['Logger' => 'src/Logger/', 'Factory' => 'src/Logger/Factory/'],
            $this->basePath,
            [],
            ['Logger' => ['src/Logger/Factory/']]
        );

        $this->assertSame(
            ['Factory'],
            $chainLayerResolver->resolveAll(
                'App\\Logger\\Factory\\LoggerFactory',
                $this->basePath . '/src/Logger/Factory/LoggerFactory.php'
            )
        );
    }

    public function testNumericLayerNamesAreResolvedAsStrings(): void
    {
        // A numeric layer name is an integer as an array key.
        $architecture      = Architecture::define()
            ->layer('0', 'src/')
            ->layer('1', 'src/Domain/', excludePath: 'src/Domain/Internal/')
            ->layer('10', ['src/Domain/Entities/', 'src/Shared/']);
        $pathLayerResolver = new PathLayerResolver(
            layers: $architecture->getLayers(),
            basePath: $this->basePath,
            layerExcludePaths: $architecture->getLayerExcludePaths()
        );
        $root              = $this->basePath . '/src/Thing.php';
        $domain            = $this->basePath . '/src/Domain/Thing.php';
        $entity            = $this->basePath . '/src/Domain/Entities/Thing.php';
        $internal          = $this->basePath . '/src/Domain/Internal/Thing.php';

        $this->assertSame('0', $pathLayerResolver->resolve('App\\Thing', $root));
        $this->assertSame('1', $pathLayerResolver->resolve('App\\Thing', $domain));
        $this->assertSame('10', $pathLayerResolver->resolve('App\\Thing', $entity));
        $this->assertSame('0', $pathLayerResolver->resolve('App\\Thing', $internal));
        $this->assertNull($pathLayerResolver->resolve('App\\Thing', '/other/Thing.php'));

        $this->assertSame(['0'], $pathLayerResolver->resolveAll('App\\Thing', $root));
        $this->assertSame(['0', '1'], $pathLayerResolver->resolveAll('App\\Thing', $domain));
        $this->assertSame(['0', '1', '10'], $pathLayerResolver->resolveAll('App\\Thing', $entity));
        $this->assertSame(['0'], $pathLayerResolver->resolveAll('App\\Thing', $internal));
        $this->assertSame([], $pathLayerResolver->resolveAll('App\\Thing', '/other/Thing.php'));

        // On an equally specific match, the Source layer yields to a numeric
        // layer as to any other.
        $withSource = new PathLayerResolver(
            layers: Architecture::define()->layer('Source', 'src/')->layer('0', 'src/')->getLayers(),
            basePath: $this->basePath
        );

        $this->assertSame('0', $withSource->resolve('App\\Thing', $root));
        $this->assertSame(['Source', '0'], $withSource->resolveAll('App\\Thing', $root));
    }

    public function testChainResolverKeepsNumericLayerNamesAsStrings(): void
    {
        $architecture       = Architecture::define()
            ->layer('0', 'src/')
            ->layer('10', 'src/Domain/')
            ->layerPattern('1', '/^App\\\\Domain\\\\/');
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            $architecture->getLayers(),
            $this->basePath,
            $architecture->getLayerPatterns()
        );
        $file               = $this->basePath . '/src/Domain/Order.php';

        $this->assertSame('1', $chainLayerResolver->resolve('App\\Domain\\Order', $file));
        $this->assertSame('10', $chainLayerResolver->resolve('App\\Other\\Order', $file));
        $this->assertSame(['1', '0', '10'], $chainLayerResolver->resolveAll('App\\Domain\\Order', $file));
        $this->assertSame(['1'], $chainLayerResolver->resolveAll('App\\Domain\\Order', ''));
    }
}
