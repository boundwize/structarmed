<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Baseline\Baseline;
use Boundwize\StructArmed\Cli\InspectBaselineCommand;
use Boundwize\StructArmed\Cli\StructArmedApplication;
use Boundwize\StructArmed\Cli\Usage;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use Iterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_sum;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function preg_match_all;
use function realpath;
use function sprintf;
use function str_replace;
use function unlink;
use function var_export;

#[CoversClass(InspectBaselineCommand::class)]
#[CoversClass(Baseline::class)]
#[CoversClass(StructArmedApplication::class)]
#[CoversClass(Usage::class)]
final class InspectBaselineCommandTest extends TestCase
{
    use ColorTestCaseTrait;
    use TemporaryDirectoryCleanupTrait;

    private const BASELINE_FILE = 'structarmed-baseline.php';

    /**
     * Nine violations in seven entries: two messages sharing a rule and a file,
     * a `count`, two invalid counts read as 1 on one repeated message, a numeric
     * layer, a null layer and a missing one.
     */
    private const BASELINE = <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            [
                'rule'    => 'source.must_be_final',
                'message' => 'Class [Acme\Foo] must be declared final',
                'file'    => 'src/Foo.php',
                'class'   => 'Acme\Foo',
                'layer'   => 'Source',
            ],
            [
                'rule'    => 'source.must_be_final',
                'message' => 'Class [Acme\Baz] must be declared final',
                'file'    => 'src/Foo.php',
                'class'   => 'Acme\Baz',
                'layer'   => 'Source',
            ],
            [
                'rule'    => 'source.must_be_final',
                'message' => 'Class [Acme\Bar] must be declared final',
                'file'    => 'src/Bar.php',
                'class'   => 'Acme\Bar',
                'layer'   => 'Source',
                'count'   => 3,
            ],
            [
                'rule'    => 'ruleset.Domain',
                'message' => '[Acme\Domain\Order] may not depend on [Acme\Http\Request]',
                'file'    => 'src/Domain/Order.php',
                'class'   => 'Acme\Domain\Order',
                'layer'   => '7',
                'count'   => 0,
            ],
            [
                'rule'    => 'ruleset.Domain',
                'message' => '[Acme\Domain\Order] may not depend on [Acme\Http\Request]',
                'file'    => 'src/Domain/Order.php',
                'class'   => 'Acme\Domain\Order',
                'layer'   => '7',
                'count'   => '5',
            ],
            [
                'rule'    => 'source.must_be_namespaced',
                'message' => 'Function [helper] must be namespaced',
                'file'    => 'src/helpers.php',
                'class'   => '',
                'layer'   => null,
            ],
            [
                'rule'    => 'source.must_be_namespaced',
                'message' => 'Function [legacy] must be namespaced',
                'file'    => 'src/legacy.php',
                'class'   => '',
            ],
        ];

        PHP;

    private const BY_RULE = <<<'TXT'
        source.must_be_final (5 violations, 2 files)
          ✗ [src/Foo.php] (2 violations)
          ✗ [src/Bar.php] (3 violations)
        ruleset.Domain (2 violations, 1 file)
          ✗ [src/Domain/Order.php] (2 violations)
        source.must_be_namespaced (2 violations, 2 files)
          ✗ [src/helpers.php] (1 violation)
          ✗ [src/legacy.php] (1 violation)

        TXT;

    private const BY_FILE = <<<'TXT'
        src/Foo.php (2 violations, 1 rule)
          ✗ [source.must_be_final] (2 violations)
        src/Bar.php (3 violations, 1 rule)
          ✗ [source.must_be_final] (3 violations)
        src/Domain/Order.php (2 violations, 1 rule)
          ✗ [ruleset.Domain] (2 violations)
        src/helpers.php (1 violation, 1 rule)
          ✗ [source.must_be_namespaced] (1 violation)
        src/legacy.php (1 violation, 1 rule)
          ✗ [source.must_be_namespaced] (1 violation)

        TXT;

    private const BY_LAYER = <<<'TXT'
        Source (5 violations, 1 rule)
          ✗ [source.must_be_final] (5 violations)
        7 (2 violations, 1 rule)
          ✗ [ruleset.Domain] (2 violations)
        (no layer) (2 violations, 1 rule)
          ✗ [source.must_be_namespaced] (2 violations)

        TXT;

    private const BY_RULE_VERBOSE = <<<'TXT'
        source.must_be_final (5 violations, 2 files)
          ✗ [src/Foo.php] (2 violations)
            → Class [Acme\Foo] must be declared final
            → Class [Acme\Baz] must be declared final
          ✗ [src/Bar.php] (3 violations)
            → Class [Acme\Bar] must be declared final (x3)
        ruleset.Domain (2 violations, 1 file)
          ✗ [src/Domain/Order.php] (2 violations)
            → [Acme\Domain\Order] may not depend on [Acme\Http\Request] (x2)
        source.must_be_namespaced (2 violations, 2 files)
          ✗ [src/helpers.php] (1 violation)
            → Function [helper] must be namespaced
          ✗ [src/legacy.php] (1 violation)
            → Function [legacy] must be namespaced

        TXT;

    private const BY_LAYER_VERBOSE = <<<'TXT'
        Source (5 violations, 1 rule)
          ✗ [source.must_be_final] (5 violations)
            → Class [Acme\Foo] must be declared final
            → Class [Acme\Baz] must be declared final
            → Class [Acme\Bar] must be declared final (x3)
        7 (2 violations, 1 rule)
          ✗ [ruleset.Domain] (2 violations)
            → [Acme\Domain\Order] may not depend on [Acme\Http\Request] (x2)
        (no layer) (2 violations, 1 rule)
          ✗ [source.must_be_namespaced] (2 violations)
            → Function [helper] must be namespaced
            → Function [legacy] must be namespaced

        TXT;

    /**
     * Six violations in three entries of one file and one layer: a rule, a file
     * and a message that are numeric strings, the message repeated with two
     * counts, and another rule with a negative count read as 1.
     */
    private const NUMERIC_BASELINE = <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            ['rule' => '404', 'message' => '500', 'file' => '7', 'layer' => 'Source', 'count' => 2],
            ['rule' => '404', 'message' => '500', 'file' => '7', 'layer' => 'Source', 'count' => 3],
            [
                'rule'    => 'source.must_be_final',
                'message' => 'Class [Acme\Foo] must be declared final',
                'file'    => '7',
                'layer'   => 'Source',
                'count'   => -2,
            ],
        ];

        PHP;

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('provideGroupings')]
    public function testListsTheViolationsOfEachGroup(array $arguments, string $expected): void
    {
        $basePath = $this->makeProject(entries: self::BASELINE);

        [$exitCode, $output] = $this->inspect($arguments, $basePath);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame($this->withUnixLineEndings($expected), $output);
        $this->assertSame(
            (new Baseline())->violationCount(self::BASELINE_FILE, $basePath),
            $this->headingTotal($output)
        );
    }

    /**
     * @return Iterator<string, array{list<string>, string}>
     */
    public static function provideGroupings(): Iterator
    {
        yield 'by rule when no group is given' => [[], self::BY_RULE];
        yield '--group=rule' => [['--group=rule'], self::BY_RULE];
        yield '--group rule' => [['--group', 'rule'], self::BY_RULE];
        yield '--group=file' => [['--group=file'], self::BY_FILE];
        yield '--group file' => [['--group', 'file'], self::BY_FILE];
        yield '--group=layer' => [['--group=layer'], self::BY_LAYER];
        yield '--group layer' => [['--group', 'layer'], self::BY_LAYER];
        yield '--verbose' => [['--verbose'], self::BY_RULE_VERBOSE];
        yield '--verbose --group=layer' => [['--verbose', '--group=layer'], self::BY_LAYER_VERBOSE];
    }

    public function testListsNumericNamesAndSeveralRulesOfAFileOrLayer(): void
    {
        $basePath = $this->makeProject(entries: self::NUMERIC_BASELINE);

        foreach (
            [
                [
                    ['--group=file', '--verbose'],
                    <<<'TXT'
                        7 (6 violations, 2 rules)
                          ✗ [404] (5 violations)
                            → 500 (x5)
                          ✗ [source.must_be_final] (1 violation)
                            → Class [Acme\Foo] must be declared final

                        TXT,
                ],
                [
                    ['--group=layer'],
                    <<<'TXT'
                        Source (6 violations, 2 rules)
                          ✗ [404] (5 violations)
                          ✗ [source.must_be_final] (1 violation)

                        TXT,
                ],
                [
                    ['--group=rule'],
                    <<<'TXT'
                        404 (5 violations, 1 file)
                          ✗ [7] (5 violations)
                        source.must_be_final (1 violation, 1 file)
                          ✗ [7] (1 violation)

                        TXT,
                ],
            ] as [$arguments, $expected]
        ) {
            [$exitCode, $output] = $this->inspect($arguments, $basePath);

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame($this->withUnixLineEndings($expected), $output);
            $this->assertSame(6, $this->headingTotal($output));
        }

        $this->assertSame(6, (new Baseline())->violationCount(self::BASELINE_FILE, $basePath));
    }

    public function testResolvesARelativeBaselineAgainstTheBasePath(): void
    {
        $basePath = $this->makeProject(entries: self::BASELINE);

        foreach (
            [
                ['--basepath=' . $basePath],
                ['--basepath', $basePath],
                ['-d', $basePath],
                ['-d=' . $basePath],
                ['--config=' . $basePath . '/structarmed.php', '-d', $basePath],
            ] as $arguments
        ) {
            // Run from a directory that holds neither the config nor the baseline.
            [$exitCode, $output] = $this->inspect($arguments, __DIR__);

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame($this->withUnixLineEndings(self::BY_RULE), $output);
        }
    }

    public function testResolvesARelativeBaselineInASubdirectory(): void
    {
        $basePath = $this->makeProject('build/' . self::BASELINE_FILE);

        mkdir($basePath . '/build');
        file_put_contents($basePath . '/build/' . self::BASELINE_FILE, self::BASELINE);

        [$exitCode, $output] = $this->inspect(['-d', $basePath], __DIR__);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame($this->withUnixLineEndings(self::BY_RULE), $output);

        // A value keeps the equals signs it holds.
        $configFile = $basePath . '/config=1/structarmed.php';
        mkdir($basePath . '/config=1');
        copy($basePath . '/structarmed.php', $configFile);
        unlink($basePath . '/structarmed.php');

        foreach (
            [
                ['--config=' . $configFile, '-d', $basePath],
                ['--config', $configFile, '-d=' . $basePath],
            ] as $arguments
        ) {
            [$exitCode, $output] = $this->inspect($arguments, __DIR__);

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame($this->withUnixLineEndings(self::BY_RULE), $output);
        }
    }

    public function testReadsAnAbsoluteBaselinePathWhateverTheBasePath(): void
    {
        $baselineDirectory = $this->makeCanonicalDirectory();
        $baselinePath      = $baselineDirectory . '/' . self::BASELINE_FILE;
        $basePath          = $this->makeProject($baselinePath);

        // The missing file is told with the path the config gives.
        [$exitCode, $output] = $this->inspect([], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame(sprintf("Error: Baseline file [%s] does not exist.\n", $baselinePath), $output);

        file_put_contents($baselinePath, self::BASELINE);

        foreach ([[$basePath, []], [__DIR__, ['--basepath=' . $basePath]]] as [$workingDirectory, $arguments]) {
            [$exitCode, $output] = $this->inspect($arguments, $workingDirectory);

            $this->assertSame(0, $exitCode, $output);
            $this->assertSame($this->withUnixLineEndings(self::BY_RULE), $output);
        }
    }

    public function testListsABaselineGeneratedByStructArmed(): void
    {
        $basePath                = $this->makeProject();
        $baseline                = new Baseline();
        $ruleViolationCollection = new RuleViolationCollection();

        foreach (
            [
                ['Class [Acme\Foo] must be declared final', 'src/Foo.php', 3, 'Source', 'source.must_be_final'],
                // The same violation on another line shares its entry, with a count.
                ['Class [Acme\Foo] must be declared final', 'src/Foo.php', 9, 'Source', 'source.must_be_final'],
                ['Class [Acme\Bar] must be declared final', 'src/Bar.php', 3, '7', 'source.must_be_final'],
                ['Function [helper] must be namespaced', 'src/helpers.php', 5, null, 'source.must_be_namespaced'],
            ] as [$message, $file, $line, $layer, $ruleKey]
        ) {
            $ruleViolationCollection->add(
                new RuleViolation($message, $basePath . '/' . $file, $line, '', $layer, $ruleKey)
            );
        }

        $baseline->generate($ruleViolationCollection, self::BASELINE_FILE, $basePath);

        $generated = (string) file_get_contents($basePath . '/' . self::BASELINE_FILE);
        $this->assertStringContainsString("'layer' => null", $generated);
        $this->assertStringContainsString("'count' => 2", $generated);

        [$exitCode, $output] = $this->inspect(['--group=layer', '--verbose'], $basePath);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(
            $this->withUnixLineEndings(<<<'TXT'
                Source (2 violations, 1 rule)
                  ✗ [source.must_be_final] (2 violations)
                    → Class [Acme\Foo] must be declared final (x2)
                7 (1 violation, 1 rule)
                  ✗ [source.must_be_final] (1 violation)
                    → Class [Acme\Bar] must be declared final
                (no layer) (1 violation, 1 rule)
                  ✗ [source.must_be_namespaced] (1 violation)
                    → Function [helper] must be namespaced

                TXT),
            $output
        );
        $this->assertSame(4, $baseline->violationCount(self::BASELINE_FILE, $basePath));
        $this->assertSame(4, $this->headingTotal($output));
        // Inspecting does not write the baseline.
        $this->assertSame($generated, file_get_contents($basePath . '/' . self::BASELINE_FILE));
    }

    public function testWarnsOnAnEmptyBaselineOnceTheGroupIsValid(): void
    {
        $basePath = $this->makeProject(entries: '<?php return [];');

        foreach ([[], ['--group=layer'], ['--group', 'file', '--verbose']] as $arguments) {
            [$exitCode, $output] = $this->inspect($arguments, $basePath);

            $this->assertSame(0, $exitCode);
            $this->assertSame("Warning: Baseline [structarmed-baseline.php] holds no violations.\n", $output);
        }

        [$exitCode, $output] = $this->inspect(['--group=what'], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: Unknown group [what], expected one of: rule, file, layer.\n", $output);
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('provideRejectedArguments')]
    public function testRejectsWhatItCannotRun(array $arguments, string $expected): void
    {
        // A baseline that cannot be loaded: the arguments are rejected before it is read.
        $basePath = $this->makeProject(entries: '<?php return 1;');

        [$exitCode, $output] = $this->inspect($arguments, $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame($this->withUnixLineEndings($expected), $output);
    }

    /**
     * @return Iterator<string, array{list<string>, string}>
     */
    public static function provideRejectedArguments(): Iterator
    {
        yield 'unknown option' => [
            ['--report=json'],
            "Error: Unknown option: --report=json\n\n" . Usage::render(),
        ];
        yield 'unknown flag value' => [
            ['--verbose=1'],
            "Error: Unknown option: --verbose=1\n\n" . Usage::render(),
        ];
        yield 'unknown group' => [
            ['--group=what'],
            "Error: Unknown group [what], expected one of: rule, file, layer.\n",
        ];
        yield 'group in another case' => [
            ['--group', 'Rule'],
            "Error: Unknown group [Rule], expected one of: rule, file, layer.\n",
        ];
        yield 'empty group' => [['--group='], "Error: Option --group needs a value.\n"];
        yield 'group without a value' => [['--verbose', '--group'], "Error: Option --group needs a value.\n"];
        yield 'config without a value' => [['--config'], "Error: Option --config needs a value.\n"];
        yield 'empty base path' => [['--basepath='], "Error: Option --basepath needs a value.\n"];
        yield 'base path without a value' => [['-d'], "Error: Option -d needs a value.\n"];
        // An option that follows is not taken as the value.
        yield 'group before a flag' => [['--group', '--verbose'], "Error: Option --group needs a value.\n"];
        yield 'config before an option' => [
            ['--config', '--group=layer'],
            "Error: Option --config needs a value.\n",
        ];
        yield 'base path before its short option' => [
            ['--basepath', '-d', 'missing'],
            "Error: Option --basepath needs a value.\n",
        ];
        yield 'short base path before an option' => [
            ['-d', '--config', 'structarmed.php'],
            "Error: Option -d needs a value.\n",
        ];
        yield 'missing base path' => [['-d', 'missing'], "Error: base path [missing] not found.\n"];
        yield 'missing base path, long option' => [
            ['--basepath=missing'],
            "Error: base path [missing] not found.\n",
        ];
    }

    public function testReportsAConfigItCannotLoad(): void
    {
        $basePath = $this->makeCanonicalDirectory();

        [$exitCode, $output] = $this->inspect([], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            "Error: Could not find a structarmed.php config file. Run `vendor/bin/structarmed init` to generate one.\n",
            $output
        );

        $configFile = $basePath . '/missing.php';

        [$exitCode, $output] = $this->inspect(['--config=' . $configFile], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame(
            sprintf(
                "Error: StructArmed config file not found at [%s]. "
                . "Create a structarmed.php file in your project root.\n",
                $configFile
            ),
            $output
        );

        $configFile = $basePath . '/structarmed.php';
        file_put_contents($configFile, '<?php return 1;');

        [$exitCode, $output] = $this->inspect([], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertStringStartsWith(
            sprintf('Error: StructArmed config file [%s] must return ', $configFile),
            $output
        );

        // An InvalidArgumentException of the config is reported like a RuntimeException.
        file_put_contents($configFile, <<<'PHP'
            <?php

            declare(strict_types=1);

            use Boundwize\StructArmed\Architecture;

            return Architecture::define()->import('missing-import.php');

            PHP);

        [$exitCode, $output] = $this->inspect([], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: Imported configuration file [missing-import.php] does not exist.\n", $output);
    }

    public function testReportsABaselineItCannotRead(): void
    {
        [$exitCode, $output] = $this->inspect([], $this->makeProject(null));

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: No baseline configured, set one with ->baseline().\n", $output);

        [$exitCode, $output] = $this->inspect([], $this->makeProject());

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: Baseline file [structarmed-baseline.php] does not exist.\n", $output);

        [$exitCode, $output] = $this->inspect([], $this->makeProject(entries: '<?php return 1;'));

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: Baseline file [structarmed-baseline.php] must return an array.\n", $output);

        [$exitCode, $output] = $this->inspect([], $this->makeProject(''));

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: Baseline path cannot be empty.\n", $output);

        // A directory exists, and is not a file to require.
        $basePath = $this->makeProject('build/');
        mkdir($basePath . '/build');

        [$exitCode, $output] = $this->inspect([], $basePath);

        $this->assertSame(1, $exitCode);
        $this->assertSame("Error: Baseline file [build/] does not exist.\n", $output);
    }

    public function testReportsAMalformedEntryWithoutListingAnything(): void
    {
        foreach (
            [
                'not an array'  => "'source.must_be_final'",
                'empty'         => '[]',
                'no rule'       => "['message' => 'Not final', 'file' => 'src/Bar.php', 'layer' => 'Source']",
                'no message'    => "['rule' => 'source.must_be_final', 'file' => 'src/Bar.php']",
                'null file'     => "['rule' => 'source.must_be_final', 'message' => 'Not final', 'file' => null]",
                'integer rule'  => "['rule' => 7, 'message' => 'Not final', 'file' => 'src/Bar.php']",
                'integer layer' => "['rule' => 'a.rule', 'message' => 'Not final', 'file' => 'a.php', 'layer' => 7]",
            ] as $description => $entry
        ) {
            $basePath = $this->makeProject(entries: sprintf(<<<'PHP'
                <?php

                declare(strict_types=1);

                return [
                    ['rule' => 'source.must_be_final', 'message' => 'Not final', 'file' => 'src/Foo.php'],
                    'entry' => %s,
                ];

                PHP, $entry));

            foreach ([[], ['--group=layer', '--verbose']] as $arguments) {
                [$exitCode, $output] = $this->inspect($arguments, $basePath);

                $this->assertSame(1, $exitCode, $description);
                $this->assertSame(
                    "Error: Baseline file [structarmed-baseline.php] has an invalid entry at position [#entry]: "
                    . "rule, file and message must be strings, and layer a string or null.\n",
                    $output,
                    $description
                );
            }
        }
    }

    /**
     * Runs the command, and gives its output without colors and with Unix line endings.
     *
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function inspect(array $arguments, string $workingDirectory): array
    {
        ob_start();
        $exitCode = (new StructArmedApplication())->run(
            ['structarmed', 'inspect-baseline', ...$arguments],
            $workingDirectory
        );

        return [$exitCode, $this->withUnixLineEndings($this->withoutAnsi((string) ob_get_clean()))];
    }

    private function withUnixLineEndings(string $value): string
    {
        return str_replace("\r\n", "\n", $value);
    }

    /**
     * The violations the group headings add up to.
     */
    private function headingTotal(string $output): int
    {
        preg_match_all('/^\S.* \((\d+) violations?, /m', $output, $matches);

        return (int) array_sum($matches[1]);
    }

    /**
     * A project whose config sets $baseline, a null one leaving the baseline
     * out, and whose baseline file holds $entries when given.
     */
    private function makeProject(?string $baseline = self::BASELINE_FILE, ?string $entries = null): string
    {
        $basePath = $this->makeCanonicalDirectory();

        // The path is written as it is given, so an error telling it reads the same on every platform.
        file_put_contents($basePath . '/structarmed.php', sprintf(<<<'PHP'
            <?php

            declare(strict_types=1);

            use Boundwize\StructArmed\Architecture;

            return Architecture::define()
                ->layer('Domain', 'src/Domain/')
                ->baseline(%s);

            PHP, var_export($baseline, true)));

        if ($entries !== null) {
            file_put_contents($basePath . '/' . self::BASELINE_FILE, $entries);
        }

        return $basePath;
    }

    /**
     * The temporary directory as PHP resolves it: a Windows short path is
     * expanded, and a symlinked macOS one followed.
     */
    private function makeCanonicalDirectory(): string
    {
        return (string) realpath($this->makeTemporaryDirectory('structarmed-inspect-baseline'));
    }
}
