<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerMatcher;

use Boundwize\StructArmed\Analyser\ClassNode;

/**
 * Decides whether a scanned class-like belongs to a layer registered through
 * Architecture::layerMatcher().
 *
 * The matcher runs once per class-like on every analysis, after the transitive
 * parents of every scanned class-like are resolved, so it may query the whole
 * parent chain. Its result is never cached.
 */
interface LayerMatcherInterface
{
    public function matches(ClassNode $classNode): bool;
}
