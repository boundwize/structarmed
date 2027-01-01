<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Dependency;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\Dependency\CircularDependencyDetector;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_reverse;
use function explode;
use function implode;
use function sort;
use function sprintf;
use function str_replace;

#[CoversClass(CircularDependencyDetector::class)]
final class CircularDependencyDetectorTest extends TestCase
{
    /**
     * @param array<string, int>          $links        'From>To' => number of references
     * @param list<string>                $expected     '<rule key>  <message>', sorted
     * @param list<array{string, string}> $allowedPairs
     */
    #[DataProvider('provideLayerGraphs')]
    public function testReportsCircularLayerDependencies(array $links, array $expected, array $allowedPairs = []): void
    {
        $this->assertSame($expected, $this->violations($links, $allowedPairs));

        // The order the references arrive in varies between runs.
        $this->assertSame($expected, $this->violations(array_reverse($links, true), $allowedPairs));
    }

    /**
     * @return iterable<string, array{0: array<string, int>, 1: list<string>, 2?: list<array{string, string}>}>
     */
    public static function provideLayerGraphs(): iterable
    {
        yield 'no references' => [
            [],
            [],
        ];

        yield 'one-way dependencies' => [
            ['A>B' => 2, 'B>C' => 1, 'A>C' => 1],
            [],
        ];

        yield 'pair is reported on the direction with fewer references' => [
            ['A>B' => 2, 'B>A' => 1],
            [
                'circular.B  Layers [B] and [A] depend on each other: [App\B\Class1] uses [App\A\Target1]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'pair with equal counts is reported on both directions' => [
            ['A>B' => 2, 'B>A' => 2],
            [
                'circular.A  Layers [A] and [B] depend on each other: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
                'circular.A  Layers [A] and [B] depend on each other: [App\A\Class2] uses [App\B\Target2]'
                    . ". Allow with except: ['A' => 'B']",
                'circular.B  Layers [B] and [A] depend on each other: [App\B\Class1] uses [App\A\Target1]'
                    . ". Allow with except: ['A' => 'B']",
                'circular.B  Layers [B] and [A] depend on each other: [App\B\Class2] uses [App\A\Target2]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'loop is reported once, on its link with the fewest references' => [
            ['A>B' => 2, 'B>C' => 1, 'C>A' => 3],
            [
                'circular.B  Layers form a circular dependency [A → B → C → A]: [App\B\Class1] uses [App\C\Target1]'
                    . ". Allow with except: ['B' => 'C']",
            ],
        ];

        yield 'links with equal counts are told apart by layer name' => [
            ['C>A' => 1, 'B>C' => 1, 'A>B' => 1],
            [
                'circular.A  Layers form a circular dependency [A → B → C → A]: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'loop through the reported direction of a pair goes with it' => [
            ['A>B' => 1, 'B>C' => 1, 'C>A' => 1, 'B>A' => 2],
            [
                'circular.A  Layers [A] and [B] depend on each other: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'pair in another group does not hide a loop' => [
            ['A>B' => 1, 'B>C' => 1, 'C>A' => 1, 'C>X' => 1, 'X>Y' => 1, 'Y>X' => 2],
            [
                'circular.A  Layers form a circular dependency [A → B → C → A]: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
                'circular.X  Layers [X] and [Y] depend on each other: [App\X\Class1] uses [App\Y\Target1]'
                    . ". Allow with except: ['X' => 'Y']",
            ],
        ];

        yield 'shortest loop of a group is the one reported' => [
            ['A>B' => 1, 'B>C' => 5, 'C>D' => 5, 'D>A' => 5, 'B>D' => 2],
            [
                'circular.A  Layers form a circular dependency [A → B → D → A]: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'shortest loop need not pass the first layer of its group' => [
            ['A>B' => 1, 'B>C' => 2, 'C>D' => 2, 'D>B' => 2, 'D>A' => 1],
            [
                'circular.B  Layers form a circular dependency [B → C → D → B]: [App\B\Class1] uses [App\C\Target1]'
                    . ". Allow with except: ['B' => 'C']",
                'circular.B  Layers form a circular dependency [B → C → D → B]: [App\B\Class2] uses [App\C\Target2]'
                    . ". Allow with except: ['B' => 'C']",
            ],
        ];

        yield 'later start improves a longer loop sharing the weakest link' => [
            ['A>B' => 2, 'B>C' => 2, 'C>D' => 1, 'D>E' => 2, 'E>A' => 2, 'D>F' => 2, 'F>G' => 2, 'G>C' => 2],
            [
                'circular.C  Layers form a circular dependency [C → D → F → G → C]:'
                    . " [App\C\Class1] uses [App\D\Target1]. Allow with except: ['C' => 'D']",
            ],
        ];

        yield 'converging paths keep the first predecessor and report both loops' => [
            ['A>B' => 1, 'A>C' => 1, 'B>D' => 2, 'C>D' => 2, 'D>E' => 2, 'E>A' => 2],
            [
                'circular.A  Layers form a circular dependency [A → B → D → E → A]:'
                    . " [App\A\Class1] uses [App\B\Target1]. Allow with except: ['A' => 'B']",
                'circular.A  Layers form a circular dependency [A → C → D → E → A]:'
                    . " [App\A\Class1] uses [App\C\Target1]. Allow with except: ['A' => 'C']",
            ],
        ];

        yield 'equal longer loops keep the earliest start' => [
            ['A>B' => 2, 'B>C' => 1, 'C>D' => 2, 'D>A' => 2, 'C>E' => 2, 'E>F' => 2, 'F>B' => 2],
            [
                'circular.B  Layers form a circular dependency [A → B → C → D → A]:'
                    . " [App\B\Class1] uses [App\C\Target1]. Allow with except: ['B' => 'C']",
            ],
        ];

        yield 'loops sharing a layer are each reported, by layer name' => [
            ['A>C' => 1, 'C>D' => 1, 'D>A' => 1, 'A>B' => 1, 'B>D' => 1],
            [
                'circular.A  Layers form a circular dependency [A → B → D → A]: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
                'circular.A  Layers form a circular dependency [A → C → D → A]: [App\A\Class1] uses [App\C\Target1]'
                    . ". Allow with except: ['A' => 'C']",
            ],
        ];

        yield 'loop beside a pair is reported as well' => [
            ['A>B' => 2, 'B>A' => 1, 'A>C' => 1, 'C>D' => 1, 'D>A' => 1],
            [
                'circular.A  Layers form a circular dependency [A → C → D → A]: [App\A\Class1] uses [App\C\Target1]'
                    . ". Allow with except: ['A' => 'C']",
                'circular.B  Layers [B] and [A] depend on each other: [App\B\Class1] uses [App\A\Target1]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'loop through the other direction of a pair is reported as well' => [
            ['A>B' => 2, 'B>A' => 1, 'B>C' => 1, 'C>A' => 1],
            [
                'circular.B  Layers [B] and [A] depend on each other: [App\B\Class1] uses [App\A\Target1]'
                    . ". Allow with except: ['A' => 'B']",
                'circular.B  Layers form a circular dependency [A → B → C → A]: [App\B\Class1] uses [App\C\Target1]'
                    . ". Allow with except: ['B' => 'C']",
            ],
        ];

        yield 'one reported link can open several loops' => [
            ['A>B' => 1, 'B>C' => 2, 'C>A' => 2, 'B>D' => 2, 'D>A' => 2],
            [
                'circular.A  Layers form a circular dependency [A → B → C → A]: [App\A\Class1] uses [App\B\Target1]'
                    . ". Allow with except: ['A' => 'B']",
            ],
        ];

        yield 'allowed pair, in the order given' => [
            ['A>B' => 2, 'B>A' => 1],
            [],
            [['A', 'B']],
        ];

        yield 'allowed pair, in the other order' => [
            ['A>B' => 2, 'B>A' => 1],
            [],
            [['B', 'A']],
        ];

        yield 'allowed pair opens a loop' => [
            ['A>B' => 1, 'B>C' => 1, 'C>A' => 1],
            [],
            [['C', 'A']],
        ];

        yield 'allowed pair leaves the other pairs reported' => [
            ['A>B' => 1, 'B>A' => 1, 'B>C' => 1, 'C>B' => 2],
            [
                'circular.B  Layers [B] and [C] depend on each other: [App\B\Class1] uses [App\C\Target1]'
                    . ". Allow with except: ['B' => 'C']",
            ],
            [['A', 'B']],
        ];

        yield 'numeric layer names' => [
            ['1>2' => 1, '2>1' => 2],
            [
                'circular.1  Layers [1] and [2] depend on each other: [App\1\Class1] uses [App\2\Target1]'
                    . ". Allow with except: ['1' => '2']",
            ],
        ];

        yield 'longer loop with numeric layer names' => [
            ['0>10' => 1, '10>2' => 2, '2>3' => 2, '3>0' => 2],
            [
                'circular.0  Layers form a circular dependency [0 → 10 → 2 → 3 → 0]:'
                    . ' [App\0\Class1] uses [App\10\Target1]. Allow with except: '
                    . "['10' => '0']",
            ],
        ];

        // ['0' => '1'] is a list, which forbidCircularDependencies() rejects.
        yield 'layer named 0 is never the key of the allowed pair' => [
            ['0>1' => 1, '1>0' => 2],
            [
                'circular.0  Layers [0] and [1] depend on each other: [App\0\Class1] uses [App\1\Target1]'
                    . ". Allow with except: ['1' => '0']",
            ],
        ];
    }

    public function testViolationPointsAtTheReportedClass(): void
    {
        $circularDependencyDetector = new CircularDependencyDetector();
        $circularDependencyDetector->addReference($this->classNode('App\B\Foo', 'B'), 'App\A\Bar', 'A');
        $circularDependencyDetector->addReference($this->classNode('App\A\Bar', 'A'), 'App\B\Foo', 'B');
        $circularDependencyDetector->addReference($this->classNode('App\A\Baz', 'A'), 'App\B\Foo', 'B');

        $violations = $circularDependencyDetector->violations();

        $this->assertCount(1, $violations);
        // The except entry is keyed by the layer name that sorts first,
        // whichever direction is reported.
        $this->assertSame(
            [
                'rule'    => 'circular.B',
                'message' => 'Layers [B] and [A] depend on each other: [App\B\Foo] uses [App\A\Bar].'
                    . " Allow with except: ['A' => 'B']",
                'file'    => '/src/App/B/Foo.php',
                'line'    => 7,
                'class'   => 'App\B\Foo',
                'layer'   => 'B',
            ],
            $violations[0]->toArray()
        );
    }

    public function testViolationPointsAtTheReportedFunction(): void
    {
        $circularDependencyDetector = new CircularDependencyDetector();
        $circularDependencyDetector->addReference(
            new FunctionNode('App\B\make_bar', '/src/App/B/functions.php', 9, 'B'),
            'App\A\Bar',
            'A'
        );
        $circularDependencyDetector->addReference($this->classNode('App\A\Bar', 'A'), 'App\B\Foo', 'B');
        $circularDependencyDetector->addReference($this->classNode('App\A\Baz', 'A'), 'App\B\Foo', 'B');

        $violations = $circularDependencyDetector->violations();

        $this->assertCount(1, $violations);
        $this->assertSame(
            [
                'rule'     => 'circular.B',
                'message'  => 'Layers [B] and [A] depend on each other: [App\B\make_bar()] uses [App\A\Bar].'
                    . " Allow with except: ['A' => 'B']",
                'file'     => '/src/App/B/functions.php',
                'line'     => 9,
                'class'    => 'App\B\make_bar',
                'layer'    => 'B',
                'function' => 'App\B\make_bar',
            ],
            $violations[0]->toArray()
        );
    }

    public function testLongChainWithAndWithoutAClosingReference(): void
    {
        $links  = [];
        $layers = ['Layer000'];

        for ($index = 1; $index < 256; ++$index) {
            $layer                                     = sprintf('Layer%03d', $index);
            $links[$layers[$index - 1] . '>' . $layer] = 1;
            $layers[]                                  = $layer;
        }

        $this->assertSame([], $this->violations($links, []));

        $links['Layer255>Layer000'] = 1;
        $layers[]                   = 'Layer000';

        $expected = [
            'circular.Layer000  Layers form a circular dependency [' . implode(' → ', $layers) . ']:'
                . ' [App\Layer000\Class1] uses [App\Layer001\Target1].'
                . " Allow with except: ['Layer000' => 'Layer001']",
        ];

        $this->assertSame($expected, $this->violations($links, []));
        $this->assertSame($expected, $this->violations(array_reverse($links, true), []));
    }

    public function testDeepChainWithCyclesAndCompletedBranches(): void
    {
        $links = [];

        for ($index = 0; $index < 1024; ++$index) {
            $links[sprintf('Layer%04d>Layer%04d', $index, $index + 1)] = 1;
        }

        $this->assertSame([], $this->violations($links, []));

        // The deepest branch completes its own component before the walk
        // returns to a second cycle. Both cycles also reach a completed sink.
        $links['Layer1024>X'] = 1;
        $links['X>Y']         = 1;
        $links['Y>Layer1024'] = 1;
        $links['Y>Sink']      = 1;
        $links['Layer0512>A'] = 1;
        $links['A>B']         = 1;
        $links['B>Layer0512'] = 1;
        $links['B>Sink']      = 1;

        $expected = [
            'circular.A  Layers form a circular dependency [A → B → Layer0512 → A]:'
                . " [App\A\Class1] uses [App\B\Target1]. Allow with except: ['A' => 'B']",
            'circular.Layer1024  Layers form a circular dependency [Layer1024 → X → Y → Layer1024]:'
                . ' [App\Layer1024\Class1] uses [App\X\Target1].'
                . " Allow with except: ['Layer1024' => 'X']",
        ];

        $this->assertSame($expected, $this->violations($links, []));
        $this->assertSame($expected, $this->violations(array_reverse($links, true), []));
    }

    /**
     * @param array<string, int>          $links
     * @param list<array{string, string}> $allowedPairs
     * @return list<string>
     */
    private function violations(array $links, array $allowedPairs): array
    {
        $circularDependencyDetector = new CircularDependencyDetector($allowedPairs);

        foreach ($links as $link => $count) {
            [$from, $to] = explode('>', (string) $link);

            for ($number = 1; $number <= $count; ++$number) {
                $circularDependencyDetector->addReference(
                    $this->classNode(sprintf('App\%s\Class%d', $from, $number), $from),
                    sprintf('App\%s\Target%d', $to, $number),
                    $to
                );
            }
        }

        $violations = array_map(
            static fn (RuleViolation $ruleViolation): string => sprintf(
                '%s  %s',
                $ruleViolation->ruleKey,
                $ruleViolation->message
            ),
            $circularDependencyDetector->violations()
        );

        sort($violations);

        return $violations;
    }

    private function classNode(string $className, string $layer): ClassNode
    {
        return new ClassNode(
            className:   $className,
            file:        '/src/' . str_replace('\\', '/', $className) . '.php',
            line:        7,
            layer:       $layer,
            extends:     null,
            isAbstract:  false,
            isFinal:     true,
            isInterface: false,
            isReadonly:  false,
        );
    }
}
