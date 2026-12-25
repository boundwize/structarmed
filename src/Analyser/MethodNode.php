<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\PropertyUnserializeTrait;

use function strcasecmp;

final readonly class MethodNode
{
    use PropertyUnserializeTrait;

    /**
     * @param list<string> $overridableParameterNames Names an overriding method has to keep, in
     *                                                declaration order. Only a public or protected
     *                                                method that is not a constructor has them: a
     *                                                private method and a constructor always get
     *                                                []. So does any method of a final class
     *                                                with no parent class and no interface.
     *                                                A variadic parameter is left out, since it
     *                                                collects named arguments instead of being
     *                                                addressed by one.
     * @param int $nestingDepth Deepest level of control structures (`if`, loops, `switch`,
     *                          `try`) nested in the method body; 0 without any. An anonymous
     *                          function or class written in the method is not counted.
     */
    public function __construct(
        public string $name,
        public string $visibility, // public, protected, private
        public bool $hasReturnType,
        public bool $isStatic,
        public int $paramCount,
        public int $cyclomaticComplexity,
        public int $lineCount,
        public bool $hasExplicitVisibility = false,
        public int $line = 0,
        public bool $isMagic = false,
        public array $overridableParameterNames = [],
        public int $nestingDepth = 0,
    ) {
    }

    public function isPublic(): bool
    {
        return $this->visibility === 'public';
    }

    public function isConstructor(): bool
    {
        return strcasecmp($this->name, '__construct') === 0;
    }

    public function isDestructor(): bool
    {
        return strcasecmp($this->name, '__destruct') === 0;
    }
}
