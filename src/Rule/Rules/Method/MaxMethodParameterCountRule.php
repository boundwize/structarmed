<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Method;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

/**
 * Limits the parameters a method declares. Every declared parameter counts
 * once: promoted, optional, and variadic ones included, on constructors too.
 */
final readonly class MaxMethodParameterCountRule implements MultipleRuleViolationInterface
{
    public function __construct(
        private string $layer,
        private int $maxCount,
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
            if ($method->paramCount > $this->maxCount) {
                $violations[] = new RuleViolation(
                    message:   sprintf(
                        'Method [%s::%s()] has %d parameters, maximum allowed is %d',
                        $classNode->className,
                        $method->name,
                        $method->paramCount,
                        $this->maxCount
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
