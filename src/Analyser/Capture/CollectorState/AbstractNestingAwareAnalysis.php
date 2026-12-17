<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture\CollectorState;

/**
 * Nesting state of a body control structures are written in: a method, a
 * named function, or an anonymous function. Nesting depth is the body's own:
 * an anonymous function or class written in it is a body of its own.
 *
 * @internal
 */
abstract class AbstractNestingAwareAnalysis
{
    /** Deepest level of control structures nested in the body. */
    public int $nestingDepth = 0;

    /** End position of the innermost open structure; a single level needs no array allocation. */
    public ?int $openStructureEnd = null;

    /** @var list<int> End positions of the enclosing structures, outermost first */
    public array $openStructureEnds = [];
}
