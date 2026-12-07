<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Fixer\PhpParser;

use PhpParser\Node;
use PhpParser\NodeVisitor;
use RuntimeException;

use function is_int;
use function sprintf;

/**
 * Wraps a fixer visitor that shares a single traversal with the other fixer
 * visitors of the same file. A return value that skips nodes or stops the
 * traversal would hide those nodes from the other visitors and silently drop
 * their fixes, so it is refused with an exception instead.
 *
 * @internal
 */
final readonly class SharedTraversalVisitor implements NodeVisitor
{
    private const FORBIDDEN_RETURNS = [
        NodeVisitor::DONT_TRAVERSE_CHILDREN             => 'NodeVisitor::DONT_TRAVERSE_CHILDREN',
        NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN => 'NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN',
        NodeVisitor::STOP_TRAVERSAL                     => 'NodeVisitor::STOP_TRAVERSAL',
    ];

    public function __construct(private NodeVisitor $nodeVisitor)
    {
    }

    /**
     * @param Node[] $nodes
     * @return Node[]|null
     */
    public function beforeTraverse(array $nodes): ?array
    {
        return $this->nodeVisitor->beforeTraverse($nodes);
    }

    /** @return Node|Node[]|int|null */
    public function enterNode(Node $node): Node|array|int|null
    {
        return $this->guard($this->nodeVisitor->enterNode($node), 'enterNode');
    }

    /** @return Node|Node[]|int|null */
    public function leaveNode(Node $node): Node|array|int|null
    {
        return $this->guard($this->nodeVisitor->leaveNode($node), 'leaveNode');
    }

    /**
     * @param Node[] $nodes
     * @return Node[]|null
     */
    public function afterTraverse(array $nodes): ?array
    {
        return $this->nodeVisitor->afterTraverse($nodes);
    }

    /**
     * @param Node|Node[]|int|null $return
     * @return Node|Node[]|int|null
     */
    private function guard(Node|array|int|null $return, string $method): Node|array|int|null
    {
        if (! is_int($return) || ! isset(self::FORBIDDEN_RETURNS[$return])) {
            return $return;
        }

        $nodeVisitor = $this->nodeVisitor;

        throw new RuntimeException(sprintf(
            '%s::%s() may not return %s: fixer visitors of a file share one traversal,'
            . ' so the other visitors would never reach the skipped nodes.'
            . ' Return null and ignore the nodes inside the visitor instead.',
            $nodeVisitor::class,
            $method,
            self::FORBIDDEN_RETURNS[$return],
        ));
    }
}
