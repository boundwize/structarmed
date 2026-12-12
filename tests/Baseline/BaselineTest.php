<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Baseline;

use App\Foo;
use Boundwize\StructArmed\Baseline\Baseline;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function bin2hex;
use function copy;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function restore_error_handler;
use function rmdir;
use function set_error_handler;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

#[CoversClass(Baseline::class)]
final class BaselineTest extends TestCase
{
    public function testGenerateRejectsEmptyBaselinePath(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Baseline path cannot be empty.');

            (new Baseline())->generate(new RuleViolationCollection(), '', $basePath);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testGenerateRejectsMissingBaselineDirectory(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Baseline directory [' . $basePath . '/missing] does not exist.');

            (new Baseline())->generate(new RuleViolationCollection(), 'missing/baseline.php', $basePath);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testGenerateReportsUnwritableBaselineFile(): void
    {
        $basePath = $this->createTempDirectory();
        mkdir($basePath . '/baseline.php');

        set_error_handler(static fn(): bool => true);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Could not write baseline file [baseline.php].');

            (new Baseline())->generate(new RuleViolationCollection(), 'baseline.php', $basePath);
        } finally {
            restore_error_handler();
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testGenerateUsesAbsoluteBaselinePath(): void
    {
        $basePath                = $this->createTempDirectory();
        $baselinePath            = $basePath . '/baseline.php';
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));

        try {
            (new Baseline())->generate($ruleViolationCollection, $baselinePath, $basePath);

            $this->assertFileExists($baselinePath);
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testGenerateWritesPrettyPrintedShortArraySyntax(): void
    {
        $basePath                = $this->createTempDirectory();
        $ruleViolationCollection = new RuleViolationCollection();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');

        $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));

        try {
            (new Baseline())->generate($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertSame(<<<'PHP'
<?php

declare(strict_types=1);

return [
    [
        'rule' => 'source.must_be_final',
        'message' => 'Foo must be final',
        'file' => 'src/Foo.php',
        'class' => 'App\Foo',
        'layer' => 'Source',
    ],
];

PHP, file_get_contents($basePath . '/baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src']);
        }
    }

    public function testGenerateWritesCountForDuplicateViolations(): void
    {
        $basePath                = $this->createTempDirectory();
        $ruleViolationCollection = new RuleViolationCollection();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
            <?php

            $a = TRUE;
            $b = TRUE;

            PHP);

        $ruleViolationCollection->add($this->keywordConstantViolation($basePath . '/src/Foo.php', 3));
        $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));
        $ruleViolationCollection->add($this->keywordConstantViolation($basePath . '/src/Foo.php', 4));

        try {
            (new Baseline())->generate($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertSame(<<<'PHP'
                <?php

                declare(strict_types=1);

                return [
                    [
                        'rule' => 'psr12.files.must_use_lowercase_keyword_constants',
                        'message' => 'Keyword constant [TRUE] must use lowercase [true]',
                        'file' => 'src/Foo.php',
                        'class' => '',
                        'layer' => null,
                        'count' => 2,
                    ],
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Foo must be final',
                        'file' => 'src/Foo.php',
                        'class' => 'App\Foo',
                        'layer' => 'Source',
                    ],
                ];

                PHP, file_get_contents($basePath . '/baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src']);
        }
    }

    public function testGenerateNormalisesBasePathViolationToEmptyFile(): void
    {
        $basePath                = $this->createTempDirectory();
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation($basePath));

        try {
            (new Baseline())->generate($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertStringContainsString("'file' => ''", (string) file_get_contents($basePath . '/baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testGenerateKeepsWhatAnExistingBaselineHoldsAboveItsReturnUnlessItIsBroken(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                /**
                 * This file is part of the Acme package.
                 */

                // Violations to fix gradually.
                return [
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Bar must be final',
                        'file' => 'src/Bar.php',
                        'class' => 'App\Bar',
                        'layer' => 'Source',
                    ],
                ];

                PHP);
            file_put_contents($basePath . '/broken.php', <<<'PHP'
                <?php

                // Lost with the broken code below.
                return [

                PHP);

            $baseline = new Baseline();
            $baseline->generate(new RuleViolationCollection(), 'baseline.php', $basePath);
            $baseline->generate(new RuleViolationCollection(), 'broken.php', $basePath);

            $this->assertSame(<<<'PHP'
                <?php

                declare(strict_types=1);

                /**
                 * This file is part of the Acme package.
                 */

                // Violations to fix gradually.
                return [];

                PHP, file_get_contents($basePath . '/baseline.php'));
            $this->assertSame(<<<'PHP'
                <?php

                declare(strict_types=1);

                return [];

                PHP, file_get_contents($basePath . '/broken.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'broken.php']);
        }
    }

    public function testBaselineSupportsEmptyBasePath(): void
    {
        $directory               = $this->createTempDirectory();
        $baselinePath            = $directory . '/baseline.php';
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation('src/Foo.php'));

        $baseline = new Baseline();

        try {
            $baseline->generate($ruleViolationCollection, $baselinePath, '');

            $filtered = $baseline->filter($ruleViolationCollection, $baselinePath, '');

            $this->assertFalse($filtered->hasViolations());
        } finally {
            $this->removeTempDirectory($directory, ['baseline.php']);
        }
    }

    public function testFilterKeepsViolationsMissingFromBaseline(): void
    {
        $basePath                = $this->createTempDirectory();
        $baseline                = $basePath . '/baseline.php';
        $ruleViolationCollection = new RuleViolationCollection();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');
        file_put_contents($basePath . '/src/Bar.php', '<?php');

        $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));
        $ruleViolationCollection->add($this->violation($basePath . '/src/Bar.php', 'Bar must be final', 'App\Bar'));

        try {
            file_put_contents($baseline, <<<'PHP'
<?php

declare(strict_types=1);

return [
    'not an array',
    [
        'rule' => 'source.must_be_final',
        'message' => 'Foo must be final',
        'file' => 'src/Foo.php',
        'class' => 'App\Foo',
        'layer' => 'Source',
    ],
];
PHP);

            $filtered = (new Baseline())->filter($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertCount(1, $filtered);

            foreach ($filtered as $violation) {
                $this->assertSame('Bar must be final', $violation->message);
            }
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src/Bar.php', 'src']);
        }
    }

    public function testFilterStillMatchesAfterNewLineAddedToSourceFile(): void
    {
        $basePath                = $this->createTempDirectory();
        $baseline                = $basePath . '/baseline.php';
        $ruleViolationCollection = new RuleViolationCollection();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');

        $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));

        file_put_contents($baseline, <<<'PHP'
<?php

declare(strict_types=1);

return [
    [
        'rule' => 'source.must_be_final',
        'message' => 'Foo must be final',
        'file' => 'src/Foo.php',
        'class' => 'App\Foo',
        'layer' => 'Source',
    ],
];
PHP);

        try {
            // Add a new line at the top of the source file, shifting the violation to line 2
            file_put_contents($basePath . '/src/Foo.php', "\n<?php");

            $collectionAfterNewLine = new RuleViolationCollection();
            $collectionAfterNewLine->add(
                new RuleViolation(
                    'Foo must be final',
                    $basePath . '/src/Foo.php',
                    2,
                    Foo::class,
                    'Source',
                    'source.must_be_final'
                )
            );

            $filtered = (new Baseline())->filter($collectionAfterNewLine, 'baseline.php', $basePath);

            $this->assertCount(0, $filtered);
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src']);
        }
    }

    public function testFilterReportsNewDuplicateViolationAddedAfterBaseline(): void
    {
        $basePath  = $this->createTempDirectory();
        $file      = $basePath . '/src/Foo.php';
        $generated = new RuleViolationCollection();
        $generated->add($this->keywordConstantViolation($file, 3));

        $current = new RuleViolationCollection();
        $current->add($this->keywordConstantViolation($file, 3));
        $current->add($this->keywordConstantViolation($file, 4));

        $baseline = new Baseline();

        try {
            $baseline->generate($generated, 'baseline.php', $basePath);

            $filtered = $baseline->filter($current, 'baseline.php', $basePath);

            $this->assertCount(1, $filtered);

            foreach ($filtered as $violation) {
                $this->assertSame(4, $violation->line);
            }
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testFilterSuppressesOnlyAsManyViolationsAsBaselineEntries(): void
    {
        $basePath = $this->createTempDirectory();
        $file     = $basePath . '/src/Foo.php';
        $baseline = new Baseline();

        try {
            foreach ($this->duplicateViolationCounts() as $description => [$entries, $matches, $expected]) {
                $generated = new RuleViolationCollection();
                $current   = new RuleViolationCollection();

                for ($line = 1; $line <= $entries; ++$line) {
                    $generated->add($this->keywordConstantViolation($file, $line));
                }

                for ($line = 1; $line <= $matches; ++$line) {
                    $current->add($this->keywordConstantViolation($file, $line));
                }

                $baseline->generate($generated, 'baseline.php', $basePath);

                $this->assertCount($expected, $baseline->filter($current, 'baseline.php', $basePath), $description);
            }
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testFilterKeepsExistingDuplicateEntriesMatchingAfterEmptyLinesShiftViolations(): void
    {
        $basePath                = $this->createTempDirectory();
        $ruleViolationCollection = new RuleViolationCollection();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', <<<'PHP'
            <?php



            $a = TRUE;
            $b = TRUE;

            PHP);

        // Both identical violations moved down after empty lines were added above them.
        $ruleViolationCollection->add($this->keywordConstantViolation($basePath . '/src/Foo.php', 5));
        $ruleViolationCollection->add($this->keywordConstantViolation($basePath . '/src/Foo.php', 6));

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                return [
                    [
                        'rule' => 'psr12.files.must_use_lowercase_keyword_constants',
                        'message' => 'Keyword constant [TRUE] must use lowercase [true]',
                        'file' => 'src/Foo.php',
                        'class' => '',
                        'layer' => null,
                    ],
                    [
                        'rule' => 'psr12.files.must_use_lowercase_keyword_constants',
                        'message' => 'Keyword constant [TRUE] must use lowercase [true]',
                        'file' => 'src/Foo.php',
                        'class' => '',
                        'layer' => null,
                    ],
                ];

                PHP);

            $filtered = (new Baseline())->filter($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertFalse($filtered->hasViolations());
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src']);
        }
    }

    public function testFilterRejectsMissingBaselineFile(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Baseline file [baseline.php] does not exist.');

            (new Baseline())->filter(new RuleViolationCollection(), 'baseline.php', $basePath);
        } finally {
            $this->removeTempDirectory($basePath);
        }
    }

    public function testFilterRejectsBaselineThatDoesNotReturnArray(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
<?php

declare(strict_types=1);

return 'invalid';
PHP);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Baseline file [baseline.php] must return an array.');

            (new Baseline())->filter(new RuleViolationCollection(), 'baseline.php', $basePath);
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testFilterNormalisesMalformedBaselineValuesAndBasePathViolation(): void
    {
        $basePath                = $this->createTempDirectory();
        $baseline                = $basePath . '/baseline.php';
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add(new RuleViolation('', '', 0, '', null, ''));

        try {
            file_put_contents($baseline, <<<'PHP'
<?php

declare(strict_types=1);

return [
    [
        'rule' => [],
        'message' => [],
        'file' => [],
        'class' => [],
        'count' => 'invalid',
    ],
];
PHP);

            $filtered = (new Baseline())->filter($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertCount(0, $filtered);
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testViolationCountSumsEntriesByTheirCount(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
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
        'rule' => 'psr12.files.must_use_lowercase_keyword_constants',
        'message' => 'Keyword constant [TRUE] must use lowercase [true]',
        'file' => 'src/Foo.php',
        'class' => '',
        'layer' => null,
        'count' => 3,
    ],
    [
        'rule' => 'source.must_be_final',
        'message' => 'Class [App\Bar] must be declared final',
        'file' => 'src/Bar.php',
        'class' => 'App\Bar',
        'layer' => 'Source',
        'count' => 'invalid',
    ],
    'not an entry',
];

PHP);

            $this->assertSame(5, (new Baseline())->violationCount('baseline.php', $basePath));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testPruneDropsNoLongerFoundViolationsWithoutAddingNewOnes(): void
    {
        $basePath = $this->createTempDirectory();
        $baseline = new Baseline();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');
        file_put_contents($basePath . '/src/Baz.php', '<?php');

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                return [
                    [
                        'rule' => 'psr12.files.must_use_lowercase_keyword_constants',
                        'message' => 'Keyword constant [TRUE] must use lowercase [true]',
                        'file' => 'src/Foo.php',
                        'class' => '',
                        'layer' => null,
                        'count' => 3,
                    ],
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Foo must be final',
                        'file' => 'src/Foo.php',
                        'class' => 'App\Foo',
                        'layer' => 'Source',
                    ],
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Bar must be final',
                        'file' => 'src/Bar.php',
                        'class' => 'App\Bar',
                        'layer' => 'Source',
                    ],
                ];

                PHP);

            // One of the three keyword constants and the Bar class got fixed,
            // while the Baz class is a new violation the baseline never held.
            $ruleViolationCollection = new RuleViolationCollection();
            $ruleViolationCollection->add($this->keywordConstantViolation($basePath . '/src/Foo.php', 3));
            $ruleViolationCollection->add($this->violation($basePath . '/src/Baz.php', 'Baz must be final', 'App\Baz'));
            $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));
            $ruleViolationCollection->add($this->keywordConstantViolation($basePath . '/src/Foo.php', 9));

            $this->assertSame(2, $baseline->prune($ruleViolationCollection, 'baseline.php', $basePath));
            $this->assertSame(<<<'PHP'
                <?php

                declare(strict_types=1);

                return [
                    [
                        'rule' => 'psr12.files.must_use_lowercase_keyword_constants',
                        'message' => 'Keyword constant [TRUE] must use lowercase [true]',
                        'file' => 'src/Foo.php',
                        'class' => '',
                        'layer' => null,
                        'count' => 2,
                    ],
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Foo must be final',
                        'file' => 'src/Foo.php',
                        'class' => 'App\Foo',
                        'layer' => 'Source',
                    ],
                ];

                PHP, file_get_contents($basePath . '/baseline.php'));
            $this->assertCount(1, $baseline->filter($ruleViolationCollection, 'baseline.php', $basePath));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src/Baz.php', 'src']);
        }
    }

    public function testPruneLeavesBaselineAsWrittenWhenNothingIsStale(): void
    {
        $basePath = $this->createTempDirectory();
        // Written by hand, in a shape generate() would not keep.
        $content = <<<'PHP'
            <?php

            return [['rule' => 'source.must_be_final', 'message' => 'Foo must be final', 'file' => 'src/Foo.php',
                'class' => 'App\Foo', 'layer' => 'Source']];

            PHP;

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');
        file_put_contents($basePath . '/src/Baz.php', '<?php');

        try {
            file_put_contents($basePath . '/baseline.php', $content);

            $ruleViolationCollection = new RuleViolationCollection();
            $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));
            $ruleViolationCollection->add($this->violation($basePath . '/src/Baz.php', 'Baz must be final', 'App\Baz'));

            $this->assertSame(0, (new Baseline())->prune($ruleViolationCollection, 'baseline.php', $basePath));
            $this->assertSame($content, file_get_contents($basePath . '/baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src/Baz.php', 'src']);
        }
    }

    public function testPruneKeepsWhatTheBaselineHoldsAboveItsReturn(): void
    {
        $basePath = $this->createTempDirectory();

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                /**
                 * This file is part of the Acme package.
                 */

                /**
                 * Baseline definition for production.
                 *
                 * @since Release 1.2.0
                 */

                // Violations to fix gradually.
                return [
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Foo must be final',
                        'file' => 'src/Foo.php',
                        'class' => 'App\Foo',
                        'layer' => 'Source',
                    ],
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Bar must be final',
                        'file' => 'src/Bar.php',
                        'class' => 'App\Bar',
                        'layer' => 'Source',
                    ],
                ];

                PHP);

            $ruleViolationCollection = new RuleViolationCollection();
            $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php'));

            $this->assertSame(1, (new Baseline())->prune($ruleViolationCollection, 'baseline.php', $basePath));
            $this->assertSame(<<<'PHP'
                <?php

                declare(strict_types=1);

                /**
                 * This file is part of the Acme package.
                 */

                /**
                 * Baseline definition for production.
                 *
                 * @since Release 1.2.0
                 */

                // Violations to fix gradually.
                return [
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Foo must be final',
                        'file' => 'src/Foo.php',
                        'class' => 'App\Foo',
                        'layer' => 'Source',
                    ],
                ];

                PHP, file_get_contents($basePath . '/baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src']);
        }
    }

    public function testPruneWritesDefaultHeaderWhenReturnIsNotATopLevelStatement(): void
    {
        $basePath = $this->createTempDirectory();

        try {
            file_put_contents($basePath . '/baseline.php', <<<'PHP'
                <?php

                namespace App\Baseline;

                return [
                    [
                        'rule' => 'source.must_be_final',
                        'message' => 'Bar must be final',
                        'file' => 'src/Bar.php',
                        'class' => 'App\Bar',
                        'layer' => 'Source',
                    ],
                ];

                PHP);

            $this->assertSame(1, (new Baseline())->prune(new RuleViolationCollection(), 'baseline.php', $basePath));
            $this->assertSame(<<<'PHP'
                <?php

                declare(strict_types=1);

                return [];

                PHP, file_get_contents($basePath . '/baseline.php'));
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php']);
        }
    }

    public function testInfoLeavesNoLongerFoundCountOutWithoutBaselineOrFullAnalysis(): void
    {
        $baseline = new Baseline();

        $this->assertSame(
            ['file' => null, 'filtered_out' => 0, 'no_longer_found' => null],
            $baseline->info(null, '/project', 0)
        );
        $this->assertSame(
            ['file' => 'baseline.php', 'filtered_out' => 2, 'no_longer_found' => null],
            $baseline->info('baseline.php', '/project', 2, isFullAnalysis: false)
        );
    }

    public function testInfoLineTellsFilteredOutAndNoLongerFoundCounts(): void
    {
        $baseline = new Baseline();

        $this->assertSame(
            'Baseline: not configured.',
            $baseline->infoLine(['file' => null, 'filtered_out' => 0, 'no_longer_found' => null])
        );
        $this->assertSame(
            'Baseline [baseline.php]: 1 violation filtered out.',
            $baseline->infoLine(['file' => 'baseline.php', 'filtered_out' => 1, 'no_longer_found' => null])
        );
        $this->assertSame(
            'Baseline [baseline.php]: 2 violations filtered out.',
            $baseline->infoLine(['file' => 'baseline.php', 'filtered_out' => 2, 'no_longer_found' => null])
        );
        $this->assertSame(
            'Baseline [baseline.php]: 2 violations filtered out, 1 no longer found.',
            $baseline->infoLine(['file' => 'baseline.php', 'filtered_out' => 2, 'no_longer_found' => 1])
        );
    }

    public function testFilterDistinguishesInvalidUtf8Signatures(): void
    {
        $basePath                = $this->createTempDirectory();
        $baseline                = $basePath . '/baseline.php';
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation($basePath . '/src/Foo.php', "Foo \xB1", Foo::class));
        $ruleViolationCollection->add($this->violation($basePath . '/src/Bar.php', "Bar \xB1", 'App\Bar'));

        mkdir($basePath . '/src');
        file_put_contents($basePath . '/src/Foo.php', '<?php');
        file_put_contents($basePath . '/src/Bar.php', '<?php');

        try {
            file_put_contents($baseline, <<<'PHP'
<?php

declare(strict_types=1);

return [
    [
        'rule' => 'source.must_be_final',
        'message' => "Foo \xB1",
        'file' => 'src/Foo.php',
        'class' => 'App\Foo',
        'layer' => 'Source',
    ],
];
PHP);

            $filtered = (new Baseline())->filter($ruleViolationCollection, 'baseline.php', $basePath);

            $this->assertCount(1, $filtered);

            foreach ($filtered as $violation) {
                $this->assertSame("Bar \xB1", $violation->message);
            }
        } finally {
            $this->removeTempDirectory($basePath, ['baseline.php', 'src/Foo.php', 'src/Bar.php', 'src']);
        }
    }

    public function testBaselineStaysPortableWhenMessageSpellsPathDifferentlyFromFile(): void
    {
        $root      = $this->createTempDirectory();
        $aliceBase = $root . '/alice';
        $bobBase   = $root . '/bob';
        mkdir($aliceBase);
        mkdir($aliceBase . '/src');
        file_put_contents($aliceBase . '/src/Foo.php', '<?php');
        mkdir($bobBase);
        mkdir($bobBase . '/src');
        file_put_contents($bobBase . '/src/Foo.php', '<?php');

        // A rule that embeds the file path in its message, but spelled differently
        // from the `file` field (unresolved "..", backslashes on Windows, ...).
        $collectionFor = static function (string $basePath): RuleViolationCollection {
            $ruleViolationCollection = new RuleViolationCollection();
            $ruleViolationCollection->add(new RuleViolation(
                message:   sprintf('File [%s] must use UTF-8 without BOM', $basePath . '/src/../src/Foo.php'),
                file:      $basePath . '/src/Foo.php',
                line:      1,
                className: '',
                ruleKey:   'psr1.files.must_use_utf8_without_bom',
            ));

            return $ruleViolationCollection;
        };

        try {
            // Machine A generates the baseline and commits it.
            (new Baseline())->generate($collectionFor($aliceBase), 'baseline.php', $aliceBase);
            copy($aliceBase . '/baseline.php', $bobBase . '/baseline.php');

            $stored = require $bobBase . '/baseline.php';
            $this->assertIsArray($stored);
            $this->assertIsArray($stored[0]);
            $this->assertIsString($stored[0]['message']);
            $this->assertStringNotContainsString(
                $aliceBase,
                $stored[0]['message'],
                "Baseline message must not leak the generating machine's absolute path",
            );

            // Machine B checks out the same code somewhere else; the identical
            // violation must be suppressed by the committed baseline.
            $remaining = (new Baseline())->filter($collectionFor($bobBase), 'baseline.php', $bobBase);

            $this->assertFalse($remaining->hasViolations());
        } finally {
            $this->removeTempDirectory($root, [
                'alice/baseline.php',
                'alice/src/Foo.php',
                'alice/src',
                'alice',
                'bob/baseline.php',
                'bob/src/Foo.php',
                'bob/src',
                'bob',
            ]);
        }
    }

    public function testBaselineStaysPortableForFileOutsideBasePath(): void
    {
        $root = $this->createTempDirectory();

        // A monorepo where composer.json maps "Shared\\" to "../shared/src/", so the
        // analysed file lives outside the project root.
        foreach (['alice', 'bob'] as $machine) {
            mkdir($root . '/' . $machine);
            mkdir($root . '/' . $machine . '/app');
            mkdir($root . '/' . $machine . '/shared');
            mkdir($root . '/' . $machine . '/shared/src');
            file_put_contents($root . '/' . $machine . '/shared/src/Thing.php', '<?php');
        }

        $collectionFor = function (string $machineRoot): RuleViolationCollection {
            $ruleViolationCollection = new RuleViolationCollection();
            $ruleViolationCollection->add($this->violation($machineRoot . '/shared/src/Thing.php'));

            return $ruleViolationCollection;
        };

        try {
            (new Baseline())->generate($collectionFor($root . '/alice'), 'baseline.php', $root . '/alice/app');
            copy($root . '/alice/app/baseline.php', $root . '/bob/app/baseline.php');

            $stored = require $root . '/bob/app/baseline.php';
            $this->assertIsArray($stored);
            $this->assertIsArray($stored[0]);
            $this->assertSame('../shared/src/Thing.php', $stored[0]['file']);

            $remaining = (new Baseline())->filter($collectionFor($root . '/bob'), 'baseline.php', $root . '/bob/app');

            $this->assertFalse($remaining->hasViolations());
        } finally {
            $this->removeTempDirectory($root, [
                'alice/app/baseline.php',
                'alice/app',
                'alice/shared/src/Thing.php',
                'alice/shared/src',
                'alice/shared',
                'alice',
                'bob/app/baseline.php',
                'bob/app',
                'bob/shared/src/Thing.php',
                'bob/shared/src',
                'bob/shared',
                'bob',
            ]);
        }
    }

    private function createTempDirectory(): string
    {
        $basePath = sys_get_temp_dir() . '/structarmed-baseline-' . bin2hex(random_bytes(6));
        mkdir($basePath);

        return $basePath;
    }

    /**
     * @param list<string> $paths
     */
    private function removeTempDirectory(string $basePath, array $paths = []): void
    {
        foreach ($paths as $path) {
            $absolutePath = $basePath . '/' . $path;

            if (is_dir($absolutePath)) {
                rmdir($absolutePath);

                continue;
            }

            if (file_exists($absolutePath)) {
                unlink($absolutePath);
            }
        }

        rmdir($basePath);
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    private function duplicateViolationCounts(): iterable
    {
        yield '1 baseline entry, 1 matching violation' => [1, 1, 0];
        yield '1 baseline entry, 2 matching violations' => [1, 2, 1];
        yield '2 baseline entries, 3 matching violations' => [2, 3, 1];
        yield '2 baseline entries, 1 matching violation' => [2, 1, 0];
    }

    private function violation(
        string $file,
        string $message = 'Foo must be final',
        string $className = Foo::class
    ): RuleViolation {
        return new RuleViolation($message, $file, 1, $className, 'Source', 'source.must_be_final');
    }

    private function keywordConstantViolation(string $file, int $line): RuleViolation
    {
        return new RuleViolation(
            message: 'Keyword constant [TRUE] must use lowercase [true]',
            file: $file,
            line: $line,
            className: '',
            ruleKey: 'psr12.files.must_use_lowercase_keyword_constants',
        );
    }
}
