<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function count;
use function sprintf;

/**
 * Limits the methods an interface declares itself. Methods of the interfaces
 * it extends are not counted, so small interfaces can still be composed into
 * an aggregate one.
 */
final readonly class MaxInterfaceMethodCountRule implements RuleInterface
{
    public function __construct(
        private string $layer,
        private int $maxCount,
    ) {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInterface && $classNode->isInLayer($this->layer);
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        $count = count($classNode->methods);

        if ($count <= $this->maxCount) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf(
                'Interface [%s] has %d methods, maximum allowed is %d',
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
