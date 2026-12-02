<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Composer;

use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use Boundwize\StructArmed\Util\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function mkdir;

#[CoversClass(Psr4PathResolver::class)]
final class Psr4PathResolverTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testReturnsEmptyPathsWhenComposerJsonIsMissing(): void
    {
        $psr4PathResolver = new Psr4PathResolver();

        $this->assertSame([], $psr4PathResolver->paths($this->makeTempDir()));
        $this->assertSame([], $psr4PathResolver->namespacePaths($this->makeTempDir()));
    }

    public function testReturnsNullComposerConfigWhenComposerJsonIsInvalid(): void
    {
        $basePath = $this->makeTempProject('{not json');

        $this->assertNull((new Psr4PathResolver())->composerConfig($basePath));
    }

    public function testReturnsNullComposerConfigWhenRootJsonIsNotObject(): void
    {
        $basePath = $this->makeTempProject('["not", "an", "object"]');

        $this->assertNull((new Psr4PathResolver())->composerConfig($basePath));
    }

    public function testReadsPathsAndNamespacePathsFromComposerPsr4Mappings(): void
    {
        $basePath = $this->makeTempProject(<<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": ["src/", "", "src\\"],
            "CodeIgniter\\": "system/",
            "Root\\": "."
        }
    },
    "autoload-dev": {
        "psr-4": {
            "CodeIgniter\\": "tests/system/",
            "": "legacy/",
            "Broken\\": [false]
        }
    }
}
JSON);

        $psr4PathResolver = new Psr4PathResolver();

        $this->assertSame(['src', 'system', 'tests/system', 'legacy'], $psr4PathResolver->paths($basePath));
        $this->assertSame(
            [
                'App\\'         => ['src'],
                'CodeIgniter\\' => ['system', 'tests/system'],
                ''              => ['legacy'],
            ],
            $psr4PathResolver->namespacePaths($basePath)
        );
    }

    public function testMergesPathsWhenSameNamespaceAppearsInAutoloadAndAutoloadDev(): void
    {
        $basePath = $this->makeTempProject(<<<'JSON'
{
    "autoload": {
        "psr-4": {
            "CodeIgniter\\": "system/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "CodeIgniter\\": "tests/system/"
        }
    }
}
JSON);

        $psr4PathResolver = new Psr4PathResolver();

        $this->assertSame(['system', 'tests/system'], $psr4PathResolver->paths($basePath));
        $this->assertSame(
            ['CodeIgniter\\' => ['system', 'tests/system']],
            $psr4PathResolver->namespacePaths($basePath)
        );
    }

    public function testSkipsInvalidAutoloadShapes(): void
    {
        $basePath = $this->makeTempProject(<<<'JSON'
{
    "autoload": "invalid",
    "autoload-dev": {
        "psr-4": "invalid"
    }
}
JSON);

        $psr4PathResolver = new Psr4PathResolver();

        $this->assertSame([], $psr4PathResolver->paths($basePath));
        $this->assertSame([], $psr4PathResolver->namespacePaths($basePath));
    }

    public function testResolvesCanonicalPathsAgainstNearestComposerJsonDirectory(): void
    {
        $basePath = $this->makeTempProject('{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        mkdir($basePath . '/modules/Billing/src', 0777, true);
        file_put_contents(
            $basePath . '/modules/Billing/composer.json',
            '{"autoload": {"psr-4": {"Billing\\\\": ["src/", "lib"]}}}'
        );

        $psr4PathResolver = new Psr4PathResolver();
        $nestedBasePath   = $psr4PathResolver->nearestBasePath(
            Path::normalise($basePath . '/modules/Billing/src', canonicalise: true)
        );

        $this->assertSame(Path::normalise($basePath . '/modules/Billing', canonicalise: true), $nestedBasePath);
        $this->assertSame(
            [
                Path::normalise($basePath . '/modules/Billing/src', canonicalise: true),
                $nestedBasePath . '/lib',
            ],
            $psr4PathResolver->canonicalPaths($nestedBasePath)
        );
        $this->assertSame($nestedBasePath, $psr4PathResolver->nestedBasePath('modules/Billing/src/', $basePath));
        $this->assertNull($psr4PathResolver->nestedBasePath('src/', $basePath));
        $this->assertNull($psr4PathResolver->nestedBasePath('../outside/src', $basePath));
        $this->assertSame(
            [$basePath, $nestedBasePath],
            $psr4PathResolver->basePaths($basePath, ['src/', 'modules/Billing/src/', 'modules/Billing/lib'])
        );
    }

    private function makeTempProject(string $composerJson): string
    {
        $basePath = $this->makeTempDir();
        file_put_contents($basePath . '/composer.json', $composerJson);

        return $basePath;
    }

    private function makeTempDir(): string
    {
        return $this->makeTemporaryDirectory('structarmed-psr4-resolver');
    }
}
