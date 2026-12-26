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
    use ColorTestCaseTrait;
    use TemporaryDirectoryCleanupTrait;

    private const EXIT_CODE_OK    = 0;
    private const EXIT_CODE_ERROR = 1;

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
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define() 
    ->layer('Domain', 'src/Domain/')
    ->layer('Application', 'src/Application/')
    ->layer('Infrastructure', 'src/Infrastructure/')
    ->layer('Presentation', 'src/Presentation/')
    ->withPreset(Preset::DDD())
    ->baseline(__DIR__ . '/structarmed-baseline.php')
;

PHP);

        return $basePath;
    }

    public function testCommandWithoutBaselineFile(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-baseline');

        $baselinePath = $basePath . DIRECTORY_SEPARATOR . 'structarmed-baseline.php';

        $this->expectOutputString(<<<OUT
Error: Baseline path [$baselinePath] not found.

OUT);

        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'inspect-baseline'],
            $this->makeProject(basePath: $basePath)
        );

        $this->assertSame(self::EXIT_CODE_ERROR, $exitCode);
        echo $this->withoutAnsi($output);
    }

    public function testCommandWithoutViolationsFound(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-baseline');

        $baselinePath = $basePath . DIRECTORY_SEPARATOR . 'structarmed-baseline.php';

        file_put_contents($baselinePath, '<?php return [];');

        $this->expectOutputString(<<<OUT
Warning: No violations found into baseline path [$baselinePath]
OUT);

        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'inspect-baseline'],
            $this->makeProject(basePath: $basePath)
        );

        $this->assertSame(self::EXIT_CODE_OK, $exitCode);
        echo $this->withoutAnsi($output);
    }

    public function testCommandWithManyViolationsByRule(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-baseline');

        $baselinePath = $basePath . DIRECTORY_SEPARATOR . 'structarmed-baseline.php';

        file_put_contents($baselinePath, <<<'PHP'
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

        $this->expectOutputString(<<<OUT
source.must_be_final (2 files)
  ✗ [src/Foo.php] (1 message)
  ✗ [src/Bar.php] (1 message)

OUT);

        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'inspect-baseline', '--group=rule'],
            $this->makeProject(basePath: $basePath)
        );

        $this->assertSame(self::EXIT_CODE_OK, $exitCode);
        echo $this->withoutAnsi($output);
    }

    public function testCommandWithInvalidGroupFilter(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-baseline');

        $baselinePath = $basePath . DIRECTORY_SEPARATOR . 'structarmed-baseline.php';

        file_put_contents($baselinePath, <<<'PHP'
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

        $group = 'what';

        $this->expectOutputString(<<<OUT
Error: Unknown group [$group]. Cannot render baseline file contents.

OUT);

        [$exitCode, $output] = $this->runApplication(
            ['structarmed', 'inspect-baseline', '--group=' . $group],
            $this->makeProject(basePath: $basePath)
        );

        $this->assertSame(self::EXIT_CODE_ERROR, $exitCode);
        echo $this->withoutAnsi($output);
    }
}
