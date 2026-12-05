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
 * @internal
 */
final readonly class AnalysisNodeTraverser
{
    public function __construct(private AnalysisNodeVisitor $analysisNodeVisitor)
    {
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
        if ($this->analysisNodeVisitor->enterNode($node) !== NodeVisitor::DONT_TRAVERSE_CHILDREN) {
            foreach ($node->getSubNodeNames() as $subNodeName) {
                $subNode = $node->$subNodeName;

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

        $this->analysisNodeVisitor->leaveNode($node);
    }
}
