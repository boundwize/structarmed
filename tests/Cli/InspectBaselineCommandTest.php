<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Cli\InspectBaselineCommand;
use Boundwize\StructArmed\Cli\StructArmedApplication;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function ob_get_clean;
use function ob_start;

use const DIRECTORY_SEPARATOR;

#[CoversClass(InspectBaselineCommand::class)]
final class InspectBaselineCommandTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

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

    private function makeProject(?string $config = null, ?string $basePath = null): string
    {
        $basePath ??= $this->makeTemporaryDirectory('structarmed-baseline');

        file_put_contents($basePath . '/structarmed.php', $config ?? <<<'PHP'
            <?php

            declare(strict_types=1);

            use Boundwize\StructArmed\Architecture;

            return Architecture::define() 
                ->layer('Domain', 'src/Domain/')
                ->layer('Application', 'src/Application/')
                ->layer('Infrastructure', 'src/Infrastructure/')
                ->layer('Presentation', 'src/Presentation/')
                ->ruleset([
                    'Domain'         => [],
                    'Application'    => ['+Domain', 'Infrastructure', 'Presentation'],
                    'Infrastructure' => ['+Domain', 'Application'],
                    'Presentation'   => ['+Domain', 'Application', 'Infrastructure'],
                ])
                ->baseline(__DIR__ . '/structarmed-baseline.php')
            ;

            PHP);

        return $basePath;
    }

    public function testInspectBaselineCommandWithoutBaselineFile(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-baseline');

        [$exitCode, $output] = $this->runApplication(['structarmed', 'inspect-baseline'], $this->makeProject(basePath: $basePath));

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString(
            'Baseline path [' . $basePath . DIRECTORY_SEPARATOR . 'structarmed-baseline.php] not found.',
            $output
        );
    }

    public function testInspectBaselineCommandWithoutViolations(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-baseline');

        file_put_contents($basePath . '/structarmed-baseline.php', '<?php return [];');

        [$exitCode, $output] = $this->runApplication(['structarmed', 'inspect-baseline'], $this->makeProject(basePath: $basePath));

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString(
            'No violations found into baseline path [' . $basePath . DIRECTORY_SEPARATOR . 'structarmed-baseline.php]',
            $output
        );
    }
}
