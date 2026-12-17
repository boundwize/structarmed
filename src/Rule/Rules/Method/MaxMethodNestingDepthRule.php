<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Method;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

/**
 * Limits how deep control structures nest in a method body: `if`, loops,
 * `switch`, and `try` each open a level; `elseif`, `else`, `case`, `catch`,
 * and `finally` are branches at the level of the structure they belong to.
 * The body of an anonymous function or class written in the method is not
 * part of the method's depth.
 */
final readonly class MaxMethodNestingDepthRule implements MultipleRuleViolationInterface
{
    public function __construct(
        private string $layer,
        private int $maxDepth,
    ) {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInLayer($this->layer);
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        return $this->evaluateAll($classNode)[0] ?? null;
    }

    /**
     * @return list<RuleViolation>
     */
    public function evaluateAll(ClassNode $classNode): array
    {
        $violations = [];

        foreach ($classNode->methods as $method) {
            if ($method->nestingDepth > $this->maxDepth) {
                $violations[] = new RuleViolation(
                    message:   sprintf(
                        'Method [%s::%s()] has nesting depth of %d, maximum allowed is %d',
                        $classNode->className,
                        $method->name,
                        $method->nestingDepth,
                        $this->maxDepth
                    ),
                    file:      $classNode->file,
                    line:      $method->line !== 0 ? $method->line : $classNode->line,
                    className: $classNode->className,
                    layer:     $classNode->layer,
                );
            }
        }

        return $violations;
    }
}
