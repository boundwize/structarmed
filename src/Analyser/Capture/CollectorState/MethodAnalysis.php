<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture\CollectorState;

/**
 * State of an active method. Branches in nested methods also increment the
 * enclosing method's complexity; name and static flag resolve parent calls.
 * Nesting depth is the method's own: an anonymous function or class written
 * in it is a scope of its own.
 *
 * @internal
 */
final class MethodAnalysis
{
    public int $cyclomaticComplexity = 1;

    /** Deepest level of control structures nested in the method body. */
    public int $nestingDepth = 0;

    /** @var list<int> End positions of the control structures still open, outermost first */
    public array $openStructureEnds = [];

    public function __construct(
        /** Lowercased method name. */
        public readonly string $name,
        public readonly bool $isStatic,
        /** Class-like and function-like scopes active when the method was entered. */
        public readonly int $scopeCount,
    ) {
    }
}
