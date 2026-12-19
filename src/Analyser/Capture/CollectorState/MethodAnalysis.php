<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture\CollectorState;

/**
 * State of an active method. Branches in nested methods also increment the
 * enclosing method's complexity; name and static flag resolve parent calls.
 *
 * @internal
 */
final class MethodAnalysis extends AbstractNestingAwareAnalysis
{
    public int $cyclomaticComplexity = 1;

    public function __construct(
        /** Lowercased method name. */
        public readonly string $name,
        public readonly bool $isStatic,
        /** Class-like and function-like scopes active when the method was entered. */
        public readonly int $scopeCount,
    ) {
    }
}
