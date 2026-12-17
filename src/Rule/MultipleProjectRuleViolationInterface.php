<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule;

use Boundwize\StructArmed\Architecture;

interface MultipleProjectRuleViolationInterface
{
    /**
     * Evaluate this rule against the project as a whole.
     * Returns every RuleViolation found, an empty list if it passes.
     *
     * @param list<string> $skipPaths Paths to exclude from evaluation (absolute or relative to $basePath)
     * @return list<RuleViolation>
     */
    public function evaluateProjectAll(
        string $basePath,
        Architecture $architecture,
        array $skipPaths = []
    ): array;
}
