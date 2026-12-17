<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule;

use Boundwize\StructArmed\Analyser\ClassNode;

interface MultipleRuleViolationInterface
{
    /**
     * Whether this rule applies to the given ClassNode at all.
     * Allows rules to skip nodes outside their scope.
     */
    public function appliesTo(ClassNode $classNode): bool;

    /**
     * Evaluate this rule against a ClassNode.
     * Returns every RuleViolation found, an empty list if it passes.
     *
     * @return list<RuleViolation>
     */
    public function evaluateAll(ClassNode $classNode): array;
}
