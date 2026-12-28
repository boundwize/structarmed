<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\LayerResolver;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\LayerResolver\Resolvers\NameRegexLayerResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NameRegexLayerResolver::class)]
final class NameRegexLayerResolverTest extends TestCase
{
    private function makeResolver(): NameRegexLayerResolver
    {
        return new NameRegexLayerResolver([
            'HTTP'   => ['pattern' => '/^App\\\\HTTP\\\\.*$/', 'excludePattern' => '/(Exception|URI)/'],
            'URI'    => ['pattern' => '/^App\\\\HTTP\\\\URI$/', 'excludePattern' => null],
            'Domain' => ['pattern' => '/^App\\\\Domain\\\\.*$/', 'excludePattern' => null],
        ]);
    }

    public function testResolvesLayerByFullyQualifiedClassName(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        $this->assertSame('Domain', $nameRegexLayerResolver->resolve('App\\Domain\\Order', '/fake.php'));
    }

    public function testResolvesFirstMatchingLayer(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        $this->assertSame('HTTP', $nameRegexLayerResolver->resolve('App\\HTTP\\Request', '/fake.php'));
    }

    public function testResolvesLayerWhenAnyConfiguredPatternMatches(): void
    {
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'Service' => [
                'pattern'        => [
                    '/^App\\\\Service\\\\.*$/',
                    '/^App\\\\Application\\\\.*Service$/',
                ],
                'excludePattern' => null,
            ],
        ]);

        $this->assertSame('Service', $nameRegexLayerResolver->resolve(
            'App\\Application\\CreateOrderService',
            '/fake.php'
        ));
    }

    public function testExcludePatternPreventsMatch(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        // 'URI' is in the HTTP namespace but is excluded from the HTTP layer
        // by the excludePattern '/(Exception|URI)/'.
        // It should instead fall through to the 'URI' layer.
        $this->assertSame('URI', $nameRegexLayerResolver->resolve('App\\HTTP\\URI', '/fake.php'));
    }

    public function testExcludePatternForExceptionClass(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        // Exception classes are excluded from the HTTP layer; since no other
        // pattern matches, the result is null.
        $this->assertNull($nameRegexLayerResolver->resolve('App\\HTTP\\SomeException', '/fake.php'));
    }

    public function testExcludePatternsPreventMatchWhenAnyConfiguredPatternMatches(): void
    {
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'HTTP' => [
                'pattern'        => '/^App\\\\HTTP\\\\.*$/',
                'excludePattern' => [
                    '/Exception$/',
                    '/^App\\\\HTTP\\\\URI$/',
                ],
            ],
            'URI'  => ['pattern' => '/^App\\\\HTTP\\\\URI$/', 'excludePattern' => null],
        ]);

        $this->assertSame('URI', $nameRegexLayerResolver->resolve('App\\HTTP\\URI', '/fake.php'));
        $this->assertNull($nameRegexLayerResolver->resolve('App\\HTTP\\SomeException', '/fake.php'));
    }

    public function testExcludePatternArrayWithNullEntryDoesNotExcludeLayer(): void
    {
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'HTTP' => [
                'pattern'        => '/^App\\\\HTTP\\\\.*$/',
                'excludePattern' => [null],
            ],
        ]);

        $this->assertSame('HTTP', $nameRegexLayerResolver->resolve('App\\HTTP\\Request', '/fake.php'));
        $this->assertSame(['HTTP'], $nameRegexLayerResolver->resolveAll('App\\HTTP\\Request', '/fake.php'));
    }

    public function testReturnsNullForUnregisteredClass(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        $this->assertNull($nameRegexLayerResolver->resolve('Vendor\\ThirdParty\\SomeClass', '/fake.php'));
    }

    public function testResolveAllReturnsAllMatchingLayers(): void
    {
        // Build a resolver where a class can match more than one layer
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'HTTP' => ['pattern' => '/^App\\\\HTTP\\\\.*$/', 'excludePattern' => null],
            'Core' => ['pattern' => '/^App\\\\.*$/', 'excludePattern' => null],
        ]);

        $layers = $nameRegexLayerResolver->resolveAll('App\\HTTP\\Request', '/fake.php');

        $this->assertContains('HTTP', $layers);
        $this->assertContains('Core', $layers);
    }

    public function testResolveAllMatchesLayerWhenAnyConfiguredPatternMatches(): void
    {
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'Service' => [
                'pattern'        => [
                    '/^App\\\\Service\\\\.*$/',
                    '/^App\\\\Application\\\\.*Service$/',
                ],
                'excludePattern' => null,
            ],
            'Core'    => ['pattern' => '/^App\\\\.*$/', 'excludePattern' => null],
        ]);

        $layers = $nameRegexLayerResolver->resolveAll('App\\Application\\CreateOrderService', '/fake.php');

        $this->assertContains('Service', $layers);
        $this->assertContains('Core', $layers);
    }

    public function testResolveAllReturnsEmptyArrayForUnregisteredClass(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        $this->assertSame([], $nameRegexLayerResolver->resolveAll('Vendor\\ThirdParty\\SomeClass', '/fake.php'));
    }

    public function testResolveAllExcludesLayersWhereExcludePatternMatches(): void
    {
        $nameRegexLayerResolver = $this->makeResolver();

        // 'App\HTTP\URI' matches the URI layer but is excluded from HTTP
        $layers = $nameRegexLayerResolver->resolveAll('App\\HTTP\\URI', '/fake.php');

        $this->assertContains('URI', $layers);
        $this->assertNotContains('HTTP', $layers);
    }

    public function testResolveAllExcludesLayersWhereAnyExcludePatternMatches(): void
    {
        $nameRegexLayerResolver = new NameRegexLayerResolver([
            'HTTP' => [
                'pattern'        => '/^App\\\\HTTP\\\\.*$/',
                'excludePattern' => [
                    '/Exception$/',
                    '/^App\\\\HTTP\\\\URI$/',
                ],
            ],
            'URI'  => ['pattern' => '/^App\\\\HTTP\\\\URI$/', 'excludePattern' => null],
        ]);

        $layers = $nameRegexLayerResolver->resolveAll('App\\HTTP\\URI', '/fake.php');

        $this->assertContains('URI', $layers);
        $this->assertNotContains('HTTP', $layers);
    }

    public function testNumericLayerNamesAreResolvedAsStrings(): void
    {
        // A numeric layer name is an integer as an array key.
        $nameRegexLayerResolver = new NameRegexLayerResolver(
            Architecture::define()
                ->layerPattern('0', '/^App\\\\Core\\\\/', '/Exception$/')
                ->layerPattern('1', ['/^App\\\\Store\\\\/', '/^App\\\\Core\\\\Shared\\\\/'])
                ->layerPattern('10', '/^App\\\\/')
                ->getLayerPatterns()
        );

        $this->assertSame('0', $nameRegexLayerResolver->resolve('App\\Core\\Product', '/fake.php'));
        $this->assertSame('1', $nameRegexLayerResolver->resolve('App\\Store\\Cart', '/fake.php'));
        $this->assertSame('10', $nameRegexLayerResolver->resolve('App\\Other\\Thing', '/fake.php'));
        $this->assertSame('10', $nameRegexLayerResolver->resolve('App\\Core\\CoreException', '/fake.php'));
        $this->assertNull($nameRegexLayerResolver->resolve('Vendor\\Thing', '/fake.php'));

        $this->assertSame(['0', '10'], $nameRegexLayerResolver->resolveAll('App\\Core\\Product', '/fake.php'));
        $this->assertSame(
            ['0', '1', '10'],
            $nameRegexLayerResolver->resolveAll('App\\Core\\Shared\\Money', '/fake.php')
        );
        $this->assertSame(['10'], $nameRegexLayerResolver->resolveAll('App\\Core\\CoreException', '/fake.php'));
        $this->assertSame([], $nameRegexLayerResolver->resolveAll('Vendor\\Thing', '/fake.php'));
    }
}
