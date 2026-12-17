<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Method;

use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface;
use Boundwize\StructArmed\Rule\FunctionRuleInterface;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

/**
 * Limits how deep control structures nest in the body of a method, a named
 * function, or an anonymous function: `if`, loops, `switch`, and `try` each
 * open a level; `elseif`, `else`, `case`, `catch`, and `finally` are branches
 * at the level of the structure they belong to. The body of an anonymous
 * function or class written in another body is not part of that body's
 * depth: an anonymous function is checked on its own.
 */
final readonly class MaxMethodNestingDepthRule implements
    MultipleRuleViolationInterface,
    FunctionRuleInterface,
    AnonymousFunctionRuleInterface
{
    public function __construct(
        private string $layer,
        private int $maxDepth,
    ) {
    }

    public function appliesTo(ClassNode|FunctionNode|AnonymousFunctionNode $node): bool
    {
        return $node->isInLayer($this->layer);
    }

    public function evaluate(ClassNode|FunctionNode|AnonymousFunctionNode $node): ?RuleViolation
    {
        if ($node instanceof ClassNode) {
            return $this->evaluateAll($node)[0] ?? null;
        }

        if ($node->nestingDepth <= $this->maxDepth) {
            return null;
        }

        if ($node instanceof FunctionNode) {
            return new RuleViolation(
                message:      sprintf(
                    'Function [%s()] has nesting depth of %d, maximum allowed is %d',
                    $node->functionName,
                    $node->nestingDepth,
                    $this->maxDepth
                ),
                file:         $node->file,
                line:         $node->line,
                className:    $node->functionName,
                layer:        $node->layer,
                functionName: $node->functionName,
            );
        }

        return new RuleViolation(
            message:   sprintf(
                '%s in [%s] has nesting depth of %d, maximum allowed is %d',
                $node->getType(),
                $node->enclosingScopeName(),
                $node->nestingDepth,
                $this->maxDepth
            ),
            file:      $node->file,
            line:      $node->line,
            className: $node->enclosingScopeName(),
            layer:     $node->layer,
        );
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
