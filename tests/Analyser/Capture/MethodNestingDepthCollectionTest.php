<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeTraverser;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\MethodAnalysis;
use Boundwize\StructArmed\LayerResolver\Resolvers\NamespaceLayerResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_column;
use function str_replace;

#[CoversClass(AnalysisNodeCollector::class)]
#[CoversClass(MethodAnalysis::class)]
final class MethodNestingDepthCollectionTest extends TestCase
{
    #[DataProvider('provideMethodBodies')]
    public function testCollectsTheDeepestNestingLevelOfAMethodBody(string $body, int $expectedDepth): void
    {
        $code = str_replace('// BODY', $body, <<<'PHP'
            <?php

            namespace App;

            final class Subject
            {
                public function run(array $rows, int $a, int $b): mixed
                {
                    // BODY
                }
            }

            PHP);

        $this->assertSame($expectedDepth, $this->collect($code)->getClassNodes()[0]->methods[0]->nestingDepth);
    }

    /** @return iterable<string, array{string, int}> */
    public static function provideMethodBodies(): iterable
    {
        yield 'no control structure' => [
            <<<'PHP'
                return $a + $b;
                PHP,
            0,
        ];

        yield 'a ternary, a match and boolean operators are expressions, not levels' => [
            <<<'PHP'
                return $a && $b
                    ? match (true) {
                        $a > 1  => $rows[0] ?? null,
                        default => $b ?: null,
                    }
                    : null;
                PHP,
            0,
        ];

        yield 'sequential structures share a level' => [
            <<<'PHP'
                if ($a) {
                    $b++;
                }

                foreach ($rows as $row) {
                    $b += $row;
                }

                while ($a > 0) {
                    $a--;
                }

                return $b;
                PHP,
            1,
        ];

        yield 'each loop kind opens a level' => [
            <<<'PHP'
                for ($i = 0; $i < $a; $i++) {
                    foreach ($rows as $row) {
                        while ($b > 0) {
                            do {
                                $b--;
                            } while ($b > $row);
                        }
                    }
                }

                return $b;
                PHP,
            4,
        ];

        yield 'elseif and else are branches at the level of their if' => [
            <<<'PHP'
                if ($a === 1) {
                    return 1;
                } elseif ($a === 2) {
                    foreach ($rows as $row) {
                        $b += $row;
                    }
                } else {
                    while ($b > 0) {
                        $b--;
                    }
                }

                return $b;
                PHP,
            2,
        ];

        yield 'else if continues the chain like elseif' => [
            <<<'PHP'
                if ($a === 1) {
                    return 1;
                } else if ($a === 2) {
                    return 2;
                } else /* three */ if ($a === 3) {
                    return 3;
                } else
                    // four
                    if ($a === 4) {
                        return 4;
                    } else {
                        return 0;
                    }
                PHP,
            1,
        ];

        yield 'a structure in an else if branch is one level deeper than the chain' => [
            <<<'PHP'
                if ($a === 1) {
                    return 1;
                } else if ($a === 2) {
                    foreach ($rows as $row) {
                        $b += $row;
                    }
                }

                return $b;
                PHP,
            2,
        ];

        yield 'an if written inside the braces of an else is nested' => [
            <<<'PHP'
                if ($a === 1) {
                    return 1;
                } else {
                    if ($a === 2) {
                        return 2;
                    }
                }

                return 0;
                PHP,
            2,
        ];

        yield 'an if written in an alternative-syntax else is nested' => [
            <<<'PHP'
                if ($a === 1):
                    return 1;
                else:
                    if ($a === 2):
                        return 2;
                    endif;
                endif;

                return 0;
                PHP,
            2,
        ];

        yield 'a switch opens one level for all of its cases' => [
            <<<'PHP'
                switch ($a) {
                    case 1:
                        if ($b) {
                            return 1;
                        }

                        break;
                    case 2:
                    default:
                        foreach ($rows as $row) {
                            $b += $row;
                        }
                }

                return $b;
                PHP,
            2,
        ];

        yield 'try, catch and finally are branches of one level' => [
            <<<'PHP'
                try {
                    if ($a) {
                        return 1;
                    }
                } catch (\RuntimeException $exception) {
                    foreach ($rows as $row) {
                        $b += $row;
                    }
                } catch (\Throwable) {
                    return 0;
                } finally {
                    while ($b > 0) {
                        $b--;
                    }
                }

                return $b;
                PHP,
            2,
        ];

        yield 'the deepest level is kept after shallower structures follow' => [
            <<<'PHP'
                if ($a) {
                    if ($b) {
                        if ($rows) {
                            return 1;
                        }
                    }

                    foreach ($rows as $row) {
                        $b += $row;
                    }
                }

                if ($b) {
                    return 2;
                }

                return 0;
                PHP,
            3,
        ];

        yield 'structures without braces nest too, an if ending where its parent ends included' => [
            <<<'PHP'
                if ($a)
                    foreach ($rows as $row)
                        if ($row > $a)
                            while ($b > $row)
                                $b--;

                return $b;
                PHP,
            4,
        ];

        yield 'an else if restores its chain after deeper structures close' => [
            <<<'PHP'
                if ($a === 1) {
                    foreach ($rows as $row) {
                        while ($row > 0) {
                            $row--;
                        }
                    }
                } else /* continue the outer chain */ if ($a === 2) {
                    if ($b)
                        while ($b > 0)
                            if ($rows)
                                $b--;
                } else if ($a === 3) {
                    foreach ($rows as $row) {
                        $b += $row;
                    }
                }

                if ($b) {
                    while ($b > 0) {
                        $b--;
                    }
                }
                PHP,
            4,
        ];

        yield 'enclosing structures resume after a nested class method and function' => [
            <<<'PHP'
                foreach ($rows as $row) {
                    $object = new class {
                        public function inner(int $value): void
                        {
                            if ($value) {
                                while ($value > 0) {
                                    $value--;
                                }
                            }
                        }
                    };
                    $callback = static function (int $value): void {
                        if ($value) {
                            while ($value > 0) {
                                $value--;
                            }
                        }
                    };

                    if ($row) {
                        $callback($row);
                    }
                }

                while ($b > 0) {
                    $b--;
                }
                PHP,
            2,
        ];

        yield 'the body of an anonymous function is not part of the method' => [
            <<<'PHP'
                if ($a) {
                    $filter = static function (array $items): array {
                        foreach ($items as $item) {
                            if ($item) {
                                while ($item > 0) {
                                    $item--;
                                }
                            }
                        }

                        return $items;
                    };

                    return $filter($rows);
                }

                return array_filter($rows, fn (int $row): bool => $row > $b);
                PHP,
            1,
        ];

        yield 'a structure after an anonymous function is counted at its own level' => [
            <<<'PHP'
                if ($a) {
                    $filter = function (array $items): array {
                        if ($items) {
                            if ($items[0]) {
                                return [];
                            }
                        }

                        return $items;
                    };

                    if ($b) {
                        return $filter($rows);
                    }
                }

                return $rows;
                PHP,
            2,
        ];

        yield 'the body of an anonymous class is not part of the method' => [
            <<<'PHP'
                if ($a) {
                    return new class {
                        public function deep(int $a): int
                        {
                            if ($a > 1) {
                                if ($a > 2) {
                                    if ($a > 3) {
                                        return 3;
                                    }
                                }
                            }

                            return 0;
                        }
                    };
                }

                return null;
                PHP,
            1,
        ];

        yield 'the body of a function declared in the method is not part of the method' => [
            <<<'PHP'
                if ($a) {
                    function helper(int $a): int
                    {
                        if ($a > 1) {
                            if ($a > 2) {
                                return 2;
                            }
                        }

                        return 0;
                    }
                }

                return helper($b);
                PHP,
            1,
        ];
    }

    public function testEachMethodHasItsOwnDepth(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
            <?php

            namespace App;

            abstract class Subject
            {
                public function __construct(private int $a)
                {
                }

                public function nested(): int
                {
                    if ($this->a) {
                        if ($this->a > 1) {
                            return 2;
                        }
                    }

                    return 0;
                }

                public function flat(): int
                {
                    return $this->a;
                }

                public function single(): int
                {
                    while ($this->a > 0) {
                        $this->a--;
                    }

                    return $this->a;
                }

                abstract protected function declared(): int;
            }

            PHP);

        $this->assertSame(
            ['__construct' => 0, 'nested' => 2, 'flat' => 0, 'single' => 1, 'declared' => 0],
            array_column($analysisNodeCollector->getClassNodes()[0]->methods, 'nestingDepth', 'name')
        );
    }

    public function testAnAnonymousClassMethodStartsAtItsOwnBody(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
            <?php

            namespace App;

            final class Subject
            {
                public function run(array $rows): object
                {
                    foreach ($rows as $row) {
                        if ($row) {
                            return new class {
                                public function inner(int $a): int
                                {
                                    if ($a) {
                                        return 1;
                                    }

                                    return 0;
                                }
                            };
                        }
                    }

                    return new \stdClass();
                }
            }

            PHP);

        $this->assertSame(2, $analysisNodeCollector->getClassNodes()[0]->methods[0]->nestingDepth);
        $this->assertSame(1, $analysisNodeCollector->getAnonymousClassNodes()[0]->methods[0]->nestingDepth);
    }

    private function collect(string $code): AnalysisNodeCollector
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse($code) ?? [];

        $analysisNodeCollector = new AnalysisNodeCollector(
            new NamespaceLayerResolver(['Source' => 'src/'], '/structarmed-test-project')
        );
        $analysisNodeCollector->setCurrentFile('/structarmed-test-project/src/Subject.php', $parser->getTokens());

        (new AnalysisNodeTraverser(new AnalysisNodeVisitor($analysisNodeCollector)))->traverse($ast);

        return $analysisNodeCollector;
    }
}
