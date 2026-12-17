<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Preset;

use Boundwize\StructArmed\Analyser\Analyser;
use Boundwize\StructArmed\Analyser\AnalyserOptions;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Baseline\Baseline;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\KissPreset;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodNestingDepthRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodParameterCountRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_values;
use function basename;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;

#[CoversClass(KissPreset::class)]
#[CoversClass(MaxMethodNestingDepthRule::class)]
#[CoversClass(MaxMethodParameterCountRule::class)]
final class KissPresetAnalysisTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const NESTING = <<<'PHP'
        <?php

        namespace App;

        final class Nesting
        {
            // foreach > if: at the limit, as elseif and else are branches of the if
            public function atLimit(array $rows): int
            {
                foreach ($rows as $row) {
                    if ($row === 1) {
                        return 1;
                    } elseif ($row === 2) {
                        return 2;
                    } else {
                        return 3;
                    }
                }

                return 0;
            }

            // switch > try > do: one level over, as case, catch and finally are branches
            public function over(int $a): void
            {
                switch ($a) {
                    case 1:
                        try {
                            do {
                                $a++;
                            } while ($a < 5);
                        } catch (\Throwable) {
                            $a = 0;
                        } finally {
                            $a++;
                        }
                }
            }

            // if: the three levels of the anonymous function are its own, one level over
            public function anonymousFunction(array $rows): void
            {
                if ($rows !== []) {
                    array_walk($rows, static function (array $row): void {
                        foreach ($row as $item) {
                            if ($item) {
                                while ($item > 0) {
                                    $item--;
                                }
                            }
                        }
                    });
                }
            }

            // no level: the three levels belong to the method of the anonymous class
            public function anonymousClass(): object
            {
                return new class {
                    public function deep(array $rows): void
                    {
                        foreach ($rows as $row) {
                            foreach ($row as $item) {
                                while ($item > 0) {
                                    $item--;
                                }
                            }
                        }
                    }
                };
            }
        }

        // foreach > if > while: one level over; the level of the arrow function's closure is its own
        function over(array $rows): int
        {
            $count = 0;

            foreach ($rows as $row) {
                if ($row > 0) {
                    while ($row > 0) {
                        $count += array_sum(array_map(
                            static fn (int $item): int => (static function () use ($item): int {
                                if ($item > 0) {
                                    return $item;
                                }

                                return 0;
                            })(),
                            [$row--]
                        ));
                    }
                }
            }

            return $count;
        }

        PHP;

    private const EXPECTED = [
        'kiss.method.max_cyclomatic_complexity: Complexity.php:24 '
        . 'Method [App\Complexity::over()] has cyclomatic complexity of 7, maximum allowed is 6',
        'kiss.method.max_length: Length.php:25 Method [App\Length::over()] is 13 lines long, maximum allowed is 12',
        'kiss.method.max_nesting_depth: Nesting.php:24 '
        . 'Method [App\Nesting::over()] has nesting depth of 3, maximum allowed is 2',
        'kiss.method.max_nesting_depth: Nesting.php:44 '
        . 'Closure in [App\Nesting] has nesting depth of 3, maximum allowed is 2',
        'kiss.method.max_nesting_depth: Nesting.php:75 '
        . 'Function [App\over()] has nesting depth of 3, maximum allowed is 2',
        'kiss.method.max_parameter_count: Contract.php:7 '
        . 'Method [App\Contract::handle()] has 5 parameters, maximum allowed is 4',
        'kiss.method.max_parameter_count: Parameters.php:18 '
        . 'Method [App\Parameters::over()] has 6 parameters, maximum allowed is 4',
        'kiss.method.max_parameter_count: Parameters.php:8 '
        . 'Method [App\Parameters::__construct()] has 5 parameters, maximum allowed is 4',
    ];

    private const EXPECTED_IN_LIB = [
        'kiss.method.max_cyclomatic_complexity: Legacy.php:7 '
        . 'Method [Lib\Legacy::run()] has cyclomatic complexity of 7, maximum allowed is 6',
        'kiss.method.max_length: Legacy.php:7 Method [Lib\Legacy::run()] is 15 lines long, maximum allowed is 12',
        'kiss.method.max_nesting_depth: Legacy.php:7 '
        . 'Method [Lib\Legacy::run()] has nesting depth of 5, maximum allowed is 2',
        'kiss.method.max_parameter_count: Legacy.php:7 '
        . 'Method [Lib\Legacy::run()] has 5 parameters, maximum allowed is 4',
    ];

    public function testReportsIdenticalViolationsAcrossRunnersAndCacheStates(): void
    {
        $basePath     = $this->makeProject();
        $architecture = $this->kissArchitecture();

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            $mode = 'workers: ' . $analyserOptions->workerCount;

            // No cache
            $this->assertSame(
                self::EXPECTED,
                $this->violations(new Analyser($basePath), $architecture, $analyserOptions),
                $mode
            );

            // Cold cache, then warm cache
            $analyser = $this->cachedAnalyser($basePath, 'cache-' . $analyserOptions->workerCount);

            $cold = $this->violations($analyser, $architecture, $analyserOptions);
            $warm = $this->violations($analyser, $architecture, $analyserOptions);

            $this->assertSame(self::EXPECTED, $cold, $mode);
            $this->assertSame($cold, $warm, $mode);
        }
    }

    public function testSourcePathsScopeTheRules(): void
    {
        $basePath = $this->makeProject();
        $analyser = new Analyser($basePath);

        $this->assertSame(
            self::EXPECTED_IN_LIB,
            $this->violations($analyser, $this->kissArchitecture(['lib/']), AnalyserOptions::sequential())
        );

        $everywhere = [...self::EXPECTED, ...self::EXPECTED_IN_LIB];
        sort($everywhere);

        $this->assertSame(
            $everywhere,
            $this->violations($analyser, $this->kissArchitecture(['src/', 'lib/']), AnalyserOptions::sequential())
        );
    }

    public function testEachRuleCanBeSkippedOnItsOwnWithAndWithoutACache(): void
    {
        $basePath = $this->makeProject();
        $cached   = $this->cachedAnalyser($basePath, 'cache-skip');

        foreach (
            [
                KissPreset::METHOD_MAX_CYCLOMATIC_COMPLEXITY,
                KissPreset::METHOD_MAX_LENGTH,
                KissPreset::METHOD_MAX_PARAMETER_COUNT,
                KissPreset::METHOD_MAX_NESTING_DEPTH,
            ] as $ruleKey
        ) {
            $expected = array_values(array_filter(
                self::EXPECTED,
                static fn (string $violation): bool => ! str_starts_with($violation, $ruleKey . ':')
            ));

            $this->assertNotSame(self::EXPECTED, $expected, $ruleKey);

            foreach ([new Analyser($basePath), $cached] as $analyser) {
                $this->assertSame(
                    $expected,
                    $this->violations(
                        $analyser,
                        $this->kissArchitecture()->skipRule($ruleKey),
                        AnalyserOptions::sequential()
                    ),
                    $ruleKey
                );
            }
        }

        // The skipped runs left nothing behind that hides a violation
        $this->assertSame(
            self::EXPECTED,
            $this->violations($cached, $this->kissArchitecture(), AnalyserOptions::sequential())
        );
    }

    public function testEnablingKissOnAFilledCacheAndChangingAFileOrALimitUpdateTheViolations(): void
    {
        $basePath    = $this->makeProject();
        $withoutKiss = Architecture::define()->withPreset(Preset::CODEQUALITY(sourcePaths: ['src/']));
        $withKiss    = Architecture::define()->withPresets(
            Preset::CODEQUALITY(sourcePaths: ['src/']),
            Preset::KISS(
                maxCyclomaticComplexity: 6,
                maxMethodLength: 12,
                maxParameterCount: 4,
                maxNestingDepth: 2,
                sourcePaths: ['src/'],
            ),
        );
        $nestingFile = $basePath . '/src/Nesting.php';

        foreach (
            [
                [AnalyserOptions::sequential(), AnalyserOptions::parallel(2)],
                [AnalyserOptions::parallel(2), AnalyserOptions::sequential()],
            ] as [$filledBy, $readBy]
        ) {
            file_put_contents($nestingFile, self::NESTING);

            $cacheDirectory = 'cache-' . $filledBy->workerCount;
            $analyser       = $this->cachedAnalyser($basePath, $cacheDirectory);

            // The cache is filled without KISS, read with it, then read without it again
            $this->assertSame([], $this->violations($analyser, $withoutKiss, $filledBy));
            $this->assertSame(self::EXPECTED, $this->violations($analyser, $withKiss, $readBy));
            $this->assertSame([], $this->violations($analyser, $withoutKiss, $readBy));

            // A tighter limit is applied to the cached metadata
            $expected    = self::EXPECTED;
            $expected[2] = 'kiss.method.max_nesting_depth: Nesting.php:24 '
                . 'Method [App\Nesting::over()] has nesting depth of 3, maximum allowed is 1';
            $expected[3] = 'kiss.method.max_nesting_depth: Nesting.php:44 '
                . 'Closure in [App\Nesting] has nesting depth of 3, maximum allowed is 1';
            $expected[4] = 'kiss.method.max_nesting_depth: Nesting.php:75 '
                . 'Function [App\over()] has nesting depth of 3, maximum allowed is 1';
            $expected[]  = 'kiss.method.max_nesting_depth: Nesting.php:8 '
                . 'Method [App\Nesting::atLimit()] has nesting depth of 2, maximum allowed is 1';

            sort($expected);

            $this->assertSame(
                $expected,
                $this->violations(
                    $analyser,
                    Architecture::define()->withPreset(
                        Preset::KISS(
                            maxCyclomaticComplexity: 6,
                            maxMethodLength: 12,
                            maxParameterCount: 4,
                            maxNestingDepth: 1,
                            sourcePaths: ['src/'],
                        )
                    ),
                    $readBy
                )
            );

            // The deepest loop is moved out of the try: only this file changed
            file_put_contents($nestingFile, str_replace(
                <<<'PHP'
                                    try {
                                        do {
                                            $a++;
                                        } while ($a < 5);
                                    } catch
                    PHP,
                <<<'PHP'
                                    try {
                                        $a++;
                                    } catch
                    PHP,
                self::NESTING
            ));

            // The anonymous function and the function below the method move up two lines
            $expected    = self::EXPECTED;
            $expected[3] = 'kiss.method.max_nesting_depth: Nesting.php:42 '
                . 'Closure in [App\Nesting] has nesting depth of 3, maximum allowed is 2';
            $expected[4] = 'kiss.method.max_nesting_depth: Nesting.php:73 '
                . 'Function [App\over()] has nesting depth of 3, maximum allowed is 2';
            unset($expected[2]);

            // A file hash is read once per process, so each later run starts from the cache on disk
            $this->assertSame(
                [...$expected],
                $this->violations($this->cachedAnalyser($basePath, $cacheDirectory), $withKiss, $readBy)
            );
            $this->assertSame(
                [...$expected],
                $this->violations($this->cachedAnalyser($basePath, $cacheDirectory), $withKiss, $filledBy)
            );
        }
    }

    public function testABaselineSuppressesTheReportedViolationsOnly(): void
    {
        $basePath     = $this->makeProject();
        $architecture = $this->kissArchitecture();
        $analyser     = new Analyser($basePath);
        $baseline     = new Baseline();
        $baselineFile = $basePath . '/structarmed-baseline.php';

        $reported = $analyser->analyse($architecture, [], null, AnalyserOptions::sequential());

        $this->assertCount(8, $reported);

        $baseline->generate($reported, $baselineFile, $basePath);

        $this->assertSame([], $this->format($baseline->filter($reported, $baselineFile, $basePath)));

        // A method that grows one level deeper is a new violation
        file_put_contents($basePath . '/src/Nesting.php', str_replace(
            'return 3;',
            'while ($row > 3) { $row--; }',
            self::NESTING
        ));

        $this->assertSame(
            [
                'kiss.method.max_nesting_depth: Nesting.php:8 '
                . 'Method [App\Nesting::atLimit()] has nesting depth of 3, maximum allowed is 2',
            ],
            $this->format($baseline->filter(
                (new Analyser($basePath))->analyse($architecture, [], null, AnalyserOptions::sequential()),
                $baselineFile,
                $basePath
            ))
        );
    }

    private function cachedAnalyser(string $basePath, string $cacheDirectory): Analyser
    {
        return new Analyser(
            $basePath,
            new AnalysisResultCache($basePath, new FileHashProvider(), $cacheDirectory),
            'config'
        );
    }

    /** @param list<string> $sourcePaths */
    private function kissArchitecture(array $sourcePaths = ['src/']): Architecture
    {
        return Architecture::define()->withPreset(
            Preset::KISS(
                maxCyclomaticComplexity: 6,
                maxMethodLength: 12,
                maxParameterCount: 4,
                maxNestingDepth: 2,
                sourcePaths: $sourcePaths,
            )
        );
    }

    /** @return list<string> */
    private function violations(Analyser $analyser, Architecture $architecture, AnalyserOptions $analyserOptions): array
    {
        return $this->format($analyser->analyse($architecture, [], null, $analyserOptions));
    }

    /** @return list<string> */
    private function format(RuleViolationCollection $ruleViolationCollection): array
    {
        $violations = [];

        /** @var RuleViolation $ruleViolation */
        foreach ($ruleViolationCollection as $ruleViolation) {
            $violations[] = sprintf(
                '%s: %s:%d %s',
                $ruleViolation->ruleKey,
                basename($ruleViolation->file),
                $ruleViolation->line,
                $ruleViolation->message
            );
        }

        sort($violations);

        return $violations;
    }

    private function makeProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-kiss');
        $files    = [
            'src/Nesting.php'    => self::NESTING,
            'src/Complexity.php' => <<<'PHP'
                <?php

                namespace App;

                final class Complexity
                {
                    // 1 + if + && + elseif + || + foreach = 6: at the limit
                    public function atLimit(array $rows, int $a, int $b): int
                    {
                        if ($a > 1 && $b > 1) {
                            return 1;
                        } elseif ($a > 2 || $b > 2) {
                            return 2;
                        }

                        foreach ($rows as $row) {
                            $a += $row;
                        }

                        return $a;
                    }

                    // one more branch: the ternary
                    public function over(array $rows, int $a, int $b): int
                    {
                        if ($a > 1 && $b > 1) {
                            return 1;
                        } elseif ($a > 2 || $b > 2) {
                            return 2;
                        }

                        foreach ($rows as $row) {
                            $a += $row;
                        }

                        return $a > 3 ? 3 : 0;
                    }
                }

                PHP,
            'src/Length.php'     => <<<'PHP'
                <?php

                namespace App;

                final class Length
                {
                    // 12 lines from the first statement to the last: at the limit
                    public function atLimit(): array
                    {
                        $rows = [];

                        $rows[] = 1;
                        $rows[] = 2;
                        $rows[] = 3;
                        $rows[] = 4;
                        $rows[] = 5;
                        $rows[] = 6;
                        $rows[] = 7;
                        $rows[] = 8;

                        return $rows;
                    }

                    // one more line
                    public function over(): array
                    {
                        $rows = [];

                        $rows[] = 1;
                        $rows[] = 2;
                        $rows[] = 3;
                        $rows[] = 4;
                        $rows[] = 5;
                        $rows[] = 6;
                        $rows[] = 7;
                        $rows[] = 8;
                        $rows[] = 9;

                        return $rows;
                    }
                }

                PHP,
            'src/Parameters.php' => <<<'PHP'
                <?php

                namespace App;

                final class Parameters
                {
                    // promoted, optional and variadic parameters each count once: 5
                    public function __construct(
                        private object $reader,
                        protected readonly object $writer,
                        object $clock,
                        int $batchSize = 100,
                        string ...$tags,
                    ) {
                    }

                    // 6, the optional and the variadic one included
                    public static function over(int $a, int $b, int $c, int $d, int $e = 0, int ...$rest): void
                    {
                    }

                    // 4: at the limit
                    public function atLimit(int $a, int $b, int $c = 0, int ...$rest): void
                    {
                    }

                    public function none(): void
                    {
                    }
                }

                PHP,
            'src/Contract.php'   => <<<'PHP'
                <?php

                namespace App;

                interface Contract
                {
                    public function handle(int $a, int $b, int $c, int $d, int $e): void;

                    public function atLimit(int $a, int $b, int $c, int $d): void;
                }

                PHP,
            'lib/Legacy.php'     => <<<'PHP'
                <?php

                namespace Lib;

                final class Legacy
                {
                    public function run(array $rows, int $a, int $b, int $c, int $d): int
                    {
                        foreach ($rows as $row) {
                            if ($row > $a) {
                                while ($row > $b) {
                                    for ($i = 0; $i < $c; $i++) {
                                        if ($i > $d || $i === 0) {
                                            $row--;
                                        }
                                    }
                                }
                            }
                        }

                        $rows[] = $a;

                        return $rows[0];
                    }
                }

                PHP,
        ];

        foreach ($files as $file => $contents) {
            if (! is_dir(dirname($basePath . '/' . $file))) {
                mkdir(dirname($basePath . '/' . $file), 0777, true);
            }

            file_put_contents($basePath . '/' . $file, $contents);
        }

        return $basePath;
    }
}
