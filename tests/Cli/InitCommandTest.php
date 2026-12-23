<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function chdir;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function implode;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

use const PHP_BINARY;

final class InitCommandTest extends TestCase
{
    use ColorTestCaseTrait;

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function presetProvider(): iterable
    {
        yield 'default' => [
            [],
            '    ->withPreset(Preset::PSR4());',
        ];

        yield 'ddd' => [
            ['--preset=ddd'],
            '    ->withPreset(Preset::DDD());',
        ];

        yield 'mvc' => [
            ['--preset=mvc'],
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
    public function testInitGeneratesConfigForPreset(array $arguments, string $expectedPreset): void
    {
        $basePath = $this->createTempDirectory();

        try {
            [$exitCode, $output] = $this->runInit($basePath, $arguments);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('Created structarmed.php', $output);
            $this->assertSame(
                $this->expectedConfig($expectedPreset),
                (string) file_get_contents($basePath . '/structarmed.php')
            );
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testInitRejectsInvalidPreset(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            [$exitCode, $output] = $this->runInit($basePath, ['--preset=unknown']);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Invalid preset: unknown', $output);
            $this->assertFileDoesNotExist($basePath . '/structarmed.php');
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testInitKeepsExistingDistConfig(): void
    {
        $basePath = $this->createTempDirectory();
        $distFile = $basePath . '/structarmed.dist.php';

        file_put_contents($distFile, '<?php');

        try {
            [$exitCode, $output] = $this->runInit($basePath, []);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString(
                "structarmed.dist.php already exists, use `append` instead\n\n"
                . 'vendor/bin/structarmed append --preset=psr4',
                $output
            );
            $this->assertFileDoesNotExist($basePath . '/structarmed.php');
        } finally {
            unlink($distFile);
            $this->removeTempDirectory($basePath);
        }
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runInit(string $basePath, array $arguments): array
    {
        $previousDirectory = getcwd();
        $output            = [];
        $exitCode          = 0;
        $command           = sprintf(
            '%s %s init %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 2) . '/bin/structarmed.php'),
            implode(' ', array_map(escapeshellarg(...), $arguments))
        );

        chdir($basePath);

        try {
            exec($command . ' 2>&1', $output, $exitCode);
        } finally {
            chdir((string) $previousDirectory);
        }

        return [$exitCode, implode("\n", $output)];
    }

    private function createTempDirectory(): string
    {
        $basePath = sys_get_temp_dir() . '/structarmed-init-' . bin2hex(random_bytes(6));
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
        if (file_exists($basePath . '/structarmed.php')) {
            unlink($basePath . '/structarmed.php');
        }

        if (is_dir($basePath)) {
            rmdir($basePath);
        }
    }
}
