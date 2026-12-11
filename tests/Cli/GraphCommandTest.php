<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Cli\GraphCommand;
use Boundwize\StructArmed\Cli\StructArmedApplication;
use Boundwize\StructArmed\Cli\Usage;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function ob_get_clean;
use function ob_start;

#[CoversClass(GraphCommand::class)]
#[CoversClass(StructArmedApplication::class)]
#[CoversClass(Usage::class)]
final class GraphCommandTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const HEADER = <<<'MERMAID'
        flowchart LR
            %% Box: a layer. A rounded box is a layer the ruleset does not restrict.
            %% Link: the layer may depend on the other one.
            %% Thick link: it may also depend on everything the other one may depend on.

        MERMAID;

    private const GRAPH = self::HEADER . <<<'MERMAID'
            Http["Http"]
            Domain["Domain"]
            layer_2["legacy #quot;code#quot;"]
            Vendor(["Vendor"])
            Undefined(["Undefined"])
            Http ==> Domain
            Http --> Undefined
            Domain --> layer_2

        MERMAID;

    public function testPrintsLayersAndWhatTheRulesetAllows(): void
    {
        [$exitCode, $output] = $this->runApplication(['structarmed', 'graph'], $this->makeProject());

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(self::GRAPH, $output);
    }

    public function testPrintsUnrestrictedLayersWithoutRuleset(): void
    {
        $basePath = $this->makeProject(<<<'PHP'
            <?php

            declare(strict_types=1);

            use Boundwize\StructArmed\Architecture;

            return Architecture::define()
                ->layer('Http', 'src/Http/')
                ->layer('7', 'src/Seven/');

            PHP);

        [$exitCode, $output] = $this->runApplication(['structarmed', 'graph'], $basePath);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(
            self::HEADER . <<<'MERMAID'
                Http(["Http"])
                layer_1(["7"])

            MERMAID,
            $output
        );
    }

    public function testAcceptsConfigAndBasePathOptions(): void
    {
        $basePath = $this->makeProject();

        foreach (
            [
                ['graph', '--config=' . $basePath . '/structarmed.php', '--basepath', $basePath],
                ['-d=' . $basePath, 'graph'],
            ] as $arguments
        ) {
            [$exitCode, $output] = $this->runApplication(['structarmed', ...$arguments], __DIR__);

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame(self::GRAPH, $output);
        }
    }

    public function testRejectsWhatItCannotRun(): void
    {
        $basePath = $this->makeProject();

        [$exitCode, $output] = $this->runApplication(['structarmed', 'graph', '--report=json'], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame("Unknown option: --report=json\n\n" . Usage::render(), $output);

        [$exitCode, $output] = $this->runApplication(['structarmed', 'graph', '-d', 'missing'], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: base path [missing] not found.\n", $output);

        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'graph', '--config=' . $basePath . '/missing.php'],
            $basePath
        );

        $this->assertSame(1, $exitCode);
        $this->assertStringStartsWith('Error: StructArmed config file not found at [', $output);
    }

    /**
     * @param list<string> $argv
     * @return array{int, string}
     */
    private function runApplication(array $argv, string $basePath): array
    {
        ob_start();
        $exitCode = (new StructArmedApplication())->run($argv, $basePath);

        return [$exitCode, (string) ob_get_clean()];
    }

    private function makeProject(?string $config = null): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-graph');

        // The 'Source' layer is a scan scope: neither it nor its links are drawn.
        // 'Vendor' is not in the ruleset, and 'Undefined' is only named by it.
        file_put_contents($basePath . '/structarmed.php', $config ?? <<<'PHP'
            <?php

            declare(strict_types=1);

            use Boundwize\StructArmed\Architecture;

            return Architecture::define()
                ->layer('Http', 'src/Http/')
                ->layer('Domain', 'src/Domain/')
                ->layer('legacy "code"', 'src/Legacy/')
                ->layer('Source', 'src/')
                ->layerPattern('Vendor', '/^Acme\\\\/')
                ->ruleset([
                    'Http'          => ['+Domain', 'Undefined'],
                    'Domain'        => ['legacy "code"', 'Source'],
                    'legacy "code"' => [],
                    'Source'        => ['Domain'],
                ]);

            PHP);

        return $basePath;
    }
}
