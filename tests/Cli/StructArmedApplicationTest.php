<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use App\Foo;
use Boundwize\StructArmed\Baseline\Baseline;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Cli\AnalyseCommand;
use Boundwize\StructArmed\Cli\ClearCacheCommand;
use Boundwize\StructArmed\Cli\InitCommand;
use Boundwize\StructArmed\Cli\StructArmedApplication;
use Boundwize\StructArmed\Cli\Usage;
use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use Boundwize\StructArmed\Version;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function basename;
use function bin2hex;
use function chdir;
use function chmod;
use function clearstatcache;
use function dirname;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function getcwd;
use function getenv;
use function glob;
use function is_dir;
use function is_readable;
use function json_decode;
use function mkdir;
use function ob_end_clean;
use function ob_get_contents;
use function ob_start;
use function putenv;
use function random_bytes;
use function realpath;
use function rename;
use function restore_error_handler;
use function rmdir;
use function serialize;
use function set_error_handler;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function touch;
use function unlink;

use const PHP_EOL;

#[CoversClass(AnalyseCommand::class)]
#[CoversClass(ClearCacheCommand::class)]
#[CoversClass(InitCommand::class)]
#[CoversClass(StructArmedApplication::class)]
#[CoversClass(Usage::class)]
#[CoversClass(Version::class)]
#[CoversClass(Baseline::class)]
final class StructArmedApplicationTest extends TestCase
{
    use ColorTestCaseTrait;

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideInvalidImportConfig(): iterable
    {
        yield 'missing file' => [
            "->import(__DIR__ . '/config/domain.php')",
            '<?php return [];',
            '#^Error: Imported configuration file \[.+config/domain\.php\] does not exist\.\R$#',
        ];

        yield 'directory' => [
            "->import(__DIR__ . '/src')",
            '<?php return [];',
            '#^Error: Imported configuration file \[.+src\] does not exist\.\R$#',
        ];

        yield 'not a callable' => [
            "->import(__DIR__ . '/imported.php')",
            '<?php return [];',
            '#^Error: Imported configuration \[.+imported\.php\] must return a callable\.\R$#',
        ];

        yield 'circular import' => [
            "->import(__DIR__ . '/imported.php')",
            '<?php return static fn ($architecture) => $architecture->import(__FILE__);',
            '#^Error: Circular import of configuration \[.+imported\.php\]\.\R$#',
        ];

        yield 'missing nested file' => [
            "->import(__DIR__ . '/imported.php')",
            "<?php return static fn (\$architecture) => \$architecture->import(__DIR__ . '/nested.php');",
            '#^Error: Imported configuration file \[.+nested\.php\] does not exist\.\R$#',
        ];
    }

    #[DataProvider('provideInvalidImportConfig')]
    public function testCommandsReportInvalidImportedConfig(
        string $import,
        string $importedContent,
        string $expectedOutputPattern
    ): void {
        $basePath = $this->createTempDirectory();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/imported.php', $importedContent);
            file_put_contents($basePath . '/structarmed.php', sprintf(<<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    %s;
PHP, $import));

            $commands = [
                ['analyse'],
                ['--clear-cache'],
                ['--clear-cache', '--config=' . $basePath . '/structarmed.php'],
            ];

            foreach ($commands as $arguments) {
                [$exitCode, $output] = $this->runApplication(['structarmed', ...$arguments], $basePath);

                $this->assertSame(1, $exitCode, $output);
                $this->assertMatchesRegularExpression($expectedOutputPattern, $this->withoutAnsi($output));
            }
        } finally {
            unlink($basePath . '/imported.php');
            $this->removeTempDirectory($basePath);
        }
    }

    #[TestWith(['clear-cache'])]
    #[TestWith(['--clear-cache'])]
    public function testApplicationClearsCacheWithoutAnalyseCommand(string $command): void
    {
        $basePath = $this->createTempDirectory();

        try {
            [$exitCode, $output] = $this->runApplication(['structarmed', $command], $basePath);

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('StructArmed cache cleared.', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testCommandsReportUnreadableCacheDirectory(): void
    {
        $basePath       = $this->createTempDirectory();
        $cacheDirectory = $basePath . '/cache';
        mkdir($cacheDirectory);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

use Boundwize\StructArmed\Architecture;

return Architecture::define()->cacheDirectory('cache');
PHP);

        try {
            chmod($cacheDirectory, 0000);
            clearstatcache();
            if (is_readable($cacheDirectory)) {
                $this->markTestSkipped('Directory permissions do not prevent reading in this environment.');
            }

            $commands = [
                ['--clear-cache'],
                ['analyse', '--clear-cache'],
                ['analyse'],
            ];

            foreach ($commands as $arguments) {
                [$exitCode, $output] = $this->runApplication(['structarmed', ...$arguments], $basePath);

                $this->assertSame(1, $exitCode, $output);
                $this->assertSame(
                    'Error: Failed to read directory [' . $cacheDirectory . '].' . PHP_EOL,
                    $this->withoutAnsi($output)
                );
            }
        } finally {
            chmod($cacheDirectory, 0700);
            rmdir($cacheDirectory);
            $this->removeTempDirectory($basePath);
        }
    }

    public function testApplicationReportsInvalidDiscoveredClearCacheConfig(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

return [];
PHP);

            [$exitCode, $output] = $this->runApplication(['structarmed', '--clear-cache'], $basePath);

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('must return an instance of', $output);
            $this->assertStringNotContainsString('StructArmed cache cleared.', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testApplicationClearsConfiguredCacheWithoutAnalyseCommand(): void
    {
        $basePath       = $this->createProjectDirectory();
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        try {
            mkdir($basePath . '/var');
            mkdir($basePath . '/var/cache');
            mkdir($cacheDirectory);

            file_put_contents($cacheDirectory . '/_metadata.json', '{}');
            file_put_contents($basePath . '/structarmed-custom.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed');
PHP);

            [$exitCode, $output] = $this->runApplication(
                ['structarmed', '--clear-cache', '--config=' . $basePath . '/structarmed-custom.php'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('StructArmed cache cleared.', $output);
            $this->assertDirectoryDoesNotExist($cacheDirectory);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testApplicationClearsConfiguredCacheFromBasePathOption(): void
    {
        $basePath       = (string) realpath($this->createProjectDirectory());
        $toolsPath      = $basePath . '/tools/structarmed';
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        try {
            mkdir($toolsPath, 0777, true);
            mkdir($cacheDirectory, 0777, true);

            file_put_contents($cacheDirectory . '/_metadata.json', '{}');
            file_put_contents($toolsPath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed');
PHP);

            [$exitCode, $output] = $this->runApplication(
                ['structarmed', '--basepath=../../', '--clear-cache'],
                $toolsPath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('StructArmed cache cleared.', $output);
            $this->assertDirectoryDoesNotExist($cacheDirectory);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testApplicationClearsConfiguredCacheWithSeparateConfigOption(): void
    {
        $basePath       = $this->createProjectDirectory();
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        try {
            mkdir($basePath . '/var');
            mkdir($basePath . '/var/cache');
            mkdir($cacheDirectory);

            file_put_contents($cacheDirectory . '/_metadata.json', '{}');
            file_put_contents($basePath . '/structarmed-custom.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed');
PHP);

            [$exitCode, $output] = $this->runApplication(
                ['structarmed', '--clear-cache', '--config', $basePath . '/structarmed-custom.php'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('StructArmed cache cleared.', $output);
            $this->assertDirectoryDoesNotExist($cacheDirectory);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function presetProvider(): iterable
    {
        yield 'default' => [
            [],
            '    ->withPreset(Preset::PSR4());',
        ];

        yield 'ddd with equals option' => [
            ['--preset=ddd'],
            '    ->withPreset(Preset::DDD());',
        ];

        yield 'mvc with separate option' => [
            ['--preset', 'mvc'],
            '    ->withPreset(Preset::MVC());',
        ];

        yield 'per' => [
            ['--preset=per'],
            '    ->withPreset(Preset::PER());',
        ];

        yield 'psr1' => [
            ['--preset=psr1'],
            '    ->withPreset(Preset::PSR1());',
        ];

        yield 'psr12' => [
            ['--preset=psr12'],
            '    ->withPreset(Preset::PSR12());',
        ];

        yield 'psr15' => [
            ['--preset=psr15'],
            '    ->withPreset(Preset::PSR15());',
        ];

        yield 'psr4' => [
            ['--preset=psr4'],
            '    ->withPreset(Preset::PSR4());',
        ];

        yield 'yagni' => [
            ['--preset=yagni'],
            '    ->withPreset(Preset::YAGNI());',
        ];

        yield 'codequality' => [
            ['--preset=codequality'],
            '    ->withPreset(Preset::CODEQUALITY());',
        ];

        yield 'stability' => [
            ['--preset=stability'],
            '    ->withPreset(Preset::STABILITY());',
        ];

        yield 'enum' => [
            ['--preset=enum'],
            '    ->withPreset(Preset::ENUM());',
        ];

        yield 'solid' => [
            ['--preset=solid'],
            '    ->withPreset(Preset::SOLID());',
        ];

        yield 'kiss' => [
            ['--preset=kiss'],
            '    ->withPreset(Preset::KISS());',
        ];

        yield 'all' => [
            ['--preset=all'],
            "    ->withPresets(\n"
            . "        Preset::PSR4(),\n"
            . "        Preset::PSR1(),\n"
            . "        Preset::PSR12(),\n"
            . "        Preset::PER(),\n"
            . "        Preset::PSR15(),\n"
            . "        Preset::DDD(),\n"
            . "        Preset::MVC(),\n"
            . "        Preset::YAGNI(),\n"
            . "        Preset::CODEQUALITY(),\n"
            . "        Preset::STABILITY(),\n"
            . "        Preset::ENUM(),\n"
            . "        Preset::SOLID(),\n"
            . "        Preset::KISS()\n"
            . "    );",
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('presetProvider')]
    public function testInitCommandGeneratesConfig(array $arguments, string $expectedPreset): void
    {
        $basePath = $this->createTempDirectory();

        try {
            [$exitCode, $output] = $this->runApplication(['structarmed', 'init', ...$arguments], $basePath);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('Created structarmed.php', $output);
            $this->assertSame(
                $this->expectedConfig($expectedPreset),
                file_get_contents($basePath . '/structarmed.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testInitCommandReportsExistingConfig(): void
    {
        $basePath = $this->createTempDirectory();
        file_put_contents($basePath . '/structarmed.php', '<?php return null;');

        try {
            [$exitCode, $output] = $this->runApplication(['structarmed', 'init'], $basePath);

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString(
                "structarmed.php already exists, use `append` instead\n\n"
                . 'vendor/bin/structarmed append --preset=psr4',
                $output
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRendersDiscoveredConfigurationFileAsAbsolutePath(): void
    {
        $basePath = $this->createProjectDirectory();
        $expected = 'Configuration: ' . $this->normalisePath((string) realpath($basePath)) . '/structarmed.php';

        try {
            foreach (['console', 'summary', 'github'] as $reportType) {
                [$exitCode, $output] = $this->runApplication(
                    ['structarmed', 'analyse', '--report=' . $reportType, '--no-progress'],
                    $basePath
                );

                $this->assertSame(0, $exitCode, $output);
                $this->assertStringContainsString($expected, $output);
            }

            [, $output] = $this->runApplication(['structarmed', 'analyse', '--report=json'], $basePath);

            $this->assertStringNotContainsString('Configuration:', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRendersConsoleReport(): void
    {
        $basePath = $this->createProjectDirectory();

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', 'src', '--config', $basePath . '/structarmed.php', '--no-progress'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('StructArmed', $output);
            $this->assertStringContainsString('No violations found', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandUsesProgressForConsoleReport(): void
    {
        $basePath = $this->createProjectDirectory();
        $progress = new class implements ProgressHandlerInterface {
            public bool $started = false;

            public bool $finished = false;

            public function start(int $total): void
            {
                $this->started = true;
            }

            public function advance(string $file): void
            {
            }

            public function finish(): void
            {
                $this->finished = true;
            }
        };

        try {
            [$exitCode, $output] = $this->runAnalyseCommand(
                ['--config=' . $basePath . '/structarmed.php'],
                $basePath,
                $progress
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
            $this->assertTrue($progress->started);
            $this->assertTrue($progress->finished);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandCanReuseCachedResult(): void
    {
        $basePath = $this->createProjectDirectory();
        $progress = new class implements ProgressHandlerInterface {
            public bool $started = false;

            public function start(int $total): void
            {
                $this->started = true;
            }

            public function advance(string $file): void
            {
            }

            public function finish(): void
            {
            }
        };

        try {
            [$firstExitCode, $firstOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            [$secondExitCode, $secondOutput] = $this->runAnalyseCommand(
                ['--config=' . $basePath . '/structarmed.php'],
                $basePath,
                $progress
            );

            $this->assertSame(0, $firstExitCode, $firstOutput);
            $this->assertSame(0, $secondExitCode, $secondOutput);
            $this->assertStringContainsString('No violations found', $secondOutput);
            $this->assertFalse($progress->started);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandDetectsComposerPsr4ChangesWithoutClearCache(): void
    {
        $basePath = $this->createTempDirectory();
        mkdir($basePath . '/src');

        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
<?php

namespace App;

class Foo
{
}
PHP);

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Source', [])
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "lib/"
        }
    }
}
JSON);

        try {
            [$firstExitCode, $firstOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    'src',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $firstExitCode, $firstOutput);
            $this->assertStringContainsString('No violations found', $firstOutput);

            file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
JSON);

            [$secondExitCode, $secondOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    'src',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $secondExitCode, $secondOutput);
            $this->assertStringContainsString('Class [' . Foo::class . '] must be declared final', $secondOutput);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandDetectsNestedImportedConfigChangesWithoutClearCache(): void
    {
        $basePath = $this->createTempDirectory();
        $progress = new class implements ProgressHandlerInterface {
            public bool $started = false;

            public function start(int $total): void
            {
                $this->started = true;
            }

            public function advance(string $file): void
            {
            }

            public function finish(): void
            {
            }
        };
        mkdir($basePath . '/src');

        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
<?php

namespace App;

class Foo
{
}
PHP);

        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
JSON);

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->layer('Source', [])
    ->import(__DIR__ . '/foo.php');
PHP);

        file_put_contents($basePath . '/foo.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return static function (Architecture $architecture): void {
    $architecture->import(__DIR__ . '/bar.php');
};
PHP);

        file_put_contents($basePath . '/bar.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return static function (Architecture $architecture): void {
};
PHP);

        try {
            [$firstExitCode, $firstOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    'src',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $firstExitCode, $firstOutput);
            $this->assertStringContainsString('No violations found', $firstOutput);

            [$warmExitCode, $warmOutput] = $this->runAnalyseCommand(
                ['src', '--config=' . $basePath . '/structarmed.php'],
                $basePath,
                $progress
            );

            $this->assertSame(0, $warmExitCode, $warmOutput);
            $this->assertStringContainsString('No violations found', $warmOutput);
            $this->assertFalse($progress->started);

            file_put_contents($basePath . '/bar.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return static function (Architecture $architecture): void {
    $architecture->rule('source.must_be_final', new MustBeFinalRule('Source'));
};
PHP);

            [$secondExitCode, $secondOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    'src',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $secondExitCode, $secondOutput);
            $this->assertStringContainsString('Class [' . Foo::class . '] must be declared final', $secondOutput);
        } finally {
            unlink($basePath . '/foo.php');
            unlink($basePath . '/bar.php');
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandResolvesProjectPathsAgainstBasePathOption(): void
    {
        $basePath  = (string) realpath($this->createTempDirectory());
        $toolsPath = $basePath . '/tools/structarmed';

        mkdir($toolsPath, 0777, true);
        mkdir($basePath . '/src/Exception', 0777, true);
        file_put_contents($basePath . '/src/ConfigProvider.php', <<<'PHP'
<?php

namespace App;

class ConfigProvider
{
}
PHP);
        file_put_contents($basePath . '/src/Exception/NotFound.php', <<<'PHP'
<?php

namespace App\Exception;

class NotFound
{
}
PHP);
        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "src/",
            "Missing\\": "missing/"
        }
    }
}
JSON);
        file_put_contents($toolsPath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4DirectoryExistsRule;

return Architecture::define()
    ->layer('Config', 'src/ConfigProvider.php')
    ->layer('Exception', 'src/Exception')
    ->rule('config.must_be_final', new MustBeFinalRule('Config'))
    ->rule('exception.must_be_final', new MustBeFinalRule('Exception'))
    ->rule('composer.psr4_directory_exists', new Psr4DirectoryExistsRule());
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', '--basepath=../../', '--no-progress'],
                $toolsPath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('Class [App\ConfigProvider] must be declared final', $output);
            $this->assertStringContainsString('Class [App\Exception\NotFound] must be declared final', $output);
            $this->assertStringContainsString('declared in composer.json do not exist on disk', $output);
            $this->assertStringContainsString(
                $this->normalisePath($basePath . '/src/ConfigProvider.php'),
                $this->normalisePath($output)
            );
            $this->assertStringContainsString(
                $this->normalisePath($basePath . '/src/Exception/NotFound.php'),
                $this->normalisePath($output)
            );

            // Without a config next to the tool, discovery falls back to the base path.
            rename($toolsPath . '/structarmed.php', $basePath . '/structarmed.php');

            [$fallbackExitCode, $fallbackOutput] = $this->runApplication(
                ['structarmed', 'analyse', '-d', '../../', '--no-progress'],
                $toolsPath
            );

            $this->assertSame(1, $fallbackExitCode, $fallbackOutput);
            $this->assertStringContainsString('Class [App\ConfigProvider] must be declared final', $fallbackOutput);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandOnlyParsesNewFilesAfterCacheWarmup(): void
    {
        $basePath = $this->createProjectDirectory();
        mkdir($basePath . '/src/Domain');
        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
<?php namespace App; final class Foo { public function run(): void {} }
PHP);
        file_put_contents($basePath . '/src/Bar.php', '<?php namespace App; final class Bar {}');
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->layer('Source', 'src/');
PHP);

        $progress = new class implements ProgressHandlerInterface {
            public int $total = 0;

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
            [$firstExitCode, $firstOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            file_put_contents($basePath . '/src/Baz.php', '<?php namespace App; final class Baz {}');

            [$secondExitCode, $secondOutput] = $this->runAnalyseCommand(
                ['--config=' . $basePath . '/structarmed.php'],
                $basePath,
                $progress
            );

            $this->assertSame(0, $firstExitCode, $firstOutput);
            $this->assertSame(0, $secondExitCode, $secondOutput);
            $this->assertSame(1, $progress->total);
            $this->assertCount(1, $progress->files);
            $this->assertStringEndsWith('/src/Baz.php', $this->normalisePath($progress->files[0]));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    private function normalisePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    public function testAnalyseCommandStoresResultInConfiguredCacheDirectory(): void
    {
        $basePath       = $this->createProjectDirectory();
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed');
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertDirectoryExists($cacheDirectory);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandWithNoCacheOptionDoesNotWriteCache(): void
    {
        $basePath       = $this->createProjectDirectoryWithViolation();
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('1 violation found', $output);
            $this->assertDirectoryDoesNotExist($cacheDirectory);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandWithNoCacheOptionKeepsExistingCache(): void
    {
        $basePath       = $this->createProjectDirectoryWithViolation();
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

        try {
            [$cachedExitCode, $cachedOutput] = $this->runApplication(
                ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--no-progress'],
                $basePath
            );
            $cacheContents                   = $this->directoryContents($cacheDirectory);

            // A cached run would now rewrite the node cache of the changed file.
            file_put_contents($basePath . '/src/Foo.php', '<?php namespace App; final class Foo {}');

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $cachedExitCode, $cachedOutput);
            $this->assertNotSame([], $cacheContents);
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
            $this->assertSame($cacheContents, $this->directoryContents($cacheDirectory));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRejectsNoCacheWithClearCacheOption(): void
    {
        $basePath       = $this->createProjectDirectory();
        $cacheDirectory = $basePath . '/var/cache/structarmed';

        try {
            mkdir($cacheDirectory, 0777, true);
            file_put_contents($cacheDirectory . '/_metadata.json', '{}');

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-cache',
                    '--clear-cache',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertSame(
                'Error: --no-cache and --clear-cache cannot be used together.' . PHP_EOL,
                $this->withoutAnsi($output)
            );
            $this->assertFileExists($cacheDirectory . '/_metadata.json');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    /**
     * @return array<string, string>
     */
    private function directoryContents(string $directory): array
    {
        $contents = [];

        foreach (glob($directory . '/*.json') ?: [] as $file) {
            $contents[$file] = (string) file_get_contents($file);
        }

        return $contents;
    }

    public function testAnalyseCommandRendersJsonReport(): void
    {
        $basePath = $this->createProjectDirectory();

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyze', 'src', '--config=' . $basePath . '/structarmed.php', '--report=json'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);

            $data = json_decode($output, true);
            $this->assertIsArray($data);
            $this->assertSame(0, $data['total']);
            $this->assertTrue($data['passed']);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRendersSummaryReport(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--report=summary',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertMatchesRegularExpression('/^source\.must_declare_method_visibility +1\R/m', $output);
            $this->assertStringContainsString('1 violation found in 1 rule', $output);
            $this->assertStringNotContainsString('src/Foo.php', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandAppendsSummaryToConsoleReportWithSummaryOption(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            $arguments = ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--no-progress'];

            [, $output] = $this->runApplication($arguments, $basePath);

            $this->assertDoesNotMatchRegularExpression('/^source\.must_declare_method_visibility +1\R/m', $output);

            [$exitCode, $output] = $this->runApplication([...$arguments, '--summary'], $basePath);

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('src/Foo.php', $output);
            $this->assertMatchesRegularExpression('/^source\.must_declare_method_visibility +1\R/m', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRendersGithubReport(): void
    {
        $basePath        = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();
        $githubWorkspace = getenv('GITHUB_WORKSPACE');

        putenv('GITHUB_WORKSPACE');

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--report=github'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                '::error file=src/Foo.php,line=7,title=source.must_declare_method_visibility::',
                $output
            );
            $this->assertStringContainsString('1 violation found', $output);
        } finally {
            putenv($githubWorkspace === false ? 'GITHUB_WORKSPACE' : 'GITHUB_WORKSPACE=' . $githubWorkspace);
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRendersGithubReportRelativeToGithubWorkspace(): void
    {
        $basePath        = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();
        $githubWorkspace = getenv('GITHUB_WORKSPACE');

        // The analysed project is a sub directory of the repository root.
        putenv('GITHUB_WORKSPACE=' . dirname($basePath));

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--report=github'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                '::error file=' . basename($basePath) . '/src/Foo.php,line=7,'
                    . 'title=source.must_declare_method_visibility::',
                $output
            );
        } finally {
            putenv($githubWorkspace === false ? 'GITHUB_WORKSPACE' : 'GITHUB_WORKSPACE=' . $githubWorkspace);
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixesFixableViolations(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertMatchesRegularExpression(
                "/1 violation has been fixed\\.\\R\\RStructArmed/",
                $this->withoutAnsi($output)
            );
            $this->assertStringContainsString('No violations found', $output);
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixKeepsCachedNodesOfFilesNoFixTouched(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        file_put_contents($basePath . '/src/Bar.php', <<<'PHP'
<?php

namespace App;

class Bar
{
    public function handle(): void
    {
    }
}

PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustDeclareMethodVisibilityRule;

return Architecture::define()
    ->cacheDirectory(__DIR__ . '/var/cache/structarmed')
    ->layer('Source', 'src/')
    ->rule('source.must_declare_method_visibility', new MustDeclareMethodVisibilityRule('Source'));

PHP);

        $arguments = ['structarmed', 'analyze', '--config=' . $basePath . '/structarmed.php', '--no-progress'];

        try {
            [$exitCode, $output] = $this->runApplication($arguments, $basePath);

            $this->assertSame(1, $exitCode, $output);

            $nodePayloads = glob($basePath . '/var/cache/structarmed/analysis-nodes-*.json') ?: [];
            $this->assertCount(2, $nodePayloads);

            // Aged, so a payload written again by the fix run is told apart
            // from one that was kept.
            $agedTime = time() - 3600;

            foreach ($nodePayloads as $nodePayload) {
                touch($nodePayload, $agedTime);
            }

            [$exitCode, $output] = $this->runApplication([...$arguments, '--fix'], $basePath);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString('No violations found', $output);

            clearstatcache();
            $keptNodePayloads = array_filter(
                glob($basePath . '/var/cache/structarmed/analysis-nodes-*.json') ?: [],
                static fn (string $nodePayload): bool => filemtime($nodePayload) === $agedTime
            );

            // Bar.php is read back from its payload, only the fixed Foo.php is parsed again.
            $this->assertCount(1, $keptNodePayloads);

            // The result stored after the fix is the one a later run loads.
            [$exitCode, $output] = $this->runApplication($arguments, $basePath);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixesFixableViolationsWithNoCacheOption(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString('No violations found', $output);
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReanalysesWhenOnlyNestedComposerJsonChanges(): void
    {
        $basePath = $this->createTempDirectory();
        mkdir($basePath . '/nested/src', 0777, true);
        file_put_contents($basePath . '/nested/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Acme\\Billing\\": "src/"
        }
    }
}
JSON);
        file_put_contents($basePath . '/nested/src/Invoice.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing;

final class Invoice
{
}
PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4NamespaceRule;

return Architecture::define()
    ->layer('Packages', 'nested/')
    ->rule('packages.classes.must_match_composer', new Psr4NamespaceRule('Packages'));
PHP);

        $argv = ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--no-progress'];

        try {
            [$firstExitCode, $firstOutput] = $this->runApplication($argv, $basePath);

            file_put_contents($basePath . '/nested/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Acme\\Invoicing\\": "src/"
        }
    }
}
JSON);
            // every CLI run is its own process, so it starts without the composer.json memo
            (new ComposerJsonProvider())->clear();

            [$secondExitCode, $secondOutput] = $this->runApplication($argv, $basePath);

            $this->assertSame(0, $firstExitCode, $firstOutput);
            $this->assertStringContainsString('No violations found', $firstOutput);
            $this->assertSame(1, $secondExitCode, $secondOutput);
            $this->assertStringContainsString(
                'Class [Acme\Billing\Invoice] must match PSR-4 class [Acme\Invoicing\Invoice]',
                $secondOutput
            );
        } finally {
            unlink($basePath . '/nested/src/Invoice.php');
            rmdir($basePath . '/nested/src');
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixWarnsToDumpAutoloadAfterRemovingDeletedFileFromComposerJson(): void
    {
        $basePath = $this->createProjectDirectory();

        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": { "App\\": "src/" },
        "files": ["src/functions.php"]
    },
    "autoload-dev": {
        "files": ["src/functions.php"]
    }
}

JSON);
        file_put_contents($basePath . '/src/functions.php', <<<'PHP'
<?php

namespace App;

function unused(): void
{
}

PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Function_\MustBeUsedFunctionRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.function_must_be_used', new MustBeUsedFunctionRule('Source'));
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertFileDoesNotExist($basePath . '/src/functions.php');
            $this->assertStringContainsString(
                'Warning: composer.json autoload changed: run "composer dump-autoload"' . PHP_EOL
                . '  - src/functions.php removed from autoload files, autoload-dev files' . PHP_EOL,
                $this->withoutAnsi($output)
            );
            $this->assertSame(<<<'JSON'
{
    "autoload": {
        "psr-4": { "App\\": "src/" }
    }
}

JSON, file_get_contents($basePath . '/composer.json'));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixDefersRemainingViolationsOfComposerJsonChangedByADeletedFile(): void
    {
        $basePath = $this->createProjectDirectory();

        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": { "App\\": "src/" },
        "files": [
            "src/functions.php"
        ]
    }
}

JSON);
        file_put_contents($basePath . '/src/functions.php', <<<'PHP'
<?php

namespace App;

function unused(): void
{
    helper();
}

PHP);
        // Only called by unused(), so it becomes unused in the second pass.
        file_put_contents($basePath . '/src/helper.php', <<<'PHP'
<?php

namespace App;

function helper(): void
{
}

PHP);
        file_put_contents($basePath . '/src/Kept.php', <<<'PHP'
<?php

namespace App;

final class Kept
{
}

PHP);
        // The recording fixer changes nothing and reports so: each call logs
        // the composer.json violation it was handed.
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\Rules\Function_\MustBeUsedFunctionRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Path;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.function_must_be_used', new MustBeUsedFunctionRule('Source'))
    ->rule('source.composer_line', new class implements RuleInterface, FixableInterface {
        public function appliesTo(ClassNode $classNode): bool
        {
            return true;
        }

        public function evaluate(ClassNode $classNode): RuleViolation
        {
            $lines = file(__DIR__ . '/composer.json', FILE_IGNORE_NEW_LINES);

            return new RuleViolation(
                message:   'Recorded',
                file:      Path::normalise(__DIR__ . '/composer.json', canonicalise: true),
                line:      count($lines),
                className: $classNode->className,
                layer:     $classNode->layer,
            );
        }

        public function fix(RuleViolation $ruleViolation): bool
        {
            file_put_contents(__DIR__ . '/fix.log', sprintf("line %d\n", $ruleViolation->line), FILE_APPEND);

            return false;
        }
    });
PHP);

        try {
            [, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertStringContainsString('2 violations have been fixed.', $this->withoutAnsi($output));
            $this->assertFileDoesNotExist($basePath . '/src/functions.php');
            $this->assertFileDoesNotExist($basePath . '/src/helper.php');
            // Pass one deletes functions.php and takes its three lines out of
            // composer.json, so the fixer is not handed the stale line 8 there.
            // Pass two deletes helper.php, which leaves composer.json alone, so
            // the fixer is handed the refreshed line right away, and once more
            // in the pass that finds nothing left to fix.
            $this->assertSame("line 5\nline 5\n", (string) file_get_contents($basePath . '/fix.log'));
        } finally {
            if (file_exists($basePath . '/fix.log')) {
                unlink($basePath . '/fix.log');
            }

            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixReadsUpdatedComposerJson(): void
    {
        $basePath = $this->createProjectDirectoryWithMissingComposerPsr4PathInList();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString('No violations found', $output);
            $this->assertStringNotContainsString('declared in composer.json do not exist on disk', $output);
            $this->assertStringNotContainsString(
                'missing/',
                (string) file_get_contents($basePath . '/composer.json')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixReadsUpdatedComposerJsonWithNoCacheOption(): void
    {
        $basePath = $this->createProjectDirectoryWithMissingComposerPsr4PathInList();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString('No violations found', $output);
            $this->assertStringNotContainsString('declared in composer.json do not exist on disk', $output);
            $this->assertStringNotContainsString(
                'missing/',
                (string) file_get_contents($basePath . '/composer.json')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandCountsEveryViolationResolvedByOneFix(): void
    {
        $basePath = $this->createProjectDirectory();

        // Two flagged closures start on the same line: fixing the first one
        // makes both static, so the second has nothing left to fix, yet both
        // violations are gone and must be counted.
        file_put_contents($basePath . '/src/Handler.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

final class Handler
{
    public function handle(): array
    {
        return [fn () => 1, fn () => $this->value, function () { return 2; }];
    }
}
PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Function_\MustBeStaticAnonymousFunctionRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.static_closures', new MustBeStaticAnonymousFunctionRule(layer: 'Source'));
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('2 violations have been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString('No violations found', $output);
            $this->assertStringContainsString(
                'return [static fn () => 1, fn () => $this->value, static function () { return 2; }];',
                (string) file_get_contents($basePath . '/src/Handler.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixDoesNotApplyStaleLinesAfterAnEarlierFixShiftedThem(): void
    {
        $basePath = $this->createProjectDirectory();

        // The enum fix adds three lines, moving the baselined arrow function
        // of a() onto line 12, the line the violation of b() was reported on.
        file_put_contents($basePath . '/src/Example.php', <<<'PHP'
<?php

namespace App;

enum Status { case Active; case Inactive; }

final class Example
{
    public function a(): \Closure { return fn () => 42; }

    // second
    public function b(): \Closure { return fn () => 43; }
}
PHP);
        file_put_contents($basePath . '/structarmed-baseline.php', <<<'PHP'
<?php

return [
    [
        'rule'    => 'source.static_closures',
        'message' => 'Arrow function in [App\Example] must be declared static',
        'file'    => 'src/Example.php',
        'class'   => 'App\Example',
        'layer'   => 'Source',
        'count'   => 1,
    ],
];
PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\EnumCaseMustBeOnOwnLineRule;
use Boundwize\StructArmed\Rule\Rules\Function_\MustBeStaticAnonymousFunctionRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->baseline('structarmed-baseline.php')
    ->rule('source.enum_case_own_line', new EnumCaseMustBeOnOwnLineRule(layer: 'Source'))
    ->rule('source.static_closures', new MustBeStaticAnonymousFunctionRule(layer: 'Source'));
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('3 violations have been fixed.', $this->withoutAnsi($output));
            $this->assertSame(<<<'PHP'
<?php

namespace App;

enum Status {
    case Active;
    case Inactive;
}

final class Example
{
    public function a(): \Closure { return fn () => 42; }

    // second
    public function b(): \Closure { return static fn () => 43; }
}
PHP, (string) file_get_contents($basePath . '/src/Example.php'));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixDoesNotApplyStaleLinesOfCustomFixerAfterItsOwnFixShiftedThem(): void
    {
        $basePath = $this->createProjectDirectory();

        // The custom fixer handles one violation per call: marking First adds
        // a line, so the line reported for Second no longer points at it.
        file_put_contents($basePath . '/src/Example.php', <<<'PHP'
<?php

namespace App;

final class First
{
}

final class Second
{
}
PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule(
        'source.checked_marker',
        new class implements RuleInterface, FixableInterface {
        public function appliesTo(ClassNode $classNode): bool
        {
            return true;
        }

        public function evaluate(ClassNode $classNode): ?RuleViolation
        {
            $lines = (array) file($classNode->file);

            if (($lines[$classNode->line - 2] ?? '') === "// checked\n") {
                return null;
            }

            return new RuleViolation(
                message:   'Missing checked marker',
                file:      $classNode->file,
                line:      $classNode->line,
                className: $classNode->className,
                layer:     $classNode->layer,
                ruleKey:   'source.checked_marker',
            );
        }

        public function fix(RuleViolation $ruleViolation): bool
        {
            $lines = (array) file($ruleViolation->file);
            array_splice($lines, $ruleViolation->line - 1, 0, "// checked\n");

            return file_put_contents($ruleViolation->file, implode('', $lines)) !== false;
        }
    }
    );
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('2 violations have been fixed.', $this->withoutAnsi($output));
            $this->assertSame(<<<'PHP'
<?php

namespace App;

// checked
final class First
{
}

// checked
final class Second
{
}
PHP, (string) file_get_contents($basePath . '/src/Example.php'));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixDefersOnlyTheRemainingViolationsOfALineShiftedFile(): void
    {
        $basePath = $this->createProjectDirectory();

        // First pass: the closure fix keeps the lines of Kept.php, the enum
        // fix adds three lines to Shifted.php, nothing touches Untouched.php.
        file_put_contents($basePath . '/src/Kept.php', <<<'PHP'
<?php

namespace App;

final class Kept
{
    public function a(): \Closure { return fn () => 42; }
}
PHP);
        file_put_contents($basePath . '/src/Shifted.php', <<<'PHP'
<?php

namespace App;

enum Status { case Active; case Inactive; }

final class Shifted
{
}
PHP);
        file_put_contents($basePath . '/src/Untouched.php', <<<'PHP'
<?php

namespace App;

final class Untouched
{
}
PHP);
        // The recording fixers change nothing and report so: each call logs
        // the violation it was handed.
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\Rules\Class_\EnumCaseMustBeOnOwnLineRule;
use Boundwize\StructArmed\Rule\Rules\Function_\MustBeStaticAnonymousFunctionRule;
use Boundwize\StructArmed\Rule\RuleViolation;

$recordingRule = static fn (string $ruleKey): RuleInterface => new class ($ruleKey) implements
    RuleInterface,
    FixableInterface {
    public function __construct(private readonly string $ruleKey)
    {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return true;
    }

    public function evaluate(ClassNode $classNode): RuleViolation
    {
        return new RuleViolation(
            message:   'Recorded',
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
            ruleKey:   $this->ruleKey,
        );
    }

    public function fix(RuleViolation $ruleViolation): bool
    {
        file_put_contents(
            __DIR__ . '/fix.log',
            sprintf("%s %s:%d\n", $this->ruleKey, $ruleViolation->className, $ruleViolation->line),
            FILE_APPEND
        );

        return false;
    }
};

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.enum_case_own_line', new EnumCaseMustBeOnOwnLineRule(layer: 'Source'))
    ->rule('source.static_closures', new MustBeStaticAnonymousFunctionRule(layer: 'Source'))
    ->rule('source.first', $recordingRule('source.first'))
    ->rule('source.second', $recordingRule('source.second'));
PHP);

        try {
            [, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertStringContainsString('3 violations have been fixed.', $this->withoutAnsi($output));
            // Pass one skips only Shifted.php, also for the second recording
            // fixer although the first one fixed nothing. Pass two hands out
            // the refreshed lines of Shifted.php.
            $this->assertSame(<<<'LOG'
source.first App\Kept:5
source.first App\Untouched:5
source.second App\Kept:5
source.second App\Untouched:5
source.first App\Kept:5
source.first App\Status:5
source.first App\Shifted:10
source.first App\Untouched:5
source.second App\Kept:5
source.second App\Status:5
source.second App\Shifted:10
source.second App\Untouched:5

LOG, (string) file_get_contents($basePath . '/fix.log'));
        } finally {
            if (file_exists($basePath . '/fix.log')) {
                unlink($basePath . '/fix.log');
            }

            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixesCascadingYagniViolationsInOneRun(): void
    {
        $basePath = $this->createProjectDirectory();

        // ChildInterface keeps BaseInterface "used" until the fixer removes it,
        // which makes BaseInterface newly unused — a single --fix run must keep
        // fixing until no violations remain.
        mkdir($basePath . '/src/Exception');
        file_put_contents($basePath . '/src/Exception/BaseInterface.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

interface BaseInterface
{
}
PHP);
        file_put_contents($basePath . '/src/ChildInterface.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

interface ChildInterface extends BaseInterface
{
}
PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
    ->withPreset(Preset::YAGNI(sourcePaths: ['src/', 'src/Exception/']));
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('2 violations have been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString('No violations found', $output);
            $this->assertFileDoesNotExist($basePath . '/src/ChildInterface.php');
            $this->assertFileDoesNotExist($basePath . '/src/Exception/BaseInterface.php');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixKeepsAbstractClassReferencedByStaticCallableString(): void
    {
        $basePath = $this->createProjectDirectory();

        file_put_contents($basePath . '/src/Handler.php', <<<'PHP'
<?php

namespace App;

abstract class Handler
{
    public static function run(): void
    {
        echo 'Hello';
    }
}
PHP);
        file_put_contents($basePath . '/src/UnusedHandler.php', <<<'PHP'
<?php

namespace App;

abstract class UnusedHandler
{
}
PHP);
        file_put_contents($basePath . '/src/bootstrap.php', <<<'PHP'
<?php

call_user_func('App\Handler::run');
PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
    ->withPreset(Preset::YAGNI(sourcePaths: ['src/']));
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            // The callable string still calls into App\Handler at runtime.
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertFileExists($basePath . '/src/Handler.php');
            $this->assertFileDoesNotExist($basePath . '/src/UnusedHandler.php');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandTracksComposerJsonProgressAsSingleFile(): void
    {
        $basePath = $this->createProjectDirectoryWithMissingComposerPsr4Path();
        $progress = new class implements ProgressHandlerInterface {
            /** @var list<int> */
            public array $totals = [];

            /** @var list<string> */
            public array $files = [];

            public function start(int $total): void
            {
                $this->totals[] = $total;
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
            $composerFile = $this->normalisePath((string) realpath($basePath . '/composer.json'));

            [$firstExitCode, $firstOutput] = $this->runAnalyseCommand(
                ['--config=' . $basePath . '/structarmed.php'],
                $basePath,
                $progress
            );

            $this->assertSame(1, $firstExitCode, $firstOutput);
            $this->assertStringContainsString('declared in composer.json do not exist on disk', $firstOutput);
            $this->assertSame([1], $progress->totals);
            $this->assertCount(1, $progress->files);
            $this->assertSame(
                $composerFile,
                $this->normalisePath($progress->files[0])
            );

            $fixProgress = new class implements ProgressHandlerInterface {
                /** @var list<int> */
                public array $totals = [];

                /** @var list<string> */
                public array $files = [];

                public function start(int $total): void
                {
                    $this->totals[] = $total;
                }

                public function advance(string $file): void
                {
                    $this->files[] = $file;
                }

                public function finish(): void
                {
                }
            };

            [$exitCode, $output] = $this->runAnalyseCommand(
                [
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--fix',
                ],
                $basePath,
                $fixProgress
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertSame([1], $fixProgress->totals);
            $this->assertCount(1, $fixProgress->files);
            $this->assertSame(
                $composerFile,
                $this->normalisePath($fixProgress->files[0])
            );

            [$nestedExitCode, $nestedOutput] = $this->runAnalyseCommand(
                [
                    'nested/composer.json',
                    '--config=' . $basePath . '/structarmed.php',
                ],
                $basePath,
                $fixProgress
            );

            $this->assertSame(1, $nestedExitCode, $nestedOutput);
            $this->assertStringContainsString(
                'Error: path [nested/composer.json] is not analysable.',
                $this->withoutAnsi($nestedOutput)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsPluralFixedViolations(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation(<<<'PHP'
<?php

namespace App;

class Foo
{
    function handle(): void
    {
    }

    function dispatch(): void
    {
    }
}
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('2 violations have been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
            $this->assertStringContainsString(
                '    public function dispatch(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsFixHintForFixableViolations(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('Hint: run again with --fix', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandDoesNotFixNonFixableViolations(): void
    {
        $basePath = $this->createProjectDirectoryWithNonFixableViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyze',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringNotContainsString('violation has been fixed', $this->withoutAnsi($output));
            $this->assertStringContainsString('Class [' . Foo::class . '] must have suffix [Service]', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandGeneratesBaseline(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 1 violation.',
                $output
            );
            $this->assertFileExists($basePath . '/structarmed-baseline.php');
            $baseline = file_get_contents($basePath . '/structarmed-baseline.php');

            $this->assertIsString($baseline);
            $this->assertStringContainsString("'file' => 'src/Foo.php'", $baseline);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    /**
     * A baseline entry stores its file relative to the base path. Running from
     * a monorepo root that holds a file at the same relative path must not
     * resolve the entry to that file instead.
     */
    public function testAnalyseCommandAppliesBaselineFromOtherWorkingDirectoryWithBasePathOption(): void
    {
        $rootPath    = (string) realpath($this->createTempDirectory());
        $packagePath = $rootPath . '/packages/app';

        mkdir($rootPath . '/src');
        mkdir($packagePath . '/src', 0777, true);

        $source = <<<'PHP'
<?php

namespace App;

class Foo
{
}
PHP;
        file_put_contents($rootPath . '/src/Foo.php', $source);
        file_put_contents($packagePath . '/src/Foo.php', $source);
        file_put_contents($packagePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'))
    ->baseline('structarmed-baseline.php');
PHP);

        $originalWorkingDirectory = getcwd();
        $this->assertNotFalse($originalWorkingDirectory);

        try {
            [$generateExitCode, $generateOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--no-progress',
                    '--no-cache',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $packagePath
            );

            $this->assertSame(0, $generateExitCode, $generateOutput);
            $this->assertStringContainsString(
                "'file' => 'src/Foo.php'",
                (string) file_get_contents($packagePath . '/structarmed-baseline.php')
            );

            chdir($rootPath);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--basepath=packages/app',
                    '--config=packages/app/structarmed.php',
                    '--no-progress',
                    '--no-cache',
                ],
                $rootPath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found.', $output);
        } finally {
            chdir($originalWorkingDirectory);
            $this->removeTempDirectory($packagePath);
            unlink($rootPath . '/src/Foo.php');
            rmdir($rootPath . '/src');
            rmdir($rootPath . '/packages');
            rmdir($rootPath);
        }
    }

    public function testAnalyseCommandGeneratesBaselineWithSeparateOptionValue(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline',
                    'structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 1 violation.',
                $output
            );
            $this->assertFileExists($basePath . '/structarmed-baseline.php');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRegeneratesConfiguredBaselineWithoutOptionValue(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'))
    ->baseline('structarmed-baseline.php');
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    // Followed by another option, which is not read as the baseline path.
                    '--generate-baseline',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 1 violation.',
                $output
            );
            $this->assertStringContainsString(
                "'file' => 'src/Foo.php'",
                (string) file_get_contents($basePath . '/structarmed-baseline.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideShortBasePathOptionForms(): iterable
    {
        yield '-d path' => [false];
        yield '-d=path' => [true];
    }

    #[DataProvider('provideShortBasePathOptionForms')]
    public function testAnalyseCommandRegeneratesConfiguredBaselineWithoutOptionValueBeforeShortOption(
        bool $isJoinedWithEquals
    ): void {
        $basePath = $this->createProjectDirectoryWithViolation();

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'))
    ->baseline('structarmed-baseline.php');
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--no-progress',
                    // Followed by the short base path option, which is not read as the baseline path.
                    '--generate-baseline',
                    ...$isJoinedWithEquals ? ['-d=' . $basePath] : ['-d', $basePath],
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 1 violation.',
                $output
            );
            $this->assertFileDoesNotExist($basePath . '/-d');
            $this->assertStringContainsString(
                "'file' => 'src/Foo.php'",
                (string) file_get_contents($basePath . '/structarmed-baseline.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandGeneratesBaselineWithSeparateOptionValueStartingWithDash(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'))
    ->baseline('structarmed-baseline.php');
PHP);

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    // A single-dash value that is not the `-d` option stays the baseline path.
                    '--generate-baseline',
                    '-draft.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('Generated baseline [-draft.php] with 1 violation.', $output);
            $this->assertFileExists($basePath . '/-draft.php');
            $this->assertFileDoesNotExist($basePath . '/structarmed-baseline.php');
        } finally {
            @unlink($basePath . '/-draft.php');
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFailsToGenerateBaselineWithoutOptionValueAndConfiguredBaseline(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString(
                'Error: Baseline path cannot be empty.',
                $this->withoutAnsi($output)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixesViolationsBeforeGeneratingBaseline(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 0 violations.',
                $output
            );
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
            $this->assertSame(
                <<<'PHP'
<?php

declare(strict_types=1);

return [];

PHP,
                file_get_contents($basePath . '/structarmed-baseline.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsFixedCountWhenGeneratingBaselineAfterFix(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                '1 violation has been fixed.',
                $this->withoutAnsi($output)
            );
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 0 violations.',
                $output
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandCanFixAndGenerateMissingConfiguredBaseline(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustDeclareMethodVisibilityRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_declare_method_visibility', new MustDeclareMethodVisibilityRule('Source'));
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 0 violations.',
                $output
            );
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
            $this->assertFileExists($basePath . '/structarmed-baseline.php');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandGeneratesBaselineFromRemainingViolationsAfterFix(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\ClassNameMustHaveSuffixRule;
use Boundwize\StructArmed\Rule\Rules\Class_\MustDeclareMethodVisibilityRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_declare_method_visibility', new MustDeclareMethodVisibilityRule('Source'))
    ->rule('source.class_name_must_have_suffix', new ClassNameMustHaveSuffixRule('Source', 'Service'));
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                'Generated baseline [structarmed-baseline.php] with 1 violation.',
                $output
            );
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );

            $baseline = file_get_contents($basePath . '/structarmed-baseline.php');

            $this->assertIsString($baseline);
            $this->assertStringContainsString("'rule' => 'source.class_name_must_have_suffix'", $baseline);
            $this->assertStringContainsString(
                "'message' => 'Class [" . Foo::class . "] must have suffix [Service]'",
                $baseline
            );
            $this->assertStringNotContainsString('source.must_declare_method_visibility', $baseline);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsBaselineGenerationFailure(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline=missing/structarmed-baseline.php',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString(
                'Error: Baseline directory [' . $basePath . '/missing] does not exist.',
                $this->withoutAnsi($output)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFiltersConfiguredBaseline(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$generateExitCode, $generateOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $generateExitCode, $generateOutput);
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandPrintsBaselineInfoOnlyWithBaselineInfoOption(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();
        $analyse  = [
            'structarmed',
            'analyse',
            '--config=' . $basePath . '/structarmed.php',
            '--no-cache',
            '--no-progress',
        ];

        try {
            file_put_contents($basePath . '/src/Bar.php', <<<'PHP'
<?php

namespace App;

class Bar
{
}

PHP);

            [, $notConfiguredOutput] = $this->runApplication([...$analyse, '--baseline-info'], $basePath);

            $this->runApplication([...$analyse, '--generate-baseline=structarmed-baseline.php'], $basePath);
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));

PHP);

            [$exitCode, $output]     = $this->runApplication([...$analyse, '--baseline-info'], $basePath);
            [, $outputWithoutOption] = $this->runApplication($analyse, $basePath);

            file_put_contents($basePath . '/src/Bar.php', <<<'PHP'
<?php

namespace App;

final class Bar
{
}

PHP);

            [$staleExitCode, $staleOutput] = $this->runApplication([...$analyse, '--baseline-info'], $basePath);
            [, $narrowedOutput]            = $this->runApplication(
                [...$analyse, 'src/Foo.php', '--baseline-info'],
                $basePath
            );
            [, $jsonOutput]                = $this->runApplication(
                [...$analyse, '--report=json', '--baseline-info'],
                $basePath
            );

            $this->assertStringContainsString(
                PHP_EOL . 'Info: Baseline: not configured.' . PHP_EOL,
                $this->withoutAnsi($notConfiguredOutput)
            );
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                PHP_EOL
                    . 'Info: Baseline [structarmed-baseline.php]: 2 violations filtered out, 0 no longer found.'
                    . PHP_EOL,
                $this->withoutAnsi($output)
            );
            $this->assertStringNotContainsString('Warning:', $output);
            $this->assertStringNotContainsString('Baseline [', $outputWithoutOption);
            $this->assertSame(0, $staleExitCode, $staleOutput);
            $this->assertStringContainsString(
                PHP_EOL
                    . 'Warning: Baseline [structarmed-baseline.php]: 1 violation filtered out, 1 no longer found.'
                    . PHP_EOL,
                $this->withoutAnsi($staleOutput)
            );
            $this->assertStringContainsString(
                PHP_EOL . 'Info: Baseline [structarmed-baseline.php]: 1 violation filtered out.' . PHP_EOL,
                $this->withoutAnsi($narrowedOutput)
            );
            $this->assertStringNotContainsString('Baseline [', $jsonOutput);

            $jsonData = json_decode($jsonOutput, true);

            $this->assertIsArray($jsonData);
            $this->assertSame(
                ['file' => 'structarmed-baseline.php', 'filtered_out' => 1, 'no_longer_found' => 1],
                $jsonData['baseline']
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFailsOnStaleBaselineOnlyWithFailOnStaleBaselineOption(): void
    {
        $basePath = $this->createProjectDirectoryWithStaleBaseline();
        $analyse  = [
            'structarmed',
            'analyse',
            '--config=' . $basePath . '/structarmed.php',
            '--no-cache',
            '--no-progress',
        ];

        try {
            [$infoOnlyExitCode]          = $this->runApplication([...$analyse, '--baseline-info'], $basePath);
            [$exitCode, $output]         = $this->runApplication(
                [...$analyse, '--fail-on-stale-baseline'],
                $basePath
            );
            [$githubExitCode]            = $this->runApplication(
                [...$analyse, '--report=github', '--fail-on-stale-baseline'],
                $basePath
            );
            [$jsonExitCode, $jsonOutput] = $this->runApplication(
                [...$analyse, '--report=json', '--fail-on-stale-baseline'],
                $basePath
            );
            // Baselined violations of the files left out cannot be told from fixed ones.
            [$narrowedExitCode]              = $this->runApplication(
                [...$analyse, 'src/Foo.php', '--fail-on-stale-baseline'],
                $basePath
            );
            [$prunedExitCode, $prunedOutput] = $this->runApplication(
                [...$analyse, '--prune-baseline', '--fail-on-stale-baseline'],
                $basePath
            );
            [$freshExitCode, $freshOutput]   = $this->runApplication(
                [...$analyse, '--fail-on-stale-baseline'],
                $basePath
            );

            $this->assertSame(0, $infoOnlyExitCode);
            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
            // The option implies the baseline info, which tells why the run failed.
            $this->assertStringContainsString(
                PHP_EOL
                    . 'Warning: Baseline [structarmed-baseline.php]: 1 violation filtered out, 1 no longer found.'
                    . PHP_EOL,
                $this->withoutAnsi($output)
            );
            $this->assertSame(1, $githubExitCode);
            $this->assertSame(1, $jsonExitCode, $jsonOutput);

            $jsonData = json_decode($jsonOutput, true);

            $this->assertIsArray($jsonData);
            $this->assertSame(
                ['file' => 'structarmed-baseline.php', 'filtered_out' => 1, 'no_longer_found' => 1],
                $jsonData['baseline']
            );
            $this->assertSame(0, $narrowedExitCode);
            $this->assertSame(0, $prunedExitCode, $prunedOutput);
            $this->assertSame(0, $freshExitCode, $freshOutput);
            $this->assertStringContainsString(
                PHP_EOL
                    . 'Info: Baseline [structarmed-baseline.php]: 1 violation filtered out, 0 no longer found.'
                    . PHP_EOL,
                $this->withoutAnsi($freshOutput)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandPrunesStaleBaselineEntriesWithoutAddingNewViolations(): void
    {
        $basePath = $this->createProjectDirectoryWithStaleBaseline();
        $analyse  = [
            'structarmed',
            'analyse',
            '--config=' . $basePath . '/structarmed.php',
            '--no-cache',
            '--no-progress',
        ];

        try {
            // A new violation, which --generate-baseline would accept into the baseline.
            file_put_contents($basePath . '/src/Baz.php', <<<'PHP'
<?php

namespace App;

class Baz
{
}

PHP);

            $staleBaseline = (string) file_get_contents($basePath . '/structarmed-baseline.php');

            [$exitCode, $output] = $this->runApplication([...$analyse, '--prune-baseline'], $basePath);
            $prunedBaseline      = (string) file_get_contents($basePath . '/structarmed-baseline.php');

            [, $secondOutput] = $this->runApplication(
                [...$analyse, '--prune-baseline', '--baseline-info'],
                $basePath
            );

            // The info line tells what the baseline held before the prune.
            file_put_contents($basePath . '/structarmed-baseline.php', $staleBaseline);

            [, $infoOutput] = $this->runApplication(
                [...$analyse, '--prune-baseline', '--baseline-info'],
                $basePath
            );
            [, $jsonOutput] = $this->runApplication(
                [...$analyse, '--prune-baseline', '--report=json'],
                $basePath
            );

            // The new violation still fails the run.
            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('Class [App\Baz] must be declared final', $output);
            $this->assertStringEndsWith(
                PHP_EOL
                    . 'Info: Pruned baseline [structarmed-baseline.php]: 1 violation no longer found removed.'
                    . PHP_EOL,
                $this->withoutAnsi($output)
            );
            $this->assertSame(<<<'PHP'
<?php

declare(strict_types=1);

return [
    [
        'rule' => 'source.must_be_final',
        'message' => 'Class [App\Foo] must be declared final',
        'file' => 'src/Foo.php',
        'class' => 'App\Foo',
        'layer' => 'Source',
    ],
];

PHP, $prunedBaseline);
            $this->assertStringEndsWith(
                PHP_EOL
                    . 'Info: Baseline [structarmed-baseline.php]: 1 violation filtered out, 0 no longer found.'
                    . PHP_EOL . PHP_EOL
                    . 'Info: Pruned baseline [structarmed-baseline.php]: 0 violations no longer found removed.'
                    . PHP_EOL,
                $this->withoutAnsi($secondOutput)
            );
            $this->assertStringEndsWith(
                PHP_EOL
                    . 'Warning: Baseline [structarmed-baseline.php]: 1 violation filtered out, 1 no longer found.'
                    . PHP_EOL . PHP_EOL
                    . 'Info: Pruned baseline [structarmed-baseline.php]: 1 violation no longer found removed.'
                    . PHP_EOL,
                $this->withoutAnsi($infoOutput)
            );
            $this->assertStringNotContainsString('Pruned baseline', $jsonOutput);
            $this->assertIsArray(json_decode($jsonOutput, true));
            $this->assertSame($prunedBaseline, file_get_contents($basePath . '/structarmed-baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRejectsPruneBaselineItCannotApply(): void
    {
        $basePath = $this->createProjectDirectoryWithStaleBaseline();
        $analyse  = [
            'structarmed',
            'analyse',
            '--config=' . $basePath . '/structarmed.php',
            '--no-cache',
            '--no-progress',
            '--prune-baseline',
        ];
        $baseline = (string) file_get_contents($basePath . '/structarmed-baseline.php');

        try {
            [$generateExitCode, $generateOutput] = $this->runApplication(
                [...$analyse, '--generate-baseline=structarmed-baseline.php'],
                $basePath
            );
            [$narrowedExitCode, $narrowedOutput] = $this->runApplication([...$analyse, 'src/Foo.php'], $basePath);

            // A read-only baseline file cannot be rewritten.
            chmod($basePath . '/structarmed-baseline.php', 0444);
            set_error_handler(static fn(): bool => true);

            try {
                [$readOnlyExitCode, $readOnlyOutput] = $this->runApplication($analyse, $basePath);
            } finally {
                restore_error_handler();
                chmod($basePath . '/structarmed-baseline.php', 0644);
            }

            $untouchedBaseline = file_get_contents($basePath . '/structarmed-baseline.php');

            unlink($basePath . '/structarmed-baseline.php');
            [$missingExitCode, $missingOutput] = $this->runApplication($analyse, $basePath);

            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->layer('Source', 'src/');

PHP);
            [$notConfiguredExitCode, $notConfiguredOutput] = $this->runApplication($analyse, $basePath);

            $this->assertSame(1, $generateExitCode);
            $this->assertSame(
                'Error: --prune-baseline and --generate-baseline cannot be used together.' . PHP_EOL,
                $this->withoutAnsi($generateOutput)
            );
            $this->assertSame(1, $narrowedExitCode);
            $this->assertSame(
                'Error: --prune-baseline needs a full analysis, it cannot be used with paths.' . PHP_EOL,
                $this->withoutAnsi($narrowedOutput)
            );
            $this->assertSame(1, $readOnlyExitCode);
            $this->assertSame(
                'Error: Could not write baseline file [structarmed-baseline.php].' . PHP_EOL,
                $this->withoutAnsi($readOnlyOutput)
            );
            $this->assertSame($baseline, $untouchedBaseline);
            $this->assertSame(1, $missingExitCode);
            $this->assertSame(
                'Error: Baseline file [structarmed-baseline.php] does not exist.' . PHP_EOL,
                $this->withoutAnsi($missingOutput)
            );
            $this->assertSame(1, $notConfiguredExitCode);
            $this->assertSame(
                'Error: --prune-baseline needs a baseline configured with ->baseline().' . PHP_EOL,
                $this->withoutAnsi($notConfiguredOutput)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFiltersPathDependentBaselineFromDifferentBasePath(): void
    {
        $sourceBasePath = $this->createProjectDirectory();
        $targetBasePath = $this->createProjectDirectory();
        $config         = <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\File\Psr1PhpTagsRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('psr1.php_tags', new Psr1PhpTagsRule(['src/']));
PHP;

        try {
            $source = '<? echo "x";';

            file_put_contents($sourceBasePath . '/src/template.php', $source);
            file_put_contents($targetBasePath . '/src/template.php', $source);
            file_put_contents($sourceBasePath . '/structarmed.php', $config);
            file_put_contents(
                $targetBasePath . '/structarmed.php',
                str_replace(
                    "    ->rule('psr1.php_tags', new Psr1PhpTagsRule(['src/']));",
                    "    ->baseline('structarmed-baseline.php')\n"
                    . "    ->rule('psr1.php_tags', new Psr1PhpTagsRule(['src/']));",
                    $config
                )
            );

            [$generateExitCode, $generateOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $sourceBasePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $sourceBasePath
            );

            $this->assertSame(0, $generateExitCode, $generateOutput);

            file_put_contents(
                $targetBasePath . '/structarmed-baseline.php',
                (string) file_get_contents($sourceBasePath . '/structarmed-baseline.php')
            );

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $targetBasePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $targetBasePath
            );

            $this->assertStringContainsString(
                "'message' => 'File [src/template.php] must use only <?php and <?= PHP tags'",
                (string) file_get_contents($sourceBasePath . '/structarmed-baseline.php')
            );
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
        } finally {
            $this->removeTempDirectory($sourceBasePath);
            $this->removeTempDirectory($targetBasePath);
        }
    }

    public function testAnalyseCommandWarnsWithoutBlockingWhenConfiguredBaselineIsMissing(): void
    {
        $basePath = $this->createProjectDirectory();

        try {
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->baseline('missing-baseline.php');
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
            $this->assertStringContainsString(
                'Baseline file [missing-baseline.php] does not exist, '
                    . 'violations are reported without baseline filtering.',
                $output
            );
            $this->assertStringNotContainsString('Error:', $this->withoutAnsi($output));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsViolationsWhenConfiguredBaselineIsMissingExceptForJsonReport(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->baseline('missing-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            [$jsonExitCode, $jsonOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--report=json',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('source.must_be_final', $output);
            $this->assertStringContainsString(
                'Baseline file [missing-baseline.php] does not exist',
                $this->withoutAnsi($output)
            );
            $this->assertSame(1, $jsonExitCode, $jsonOutput);
            $this->assertSame(
                'Error: Baseline file [missing-baseline.php] does not exist.' . PHP_EOL,
                $this->withoutAnsi($jsonOutput)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsConfiguredBaselineFailureBeforeFix(): void
    {
        $basePath = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();

        try {
            file_put_contents($basePath . '/structarmed-baseline.php', "<?php return 'invalid';");
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustDeclareMethodVisibilityRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_declare_method_visibility', new MustDeclareMethodVisibilityRule('Source'));
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString(
                'Error: Baseline file [structarmed-baseline.php] must return an array.',
                $this->withoutAnsi($output)
            );
            $this->assertStringContainsString(
                '    function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsConfiguredBaselineFailureAfterFix(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            file_put_contents($basePath . '/structarmed-baseline.php', '<?php return [];');
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule(
        'source.fixable_failure',
        new class (__DIR__ . '/structarmed-baseline.php') implements RuleInterface, FixableInterface {
        public function __construct(private readonly string $baselineFile)
        {
        }

        public function appliesTo(ClassNode $classNode): bool
        {
            return true;
        }

        public function evaluate(ClassNode $classNode): ?RuleViolation
        {
            return new RuleViolation(
                message:   'Fixable failure',
                file:      $classNode->file,
                line:      $classNode->line,
                className: $classNode->className,
                layer:     $classNode->layer,
                ruleKey:   'source.fixable_failure',
            );
        }

        public function fix(RuleViolation $ruleViolation): bool
        {
            file_put_contents($this->baselineFile, "<?php return 'invalid';");

            return true;
        }
    }
    );
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--fix',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString(
                'Error: Baseline file [structarmed-baseline.php] must return an array.',
                $this->withoutAnsi($output)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandAcceptsSeparateReportOption(): void
    {
        $basePath = $this->createProjectDirectory();

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--report', 'json'],
                $basePath
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertJson($output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandDisablesParallel(): void
    {
        $basePath = $this->createProjectDirectory();

        // Add multiple files so parallel would normally be triggered
        file_put_contents($basePath . '/src/Foo.php', '<?php namespace App; final class Foo {}');
        file_put_contents($basePath . '/src/Bar.php', '<?php namespace App; final class Bar {}');

        $progress = new class implements ProgressHandlerInterface {
            public int $fileCount = 0;

            public function start(int $total): void
            {
            }

            public function advance(string $file): void
            {
                $this->fileCount++;
            }

            public function finish(): void
            {
            }
        };

        try {
            [$exitCode, $output] = $this->runAnalyseCommand(
                [
                    'src',
                    '--config=' . $basePath . '/structarmed.php',
                    '--disable-parallel',
                    '--clear-cache',
                ],
                $basePath,
                $progress
            );

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('No violations found', $output);
            // Both files were processed sequentially through the progress handler
            $this->assertSame(2, $progress->fileCount);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandCanAnalyseSingleFile(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    'src/Foo.php',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('violation', $output);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandAnalysesDirectoryNamedAfterHelpOption(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        mkdir($basePath . '/-h');
        mkdir($basePath . '/--help');

        try {
            foreach (['-h', '--help'] as $helpOption) {
                [$exitCode, $output] = $this->runApplication(
                    ['structarmed', 'analyse', $helpOption, '--no-progress'],
                    $basePath
                );

                // The violation in src/ stays out, since only the named directory is scanned.
                $this->assertSame(0, $exitCode, $output);
                $this->assertStringContainsString('No violations found', $output);
                $this->assertStringNotContainsString('Usage:', $output);
            }
        } finally {
            rmdir($basePath . '/-h');
            rmdir($basePath . '/--help');
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandTakesFileNamedAfterHelpOptionAsScanPath(): void
    {
        $basePath = $this->createTempDirectory();

        file_put_contents($basePath . '/-h', '');
        file_put_contents($basePath . '/--help', '');

        try {
            foreach (['-h', '--help'] as $helpOption) {
                [$exitCode, $output] = $this->runApplication(['structarmed', 'analyse', $helpOption], $basePath);

                // The file wins over the help, and is then rejected like any other non-PHP scan path.
                $this->assertSame(1, $exitCode, $output);
                $this->assertStringContainsString(
                    'Error: path [' . $helpOption . '] is not analysable.',
                    $this->withoutAnsi($output)
                );
            }
        } finally {
            unlink($basePath . '/-h');
            unlink($basePath . '/--help');
            rmdir($basePath);
        }
    }

    public function testAnalyseCommandRejectsNonPhpFileScanPath(): void
    {
        $basePath   = $this->createTempDirectory();
        $readmePath = $basePath . '/readme.md';

        file_put_contents($readmePath, '# Readme');

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', 'readme.md'],
                $basePath
            );

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString(
                'Error: path [readme.md] is not analysable. '
                    . 'Expected a directory, a .php file, or the project composer.json.',
                $this->withoutAnsi($output)
            );
        } finally {
            unlink($readmePath);
            rmdir($basePath);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOptionConflictingWithNoBaseline(): iterable
    {
        yield 'generate baseline' => ['--generate-baseline'];
        yield 'prune baseline' => ['--prune-baseline'];
        yield 'baseline info' => ['--baseline-info'];
        yield 'fail on stale baseline' => ['--fail-on-stale-baseline'];
    }

    #[DataProvider('provideOptionConflictingWithNoBaseline')]
    public function testAnalyseCommandRejectsNoBaselineWithOtherBaselineOption(string $conflictingOption): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            [$exitCode, $output] = $this->runApplication(
                ['structarmed', 'analyse', '--no-progress', '--no-baseline', $conflictingOption],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertSame(
                sprintf('Error: --no-baseline and %s cannot be used together.', $conflictingOption) . PHP_EOL,
                $this->withoutAnsi($output)
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandReportsBaselinedViolationsWithNoBaselineOption(): void
    {
        $basePath     = $this->createProjectDirectoryWithViolation();
        $baselineFile = $basePath . '/structarmed-baseline.php';

        try {
            [$generateExitCode, $generateOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

            $baselineContent = (string) file_get_contents($baselineFile);

            [$baselinedExitCode, $baselinedOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                ],
                $basePath
            );

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--no-baseline',
                ],
                $basePath
            );

            [$jsonExitCode, $jsonOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--report=json',
                    '--no-baseline',
                ],
                $basePath
            );

            $this->assertSame(0, $generateExitCode, $generateOutput);
            $this->assertSame(0, $baselinedExitCode, $baselinedOutput);
            $this->assertStringContainsString('No violations found', $baselinedOutput);

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('source.must_be_final', $output);
            $this->assertStringNotContainsString('Warning:', $this->withoutAnsi($output));

            $this->assertSame(1, $jsonExitCode, $jsonOutput);
            $this->assertJson($jsonOutput);
            $this->assertStringContainsString('source.must_be_final', $jsonOutput);

            $this->assertSame($baselineContent, file_get_contents($baselineFile));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandIgnoresMissingConfiguredBaselineWithNoBaselineOption(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->baseline('missing-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                    '--no-baseline',
                ],
                $basePath
            );

            [$jsonExitCode, $jsonOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--report=json',
                    '--no-baseline',
                ],
                $basePath
            );

            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('source.must_be_final', $output);
            $this->assertStringNotContainsString('missing-baseline.php', $output);

            $this->assertSame(1, $jsonExitCode, $jsonOutput);
            $this->assertJson($jsonOutput);
            $this->assertStringContainsString('source.must_be_final', $jsonOutput);
            $this->assertStringNotContainsString('missing-baseline.php', $jsonOutput);
            $this->assertFileDoesNotExist($basePath . '/missing-baseline.php');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandFixesBaselinedViolationsWithNoBaselineOption(): void
    {
        $basePath     = $this->createProjectDirectoryWithImplicitMethodVisibilityViolation();
        $baselineFile = $basePath . '/structarmed-baseline.php';

        try {
            [$generateExitCode, $generateOutput] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--no-progress',
                    '--generate-baseline=structarmed-baseline.php',
                ],
                $basePath
            );

            file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustDeclareMethodVisibilityRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_declare_method_visibility', new MustDeclareMethodVisibilityRule('Source'));
PHP);

            $baselineContent = (string) file_get_contents($baselineFile);

            [$exitCode, $output] = $this->runApplication(
                [
                    'structarmed',
                    'analyse',
                    '--config=' . $basePath . '/structarmed.php',
                    '--clear-cache',
                    '--no-progress',
                    '--no-baseline',
                    '--fix',
                ],
                $basePath
            );

            $this->assertSame(0, $generateExitCode, $generateOutput);
            $this->assertStringContainsString('source.must_declare_method_visibility', $baselineContent);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('1 violation has been fixed.', $this->withoutAnsi($output));
            $this->assertStringContainsString(
                '    public function handle(): void',
                (string) file_get_contents($basePath . '/src/Foo.php')
            );
            $this->assertSame($baselineContent, file_get_contents($baselineFile));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testAnalyseCommandRunsAsUsualWithNoBaselineOptionAndNoConfiguredBaseline(): void
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        try {
            $arguments = ['structarmed', 'analyse', '--config=' . $basePath . '/structarmed.php', '--no-progress'];

            [$plainExitCode, $plainOutput] = $this->runApplication($arguments, $basePath);
            [$exitCode, $output]           = $this->runApplication([...$arguments, '--no-baseline'], $basePath);

            $this->assertSame(1, $plainExitCode, $plainOutput);
            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('source.must_be_final', $output);
            $this->assertStringNotContainsString('Warning:', $this->withoutAnsi($output));
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testInternalWorkerRoutesDelegatestoAnalysisNodeWorker(): void
    {
        $inputFile  = (string) tempnam(sys_get_temp_dir(), 'structarmed-worker-input-');
        $outputFile = (string) tempnam(sys_get_temp_dir(), 'structarmed-worker-output-');

        file_put_contents($inputFile, serialize([
            'basePath'      => sys_get_temp_dir(),
            'layers'        => [],
            'layerPatterns' => [],
            'files'         => [],
            'emitProgress'  => false,
        ]));

        try {
            [$exitCode] = $this->runApplication(['structarmed', '--internal-worker', $inputFile, $outputFile]);

            $this->assertSame(0, $exitCode);
        } finally {
            @unlink($inputFile);
            @unlink($outputFile);
        }
    }

    /**
     * @param list<string> $argv
     * @return array{int, string}
     */
    private function runApplication(array $argv, ?string $basePath = null): array
    {
        ob_start();
        $exitCode = (new StructArmedApplication())->run($argv, $basePath);
        $output   = ob_get_contents();
        ob_end_clean();

        return [$exitCode, (string) $output];
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runAnalyseCommand(
        array $arguments,
        string $basePath,
        ProgressHandlerInterface $progressHandler
    ): array {
        ob_start();
        $exitCode = (new AnalyseCommand($progressHandler))->run($arguments, $basePath);
        $output   = ob_get_contents();
        ob_end_clean();

        return [$exitCode, (string) $output];
    }

    private function createProjectDirectory(): string
    {
        $basePath = $this->createTempDirectory();
        mkdir($basePath . '/src');
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define();
PHP);

        return $basePath;
    }

    private function createProjectDirectoryWithMissingComposerPsr4Path(): string
    {
        $basePath = $this->createTempDirectory();
        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "src/",
            "Missing\\": "missing/"
        }
    }
}
JSON);
        mkdir($basePath . '/src');
        mkdir($basePath . '/nested');
        file_put_contents($basePath . '/nested/composer.json', '{}');
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
    ->withPreset(Preset::PSR4(sourcePaths: ['src/']));
PHP);

        return $basePath;
    }

    private function createProjectDirectoryWithMissingComposerPsr4PathInList(): string
    {
        $basePath = $this->createTempDirectory();
        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": ["src/", "missing/"]
        }
    }
}
JSON);
        mkdir($basePath . '/src');
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
    ->withPreset(Preset::PSR4(sourcePaths: ['src/']));
PHP);

        return $basePath;
    }

    private function createProjectDirectoryWithViolation(): string
    {
        $basePath = $this->createProjectDirectory();

        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
<?php

namespace App;

class Foo
{
}
PHP);

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));
PHP);

        return $basePath;
    }

    /**
     * A project whose baseline holds two violations: the one of the Foo class,
     * still there, and the one of the Bar class, fixed since.
     */
    private function createProjectDirectoryWithStaleBaseline(): string
    {
        $basePath = $this->createProjectDirectoryWithViolation();

        file_put_contents($basePath . '/src/Bar.php', <<<'PHP'
<?php

namespace App;

final class Bar
{
}

PHP);
        file_put_contents($basePath . '/structarmed-baseline.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    [
        'rule' => 'source.must_be_final',
        'message' => 'Class [App\Foo] must be declared final',
        'file' => 'src/Foo.php',
        'class' => 'App\Foo',
        'layer' => 'Source',
    ],
    [
        'rule' => 'source.must_be_final',
        'message' => 'Class [App\Bar] must be declared final',
        'file' => 'src/Bar.php',
        'class' => 'App\Bar',
        'layer' => 'Source',
    ],
];

PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->layer('Source', 'src/')
    ->rule('source.must_be_final', new MustBeFinalRule('Source'));

PHP);

        return $basePath;
    }

    private function createProjectDirectoryWithNonFixableViolation(): string
    {
        $basePath = $this->createProjectDirectory();

        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
<?php

namespace App;

class Foo
{
}
PHP);

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\ClassNameMustHaveSuffixRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.class_name_must_have_suffix', new ClassNameMustHaveSuffixRule('Source', 'Service'));
PHP);

        return $basePath;
    }

    private function createProjectDirectoryWithImplicitMethodVisibilityViolation(?string $source = null): string
    {
        $basePath = $this->createProjectDirectory();

        file_put_contents($basePath . '/src/Foo.php', $source ?? <<<'PHP'
<?php

namespace App;

class Foo
{
    function handle(): void
    {
    }
}
PHP);

        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustDeclareMethodVisibilityRule;

return Architecture::define()
    ->layer('Source', 'src/')
    ->rule('source.must_declare_method_visibility', new MustDeclareMethodVisibilityRule('Source'));
PHP);

        return $basePath;
    }

    private function createTempDirectory(): string
    {
        $basePath = sys_get_temp_dir() . '/structarmed-cli-' . bin2hex(random_bytes(6));
        mkdir($basePath);

        return $basePath;
    }

    private function expectedConfig(string $presetConfig): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
{$presetConfig}

PHP;
    }

    private function removeTempDirectory(string $basePath): void
    {
        (new AnalysisResultCache($basePath, new FileHashProvider()))->clear();

        if (file_exists($basePath . '/structarmed.php')) {
            unlink($basePath . '/structarmed.php');
        }

        if (file_exists($basePath . '/structarmed-custom.php')) {
            unlink($basePath . '/structarmed-custom.php');
        }

        if (file_exists($basePath . '/tools/structarmed/structarmed.php')) {
            unlink($basePath . '/tools/structarmed/structarmed.php');
        }

        if (file_exists($basePath . '/structarmed-baseline.php')) {
            unlink($basePath . '/structarmed-baseline.php');
        }

        if (file_exists($basePath . '/composer.json')) {
            unlink($basePath . '/composer.json');
        }

        if (file_exists($basePath . '/nested/composer.json')) {
            unlink($basePath . '/nested/composer.json');
        }

        foreach (glob($basePath . '/var/cache/structarmed/*.json') ?: [] as $cacheFile) {
            unlink($cacheFile);
        }

        foreach (glob($basePath . '/src/*.php') ?: [] as $sourceFile) {
            unlink($sourceFile);
        }

        foreach (glob($basePath . '/src/Exception/*.php') ?: [] as $sourceFile) {
            unlink($sourceFile);
        }

        if (is_dir($basePath . '/src/Exception')) {
            rmdir($basePath . '/src/Exception');
        }

        if (is_dir($basePath . '/src/Domain')) {
            rmdir($basePath . '/src/Domain');
        }

        if (is_dir($basePath . '/src')) {
            rmdir($basePath . '/src');
        }

        if (is_dir($basePath . '/var/cache/structarmed')) {
            rmdir($basePath . '/var/cache/structarmed');
        }

        if (is_dir($basePath . '/var/cache')) {
            rmdir($basePath . '/var/cache');
        }

        if (is_dir($basePath . '/var')) {
            rmdir($basePath . '/var');
        }

        if (is_dir($basePath . '/nested')) {
            rmdir($basePath . '/nested');
        }

        if (is_dir($basePath . '/tools/structarmed')) {
            rmdir($basePath . '/tools/structarmed');
        }

        if (is_dir($basePath . '/tools')) {
            rmdir($basePath . '/tools');
        }

        if (is_dir($basePath)) {
            rmdir($basePath);
        }
    }
}
