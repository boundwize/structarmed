<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Composer;

use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use Boundwize\StructArmed\Util\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function mkdir;
use function unlink;

#[CoversClass(ComposerJsonProvider::class)]
final class ComposerJsonProviderTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testReturnsNullWhenComposerJsonIsMissingInvalidOrNotObject(): void
    {
        $composerJsonProvider = new ComposerJsonProvider();

        $this->assertNull($composerJsonProvider->config($this->makeTempDir()));
        $this->assertNull($composerJsonProvider->config($this->makeTempProject('{not json')));
        $this->assertNull($composerJsonProvider->config($this->makeTempProject('["not", "an", "object"]')));
    }

    public function testMemoisesDecodedComposerJsonAcrossInstancesUntilCleared(): void
    {
        $basePath             = $this->makeTempProject('{"name": "app/first"}');
        $composerJsonProvider = new ComposerJsonProvider();

        $this->assertSame(['name' => 'app/first'], $composerJsonProvider->config($basePath));

        // Same byte length, rewritten immediately: the memo is lifecycle-bound,
        // not tied to filesystem metadata, so it is served until cleared.
        file_put_contents($basePath . '/composer.json', '{"name": "app/other"}');

        $this->assertSame(['name' => 'app/first'], (new ComposerJsonProvider())->config($basePath . '/'));

        $composerJsonProvider->clear();

        $this->assertSame(['name' => 'app/other'], $composerJsonProvider->config($basePath));
    }

    public function testListsEveryConsultedComposerJsonUntilCleared(): void
    {
        $basePath             = $this->makeTempProject('{"name": "app/first"}');
        $missingBasePath      = $this->makeTempDir();
        $composerJsonProvider = new ComposerJsonProvider();

        $composerJsonProvider->clear();
        $composerJsonProvider->config($basePath);
        $composerJsonProvider->config($missingBasePath);

        $this->assertSame(
            [
                Path::normalise($basePath . '/composer.json', canonicalise: true),
                Path::normalise($missingBasePath . '/composer.json', canonicalise: true),
            ],
            $composerJsonProvider->files()
        );

        $composerJsonProvider->clear();

        $this->assertSame([], $composerJsonProvider->files());
    }

    public function testFindsNearestComposerJsonDirectoryAndMemoisesUntilCleared(): void
    {
        $basePath = $this->makeTempProject('{"name": "app/first"}');
        mkdir($basePath . '/modules/Billing/src/Domain', 0777, true);
        file_put_contents($basePath . '/modules/Billing/composer.json', '{"name": "app/billing"}');

        $composerJsonProvider = new ComposerJsonProvider();
        $composerJsonProvider->clear();

        $this->assertSame(
            $basePath . '/modules/Billing',
            $composerJsonProvider->nearestBasePath($basePath . '/modules/Billing/src/Domain')
        );
        $this->assertSame($basePath, $composerJsonProvider->nearestBasePath($basePath . '/modules'));

        // Every composer.json probed and not found is a candidate; the found ones are not.
        $missingFiles = [
            $basePath . '/modules/Billing/src/Domain/composer.json',
            $basePath . '/modules/Billing/src/composer.json',
            $basePath . '/modules/composer.json',
        ];

        $this->assertSame($missingFiles, $composerJsonProvider->missingFiles());

        // A memoised lookup keeps the candidates walked the first time.
        $composerJsonProvider->nearestBasePath($basePath . '/modules/Billing/src/Domain');
        $composerJsonProvider->nearestBasePath($basePath . '/modules/Billing/src');

        $this->assertSame($missingFiles, (new ComposerJsonProvider())->missingFiles());

        // Directories walked on the way up are served from the memo until cleared.
        unlink($basePath . '/modules/Billing/composer.json');

        $this->assertSame(
            $basePath . '/modules/Billing',
            (new ComposerJsonProvider())->nearestBasePath($basePath . '/modules/Billing/src')
        );
        $this->assertSame(
            $basePath . '/modules/Billing',
            $composerJsonProvider->nearestBasePath($basePath . '/modules/Billing/src/Other/Deep')
        );

        $composerJsonProvider->clear();

        $this->assertSame([], $composerJsonProvider->missingFiles());
        $this->assertSame($basePath, $composerJsonProvider->nearestBasePath($basePath . '/modules/Billing/src'));

        // No composer.json up to the filesystem root, and paths without a directory.
        $this->assertNull($composerJsonProvider->nearestBasePath($this->makeTempDir() . '/src'));
        $this->assertNull($composerJsonProvider->nearestBasePath('.'));
        $this->assertNull($composerJsonProvider->nearestBasePath(''));
    }

    private function makeTempProject(string $composerJson): string
    {
        $basePath = $this->makeTempDir();

        file_put_contents($basePath . '/composer.json', $composerJson);

        return $basePath;
    }

    private function makeTempDir(): string
    {
        return $this->makeTemporaryDirectory('structarmed-composer-json-provider');
    }
}
