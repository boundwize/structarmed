<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture;

use PhpParser\Node;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Resolves names before collecting facts in the same traversal. A single
 * visitor avoids a second dispatch loop entry and NameResolver's empty
 * leaveNode() call for every AST node.
 *
 * @internal
 *
 * @phpstan-import-type TraversalShortcut from AnalysisNodeCollector
 */
final class AnalysisNodeVisitor extends NameResolver
{
    public function __construct(private readonly AnalysisNodeCollector $collector)
    {
        parent::__construct();
    }

    public function enterNode(Node $node): ?int
    {
        parent::enterNode($node);

        return $this->collector->enterNode($node);
    }

    /**
     * Enters a traversal-shortcut node. NameResolver does no work on those,
     * see AnalysisNodeCollector::TRAVERSAL_CHILDREN, so its enterNode() is
     * not called.
     */
    public function enterShortcutNode(Node $node): ?int
    {
        return $this->collector->enterNode($node);
    }

    /** @return array<class-string<Node>, TraversalShortcut> */
    public function getTraversalShortcuts(): array
    {
        return $this->collector->getTraversalShortcuts();
    }

    public function leaveNode(Node $node): null
    {
        return $this->collector->leaveNode($node);
    }

    /** @param Node[] $nodes */
    public function afterTraverse(array $nodes): null
    {
        return $this->collector->afterTraverse($nodes);
    }
}
