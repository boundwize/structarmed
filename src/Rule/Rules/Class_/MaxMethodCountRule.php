<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function count;
use function sprintf;

/**
 * Limits the methods a class declares itself, whatever their visibility:
 * inherited methods and methods imported from traits are not counted.
 * A structural hint that a class may have more than one responsibility,
 * not proof of it.
 */
final readonly class MaxMethodCountRule implements RuleInterface
{
    public function __construct(
        private string $layer,
        private int $maxCount,
    ) {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isClass() && $classNode->isInLayer($this->layer);
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        $count = count($classNode->methods);

        if ($count <= $this->maxCount) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf(
                'Class [%s] has %d methods, maximum allowed is %d',
                $classNode->className,
                $count,
                $this->maxCount
            ),
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
        );
    }
}
