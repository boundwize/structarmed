<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Config;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Config\ConfigLoader;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function file_put_contents;
use function touch;

#[CoversClass(ConfigLoader::class)]
final class ConfigLoaderTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testLoadReturnsArchitecture(): void
    {
        $path = $this->writeTempConfig('return ' . Architecture::class . '::define();');

        $this->assertInstanceOf(Architecture::class, ConfigLoader::load($path));
    }

    public function testLoadInvokesCallableConfig(): void
    {
        $path = $this->writeTempConfig(<<<'PHP'
        return static function (\Boundwize\StructArmed\Architecture $architecture): void {
            $architecture->layer('Domain', 'src/Domain/');
        };
        PHP);

        $architecture = ConfigLoader::load($path);

        $this->assertSame(['Domain' => 'src/Domain/'], $architecture->getLayers());
    }

    public function testLoadThrowsWhenCircularDependenciesAreForbiddenWithoutRuleset(): void
    {
        $withRuleset = $this->writeTempConfig(
            'return ' . Architecture::class . "::define()->forbidCircularDependencies()->ruleset(['Domain' => []]);"
        );
        $allowed     = $this->writeTempConfig(
            'return ' . Architecture::class . '::define()->forbidCircularDependencies()->allowCircularDependencies();'
        );

        $this->assertTrue(ConfigLoader::load($withRuleset)->isForbidCircularDependencies());
        $this->assertFalse(ConfigLoader::load($allowed)->isForbidCircularDependencies());

        // A callable config is checked the same way.
        $path = $this->writeTempConfig(<<<'PHP'
        return static function (\Boundwize\StructArmed\Architecture $architecture): void {
            $architecture->ruleset([])->forbidCircularDependencies();
        };
        PHP);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'StructArmed config file [' . $path . '] calls forbidCircularDependencies() without a ruleset. '
            . 'Define the allowed layer dependencies with ruleset() first.'
        );

        ConfigLoader::load($path);
    }

    public function testLoadThrowsWhenConfigReturnsWrongType(): void
    {
        $path = $this->writeTempConfig('return [];');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must return an instance of ' . Architecture::class);

        ConfigLoader::load($path);
    }

    public function testDiscoverPrefersProjectConfig(): void
    {
        $basePath = $this->makeTempDir();
        touch($basePath . '/structarmed.php');
        touch($basePath . '/structarmed.dist.php');

        $this->assertSame($basePath . '/structarmed.php', ConfigLoader::discover($basePath));
    }

    public function testDiscoverFallsBackToDistConfig(): void
    {
        $basePath = $this->makeTempDir();
        touch($basePath . '/structarmed.dist.php');

        $this->assertSame($basePath . '/structarmed.dist.php', ConfigLoader::discover($basePath));
    }

    public function testDiscoverFallsBackToNextBasePath(): void
    {
        $workingDirectory = $this->makeTempDir();
        $basePath         = $this->makeTempDir();
        touch($basePath . '/structarmed.php');

        $this->assertSame($basePath . '/structarmed.php', ConfigLoader::discover($workingDirectory, $basePath));
    }

    private function writeTempConfig(string $body): string
    {
        $path = $this->makeTemporaryFile('structarmed-config');
        file_put_contents($path, "<?php\n\n" . $body . "\n");

        return $path;
    }

    private function makeTempDir(): string
    {
        return $this->makeTemporaryDirectory('structarmed');
    }
}
