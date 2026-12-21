<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Cli\AnalyseCommand;
use Boundwize\StructArmed\Cli\ClearCacheCommand;
use Boundwize\StructArmed\Cli\HelpCommand;
use Boundwize\StructArmed\Cli\InitCommand;
use Boundwize\StructArmed\Cli\InspectBaselineCommand;
use Boundwize\StructArmed\Cli\StructArmedApplication;
use Boundwize\StructArmed\Cli\Usage;
use Boundwize\StructArmed\Version;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function ob_end_clean;
use function ob_get_contents;
use function ob_start;
use function sprintf;

use const PHP_EOL;

#[CoversClass(AnalyseCommand::class)]
#[CoversClass(ClearCacheCommand::class)]
#[CoversClass(HelpCommand::class)]
#[CoversClass(InitCommand::class)]
#[CoversClass(InspectBaselineCommand::class)]
#[CoversClass(StructArmedApplication::class)]
#[CoversClass(Usage::class)]
#[CoversClass(Version::class)]
final class StructArmedApplicationCommandRoutingTest extends TestCase
{
    use ColorTestCaseTrait;

    private const BASE_PATH = '/structarmed-test-project';

    public function testApplicationPrintsUsageWithoutCommand(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed']);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('structarmed --version', $output);
        $this->assertStringContainsString(
            'structarmed init [--preset=ddd|mvc|psr4|psr1|psr12|per|psr15|yagni|codequality|stability|enum|solid|kiss'
            . '|all]',
            $output
        );
        $this->assertStringContainsString('structarmed analyse|analyze', $output);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function helpOptionProvider(): iterable
    {
        yield 'long option' => [['--help']];
        yield 'short option' => [['-h']];
        yield 'long option after analyse' => [['analyse', '--help']];
        yield 'short option after analyse' => [['analyse', '-h']];
        yield 'after analyze scan path and options' => [['analyze', 'src', '--no-progress', '-h']];
        yield 'before analyse' => [['--help', 'analyse']];
        yield 'after init' => [['init', '--help']];
        yield 'after inspect-baseline' => [['inspect-baseline', '--help']];
        yield 'after append' => [['append', '--preset=psr4', '-h']];
        yield 'after clear cache' => [['--clear-cache', '--help']];
        yield 'after clear cache command' => [['clear-cache', '--help']];
        yield 'after graph' => [['graph', '--help']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('helpOptionProvider')]
    public function testApplicationPrintsUsageForHelpOption(array $arguments): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', ...$arguments], self::BASE_PATH);

        $this->assertSame(0, $exitCode);
        $this->assertSame(Usage::render(), $output);
    }

    public function testApplicationPrintsVersion(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', '--version']);

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            sprintf("StructArmed %s\n", Version::current()),
            $output
        );
    }

    public function testApplicationRejectsUnknownCommand(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'unknown']);

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            'Error: Unknown command: unknown' . PHP_EOL . PHP_EOL . Usage::render(),
            $this->withoutAnsi($output)
        );
    }

    public function testApplicationReportsInvalidClearCacheConfig(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', '--clear-cache', '--config=' . self::BASE_PATH . '/missing.php'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('StructArmed config file not found', $output);
    }

    public function testApplicationRejectsUnknownClearCacheOption(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', '--clear-cache', '--bad-option']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Unknown option: --bad-option', $output);
    }

    public function testApplicationRejectsMissingClearCacheBasePath(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', '--clear-cache', '--basepath', 'missing'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: base path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testApplicationAcceptsOptionsBeforeClearCacheCommand(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', '--basepath=missing', '--clear-cache'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: base path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testApplicationAcceptsOptionsBeforeClearCacheCommandName(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', '--basepath=missing', 'clear-cache'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: base path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testApplicationAcceptsShortClearCacheBasePathOption(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', '--clear-cache', '-d=missing'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: base path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testInitCommandRejectsUnknownOption(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'init', '--bad-option'], self::BASE_PATH);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Unknown option: --bad-option', $output);
    }

    public function testInitCommandRejectsInvalidPreset(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'init', '--preset=unknown'], self::BASE_PATH);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid preset: unknown', $output);
    }

    public function testAnalyseCommandRejectsInvalidReportType(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'analyse', '--report=xml'], self::BASE_PATH);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid report type: xml', $output);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function conflictingCacheOptionsProvider(): iterable
    {
        yield 'analyse no-cache first' => [['analyse', '--no-cache', '--clear-cache']];
        yield 'analyse clear-cache first' => [['analyse', '--clear-cache', '--no-cache']];
        yield 'analyze no-cache first' => [['analyze', '--no-cache', '--clear-cache']];
        yield 'analyze clear-cache first' => [['analyze', '--clear-cache', '--no-cache']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('conflictingCacheOptionsProvider')]
    public function testRejectsConflictingCacheOptionsBeforeLoadingConfig(array $arguments): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', ...$arguments, '--config=' . self::BASE_PATH . '/missing.php'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            'Error: --no-cache and --clear-cache cannot be used together.' . PHP_EOL,
            $this->withoutAnsi($output)
        );
    }

    public function testAnalyseCommandRejectsUnknownOption(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'analyse', '--bad-option'], self::BASE_PATH);

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            'Error: Unknown option: --bad-option' . PHP_EOL . PHP_EOL . Usage::render(),
            $this->withoutAnsi($output)
        );
    }

    public function testAnalyseCommandRejectsMissingScanPath(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'analyse', 'missing'], self::BASE_PATH);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testAnalyseCommandRejectsMissingBasePath(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'analyse', '--basepath=missing'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: base path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testAnalyseCommandAcceptsShortBasePathOption(): void
    {
        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'analyse', '-d', 'missing'],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(
            'Error: base path [missing] not found.',
            $this->withoutAnsi($output)
        );
    }

    public function testAnalyseCommandAcceptsAbsoluteScanPath(): void
    {
        [$exitCode, $output] = $this->runApplication(
            [
                'structarmed',
                'analyse',
                __DIR__,
                '--config=' . self::BASE_PATH . '/missing.php',
            ],
            self::BASE_PATH
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('StructArmed config file not found', $output);
    }

    public function testAnalyseCommandReportsMissingConfig(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'analyse'], self::BASE_PATH);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Could not find a structarmed.php config file', $output);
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
}
