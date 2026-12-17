<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeTraverser;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FunctionLikeAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\MethodAnalysis;
use Boundwize\StructArmed\LayerResolver\Resolvers\NamespaceLayerResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_map;
use function str_replace;

#[CoversClass(AnalysisNodeCollector::class)]
#[CoversClass(FunctionLikeAnalysis::class)]
#[CoversClass(MethodAnalysis::class)]
final class FunctionLikeNestingDepthCollectionTest extends TestCase
{
    #[DataProvider('provideBodies')]
    public function testCollectsTheDeepestNestingLevelOfAFunctionBodyAndOfAClosureBody(
        string $body,
        int $expectedDepth
    ): void {
        $code = str_replace('// BODY', $body, <<<'PHP'
            <?php

            namespace App;

            function run(array $rows, int $a, int $b): mixed
            {
                // BODY
            }

            $run = static function (array $rows, int $a, int $b): mixed {
                // BODY
            };

            PHP);

        $analysisNodeCollector = $this->collect($code);

        $this->assertSame($expectedDepth, $analysisNodeCollector->getFunctionNodes()[0]->nestingDepth);
        $this->assertSame($expectedDepth, $analysisNodeCollector->getAnonymousFunctionNodes()[0]->nestingDepth);
    }

    /** @return iterable<string, array{string, int}> */
    public static function provideBodies(): iterable
    {
        yield 'no control structure' => [
            <<<'PHP'
                return $a + $b;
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

                return $b;
                PHP,
            1,
        ];

        yield 'if, loops, switch and try each open a level' => [
            <<<'PHP'
                if ($a) {
                    for ($i = 0; $i < $a; $i++) {
                        foreach ($rows as $row) {
                            while ($b > 0) {
                                do {
                                    switch ($row) {
                                        case 1:
                                            try {
                                                $b--;
                                            } catch (\Throwable) {
                                                $b = 0;
                                            } finally {
                                                $a++;
                                            }
                                    }
                                } while ($b > $row);
                            }
                        }
                    }
                }

                return $b;
                PHP,
            7,
        ];

        yield 'elseif, else and else if are branches at the level of their if' => [
            <<<'PHP'
                if ($a === 1) {
                    return 1;
                } elseif ($a === 2) {
                    foreach ($rows as $row) {
                        $b += $row;
                    }
                } else if ($a === 3) {
                    return 3;
                } else {
                    return 0;
                }

                return $b;
                PHP,
            2,
        ];

        yield 'an if in the braces of an else is one level deeper' => [
            <<<'PHP'
                if ($a === 1) {
                    return 1;
                } else {
                    if ($a === 2) {
                        return 2;
                    }
                }

                return $b;
                PHP,
            2,
        ];

        yield 'a structure after a deeper one counts from the structures still open' => [
            <<<'PHP'
                foreach ($rows as $row) {
                    if ($row) {
                        while ($a > 0) {
                            $a--;
                        }
                    }

                    if ($b) {
                        $b--;
                    }
                }

                if ($a) {
                    return $a;
                }

                return $b;
                PHP,
            3,
        ];
    }

    public function testAnAnonymousFunctionStartsAtItsOwnBodyWhereverItIsWritten(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
            <?php

            namespace App;

            final class Subject
            {
                public function run(array $rows): array
                {
                    foreach ($rows as $row) {
                        if ($row) {
                            $rows = array_filter($rows, function (array $row): bool {
                                foreach ($row as $item) {
                                    if ($item) {
                                        while ($item > 0) {
                                            $item--;
                                        }
                                    }
                                }

                                return true;
                            });
                        }
                    }

                    return array_map(fn (int $row): int => $row > 0 ? $row : 0, $rows);
                }
            }

            function run(array $rows): array
            {
                if ($rows !== []) {
                    $filter = static function (array $row): bool {
                        foreach ($row as $item) {
                            $inner = static function (int $item): int {
                                if ($item > 0) {
                                    for ($i = 0; $i < $item; $i++) {
                                        while ($item > $i) {
                                            do {
                                                $item--;
                                            } while ($item > 1);
                                        }
                                    }
                                }

                                return $item;
                            };

                            if ($inner($item) > 0) {
                                return true;
                            }
                        }

                        return false;
                    };

                    foreach ($rows as $row) {
                        $rows[] = $filter($row);
                    }
                }

                return $rows;
            }

            PHP);

        $this->assertSame(2, $analysisNodeCollector->getClassNodes()[0]->methods[0]->nestingDepth);
        $this->assertSame(2, $analysisNodeCollector->getFunctionNodes()[0]->nestingDepth);
        $this->assertSame(
            [
                ['Closure', 11, 3],
                ['Arrow function', 25, 0],
                ['Closure', 32, 2],
                ['Closure', 34, 4],
            ],
            array_map(
                static fn (AnonymousFunctionNode $anonymousFunctionNode): array => [
                    $anonymousFunctionNode->getType(),
                    $anonymousFunctionNode->line,
                    $anonymousFunctionNode->nestingDepth,
                ],
                $analysisNodeCollector->getAnonymousFunctionNodes()
            )
        );
    }

    public function testAFunctionDeclaredInAnotherBodyStartsAtItsOwnBody(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
            <?php

            namespace App;

            final class Subject
            {
                public function run(int $a): int
                {
                    if ($a) {
                        function inMethod(int $a): int
                        {
                            if ($a > 1) {
                                if ($a > 2) {
                                    return 2;
                                }
                            }

                            return 0;
                        }
                    }

                    return inMethod($a);
                }
            }

            function outer(int $a): int
            {
                if ($a) {
                    if ($a > 1) {
                        if ($a > 2) {
                            function inFunction(int $a): int
                            {
                                while ($a > 0) {
                                    $a--;
                                }

                                return $a;
                            }
                        }
                    }
                }

                return inFunction($a);
            }

            PHP);

        $this->assertSame(1, $analysisNodeCollector->getClassNodes()[0]->methods[0]->nestingDepth);
        $this->assertSame(
            ['App\inMethod' => 2, 'App\outer' => 3, 'App\inFunction' => 1],
            array_column($analysisNodeCollector->getFunctionNodes(), 'nestingDepth', 'functionName')
        );
    }

    public function testAClassWrittenInAFunctionLikeIsNotPartOfItsBody(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
            <?php

            namespace App;

            function make(int $a): object
            {
                if ($a) {
                    return new class {
                        public int $count = 0 {
                            set {
                                if ($value > 0) {
                                    if ($value > 1) {
                                        if ($value > 2) {
                                            $this->count = $value;
                                        }
                                    }
                                }
                            }
                        }

                        public function inner(array $rows): int
                        {
                            foreach ($rows as $row) {
                                foreach ($row as $item) {
                                    $this->count += $item;
                                }
                            }

                            return $this->count;
                        }
                    };
                }

                return new \stdClass();
            }

            $make = static function (int $a): object {
                return new class {
                    public function inner(int $a): int
                    {
                        if ($a) {
                            return 1;
                        }

                        return 0;
                    }
                };
            };

            PHP);

        $this->assertSame(1, $analysisNodeCollector->getFunctionNodes()[0]->nestingDepth);
        $this->assertSame(0, $analysisNodeCollector->getAnonymousFunctionNodes()[0]->nestingDepth);
        $this->assertSame(
            [2, 1],
            array_map(
                static fn (AnonymousClassNode $anonymousClassNode): int
                    => $anonymousClassNode->methods[0]->nestingDepth,
                $analysisNodeCollector->getAnonymousClassNodes()
            )
        );
    }

    public function testTopLevelStructuresBelongToNoBody(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
            <?php

            namespace App;

            if (PHP_VERSION_ID > 80400) {
                foreach ([1, 2] as $item) {
                    $run = static function (int $item): int {
                        if ($item) {
                            return 1;
                        }

                        return 0;
                    };

                    function conditional(int $item): int
                    {
                        return $item;
                    }
                }
            }

            PHP);

        $this->assertSame(1, $analysisNodeCollector->getAnonymousFunctionNodes()[0]->nestingDepth);
        $this->assertSame(0, $analysisNodeCollector->getFunctionNodes()[0]->nestingDepth);
    }

    private function collect(string $code): AnalysisNodeCollector
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse($code) ?? [];

        $analysisNodeCollector = new AnalysisNodeCollector(
            new NamespaceLayerResolver(['Source' => 'src/'], '/structarmed-test-project')
        );
        $analysisNodeCollector->setCurrentFile('/structarmed-test-project/src/functions.php', $parser->getTokens());

        (new AnalysisNodeTraverser(new AnalysisNodeVisitor($analysisNodeCollector)))->traverse($ast);

        return $analysisNodeCollector;
    }
}
