<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\NodeVisitor;

use function is_array;
use function is_string;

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
        switch ($node::class) {
            // Match exact classes. Plain names need no visit, but their
            // FullyQualified subclass records dependencies on entry.
            case Identifier::class:
            case VarLikeIdentifier::class:
            case Name::class:
                return;

            // These nodes only need enterNode(). Dynamic variables can
            // have an expression as their name, so use the full walk there.
            case Variable::class:
                if (! is_string($node->name)) {
                    break;
                }
                // fall through
            case FullyQualified::class:
            case String_::class:
            case Int_::class:
            case Float_::class:
                $this->analysisNodeVisitor->enterNode($node);
                return;

            // The resolver and collector only need the child expressions
            // in PHP-Parser order, including an array item's optional key.
            case Arg::class:
                $this->traverseNode($node->value);
                return;
            case ArrayItem::class:
                if ($node->key instanceof Expr) {
                    $this->traverseNode($node->key);
                }

                $this->traverseNode($node->value);
                return;
            case Expression::class:
                $this->traverseNode($node->expr);
                return;
        }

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
