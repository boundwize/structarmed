<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Layer;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\AbstractLayerAwareRule;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Path;

use function in_array;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strrpos;
use function strtolower;
use function substr;

final class MayNotDependOnRule extends AbstractLayerAwareRule implements MultipleRuleViolationInterface
{
    private readonly string $normalisedToPath;

    public function __construct(
        private readonly string $from,
        private readonly string $to,
        ?string $toPath = null,
    ) {
        $this->normalisedToPath = strtolower(Path::normalise($toPath ?? $to));
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInLayer($this->from);
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        $violations = $this->evaluateAll($classNode);

        return $violations[0] ?? null;
    }

    /**
     * @return RuleViolation[]
     */
    public function evaluateAll(ClassNode $classNode): array
    {
        $violations = [];

        foreach ($classNode->dependencies as $dependency) {
            if (! $this->isInForbiddenLayer($dependency)) {
                continue;
            }

            // A function or constant is no class-like of the layer, so its own
            // name never places it there: `\config()` is not in layer [Config].
            // Only the namespace declaring it can. Checked on a match only,
            // which keeps the common non-matching dependency free of the lookup.
            if (
                in_array($dependency, $classNode->nonClassDependencies, true)
                && ! $this->isForbiddenNamespace(substr($dependency, 0, (int) strrpos($dependency, '\\')))
            ) {
                continue;
            }

            $violations[] = new RuleViolation(
                message:   sprintf(
                    '%s [%s] in layer [%s] must not depend on [%s] which belongs to layer [%s]',
                    $classNode->getType(),
                    $classNode->className,
                    $this->from,
                    $dependency,
                    $this->to
                ),
                file:      $classNode->file,
                line:      $classNode->line,
                className: $classNode->className,
                layer:     $classNode->layer,
            );
        }

        return $violations;
    }

    private function isInForbiddenLayer(string $dependency): bool
    {
        // Priority 1: Use the scanned dependency node if available
        $dependencyNode = $this->getDependencyNode($dependency);

        if ($dependencyNode instanceof ClassNode && $dependencyNode->layers !== []) {
            return in_array($this->to, $dependencyNode->layers, true);
        }

        // Priority 2: Fallback to path matching, case-insensitive like PHP class names
        $depPath = strtolower(Path::normalise($dependency));

        return str_contains($depPath . '/', '/' . $this->normalisedToPath . '/')
            || str_starts_with($depPath . '/', $this->normalisedToPath . '/');
    }

    /**
     * The path match of {@see isInForbiddenLayer()} for the namespace of a
     * function or constant. Kept apart from it, so the per-dependency path
     * gains no call.
     */
    private function isForbiddenNamespace(string $namespace): bool
    {
        $namespacePath = strtolower(Path::normalise($namespace));

        return str_contains($namespacePath . '/', '/' . $this->normalisedToPath . '/')
            || str_starts_with($namespacePath . '/', $this->normalisedToPath . '/');
    }
}
