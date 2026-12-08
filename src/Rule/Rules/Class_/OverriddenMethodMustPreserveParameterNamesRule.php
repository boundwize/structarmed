<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Rule\AbstractLayerAwareRule;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function array_values;
use function count;
use function min;
use function sprintf;
use function strtolower;

/**
 * A method that overrides a parent method, or implements an interface method,
 * must keep the parameter names of that contract: a caller typed against the
 * parent or interface may pass named arguments, which fail at runtime once the
 * override renames a parameter.
 *
 * Only methods the class-like declares itself are compared, against the
 * scanned parent classes and interfaces, direct and transitive. A method
 * imported from a trait, and a method inherited unchanged that a subclass
 * binds to a new interface, are not compared.
 */
final class OverriddenMethodMustPreserveParameterNamesRule extends AbstractLayerAwareRule implements
    MultipleRuleViolationInterface
{
    public function __construct(
        private readonly string $layer,
    ) {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        if ($classNode->methods === []) {
            return false;
        }

        if ($classNode->parentClasses === [] && $classNode->parentInterfaces === []) {
            return false;
        }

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
        $methods = [];

        // Method names are case-insensitive
        foreach ($classNode->methods as $method) {
            if (! $method->isConstructor()) {
                $methods[strtolower($method->name)] = $method;
            }
        }

        $violations = [];

        foreach ([...$classNode->parentClasses, ...$classNode->parentInterfaces] as $parent) {
            // Only a scanned parent has known methods
            $parentNode = $this->getDependencyNode($parent);

            if (! $parentNode instanceof ClassNode) {
                continue;
            }

            foreach ($parentNode->methods as $parentMethod) {
                $method = $methods[strtolower($parentMethod->name)] ?? null;

                // A private method is not overridden: the child method is a new one
                if (! $method instanceof MethodNode || $parentMethod->visibility === 'private') {
                    continue;
                }

                $violations += $this->renamedParameterViolations($classNode, $method, $parentNode, $parentMethod);
            }
        }

        return array_values($violations);
    }

    /**
     * Keyed by method, position and expected name, so parents that agree on a
     * name report it once, while parents that disagree are each reported.
     *
     * A variadic parameter has no entry in either name list, so the positions
     * from the first variadic one on are not compared.
     *
     * @return array<string, RuleViolation>
     */
    private function renamedParameterViolations(
        ClassNode $classNode,
        MethodNode $method,
        ClassNode $parentNode,
        MethodNode $parentMethod,
    ): array {
        $violations = [];
        $count      = min(count($method->overridableParameterNames), count($parentMethod->overridableParameterNames));

        for ($position = 0; $position < $count; ++$position) {
            $name         = $method->overridableParameterNames[$position];
            $expectedName = $parentMethod->overridableParameterNames[$position];

            if ($name === $expectedName) {
                continue;
            }

            $violations[$method->name . ':' . $position . ':' . $expectedName] = new RuleViolation(
                message:    sprintf(
                    'Method [%s::%s()] must preserve parameter name [$%s] from [%s::%s()], but declares [$%s]',
                    $classNode->className,
                    $method->name,
                    $expectedName,
                    $parentNode->className,
                    $parentMethod->name,
                    $name
                ),
                file:       $classNode->file,
                line:       $method->line,
                className:  $classNode->className,
                layer:      $classNode->layer,
                methodName: $method->name,
            );
        }

        return $violations;
    }
}
