<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Fixer\PhpParser;

use Boundwize\StructArmed\Rule\Fixer\PhpParser\SharedTraversalVisitor;
use PhpParser\Node;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(SharedTraversalVisitor::class)]
final class SharedTraversalVisitorTest extends TestCase
{
    public function testForwardsEveryCallAndAllowedReturnToTheWrappedVisitor(): void
    {
        $nop         = new Nop();
        $replacement = new Nop();
        $nodeVisitor = new class ($replacement) extends NodeVisitorAbstract {
            public function __construct(private readonly Nop $nop)
            {
            }

            /** @return Node[] */
            public function beforeTraverse(array $nodes): array
            {
                return [$this->nop];
            }

            public function enterNode(Node $node): Nop
            {
                return $this->nop;
            }

            public function leaveNode(Node $node): int
            {
                return NodeVisitor::REMOVE_NODE;
            }

            /** @return Node[] */
            public function afterTraverse(array $nodes): array
            {
                return [$this->nop, $this->nop];
            }
        };

        $sharedTraversalVisitor = new SharedTraversalVisitor($nodeVisitor);

        $this->assertSame([$replacement], $sharedTraversalVisitor->beforeTraverse([$nop]));
        $this->assertSame($replacement, $sharedTraversalVisitor->enterNode($nop));
        $this->assertSame(NodeVisitor::REMOVE_NODE, $sharedTraversalVisitor->leaveNode($nop));
        $this->assertSame([$replacement, $replacement], $sharedTraversalVisitor->afterTraverse([$nop]));

        $noopVisitor = new SharedTraversalVisitor(new class extends NodeVisitorAbstract {
        });

        $this->assertNull($noopVisitor->enterNode($nop));
        $this->assertNull($noopVisitor->leaveNode($nop));
    }

    /** @return iterable<string, array{int, string}> */
    public static function provideForbiddenReturns(): iterable
    {
        yield 'skip children' => [NodeVisitor::DONT_TRAVERSE_CHILDREN, 'NodeVisitor::DONT_TRAVERSE_CHILDREN'];
        yield 'skip current and children' => [
            NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN,
            'NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN',
        ];
        yield 'stop traversal' => [NodeVisitor::STOP_TRAVERSAL, 'NodeVisitor::STOP_TRAVERSAL'];
    }

    #[DataProvider('provideForbiddenReturns')]
    public function testRefusesReturnThatHidesNodesFromTheOtherVisitors(int $return, string $constant): void
    {
        $sharedTraversalVisitor = new SharedTraversalVisitor(new class ($return) extends NodeVisitorAbstract {
            public function __construct(private readonly int $return)
            {
            }

            public function enterNode(Node $node): int
            {
                return $this->return;
            }
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('::enterNode() may not return ' . $constant . ':');

        $sharedTraversalVisitor->enterNode(new Nop());
    }

    public function testRefusesStopTraversalFromLeaveNode(): void
    {
        $sharedTraversalVisitor = new SharedTraversalVisitor(new class extends NodeVisitorAbstract {
            public function leaveNode(Node $node): int
            {
                return NodeVisitor::STOP_TRAVERSAL;
            }
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('::leaveNode() may not return NodeVisitor::STOP_TRAVERSAL:');

        $sharedTraversalVisitor->leaveNode(new Nop());
    }
}
