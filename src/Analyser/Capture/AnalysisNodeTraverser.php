<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture;

use PhpParser\Node;
use PhpParser\NodeVisitor;

use function is_array;

/**
 * Walks an AST for the single {@see AnalysisNodeVisitor} in the order of
 * PHP-Parser's NodeTraverser. The capture never replaces, removes or stops
 * on a node, so the visitor loop and the handling of those return values
 * are left out.
 *
 * Node-specific shortcuts are supplied by the visitor.
 * Everything else follows PHP-Parser's child definitions and both callbacks.
 *
 * @internal
 *
 * @phpstan-import-type TraversalShortcut from AnalysisNodeCollector
 */
final readonly class AnalysisNodeTraverser
{
    /** @var array<class-string<Node>, TraversalShortcut> */
    private array $traversalShortcuts;

    public function __construct(private AnalysisNodeVisitor $analysisNodeVisitor)
    {
        $this->traversalShortcuts = $analysisNodeVisitor->getTraversalShortcuts();
    }

    /**
     * @param Node[] $nodes
     * @return Node[] The same nodes, with their names resolved in place.
     */
    public function traverse(array $nodes): array
    {
        $this->analysisNodeVisitor->beforeTraverse($nodes);

        foreach ($nodes as $node) {
            $this->traverseNode($node);
        }

        $this->analysisNodeVisitor->afterTraverse($nodes);

        return $nodes;
    }

    private function traverseNode(Node $node): void
    {
        $shortcut = $this->traversalShortcuts[$node::class] ?? null;

        if ($shortcut === false) {
            return;
        }

        if ($shortcut === true) {
            $this->analysisNodeVisitor->enterShortcutNode($node);
            return;
        }

        if ($shortcut !== null) {
            if (
                ! $shortcut['enter']
                || $this->analysisNodeVisitor->enterShortcutNode($node) !== NodeVisitor::DONT_TRAVERSE_CHILDREN
            ) {
                foreach ($shortcut['children'] as $property) {
                    $child = $node->{$property} ?? null;

                    if ($child instanceof Node) {
                        $this->traverseNode($child);
                    }
                }
            }

            return;
        }

        if ($this->analysisNodeVisitor->enterNode($node) !== NodeVisitor::DONT_TRAVERSE_CHILDREN) {
            $this->traverseChildren($node);
        }

        $this->analysisNodeVisitor->leaveNode($node);
    }

    private function traverseChildren(Node $node): void
    {
        foreach ($node->getSubNodeNames() as $subNodeName) {
            $subNode = $node->{$subNodeName};

            if ($subNode instanceof Node) {
                $this->traverseNode($subNode);
                continue;
            }

            if (! is_array($subNode)) {
                continue;
            }

            foreach ($subNode as $item) {
                if ($item instanceof Node) {
                    $this->traverseNode($item);
                }
            }
        }
    }
}
