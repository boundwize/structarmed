<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;

use function strcasecmp;

final readonly class MethodNode
{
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

    /**
     * Direct property assignments avoid the trait's foreach and dynamic
     * property lookup on the most common node type.
     *
     * @param array<string, mixed> $data
     * @phpstan-param array{
     *     name: string,
     *     visibility: string,
     *     hasReturnType: bool,
     *     isStatic: bool,
     *     paramCount: int,
     *     cyclomaticComplexity: int,
     *     lineCount: int,
     *     hasExplicitVisibility: bool,
     *     line: int,
     *     isMagic: bool,
     *     overridableParameterNames: list<string>,
     *     nestingDepth: int,
     * } $data
     */
    public function __unserialize(array $data): void
    {
        ['name' => $name, 'visibility' => $visibility, 'overridableParameterNames' => $parameterNames] = $data;

        if ($parameterNames === []) {
            // unserialize() allocated this one: swap it for the shared empty array
            $parameterNames = [];
        } elseif (SharedStrings::$strings === null) {
            $parameterNames = [...$parameterNames];
        } else {
            $parameterNames = SharedStrings::list($parameterNames);
        }

        if (SharedStrings::$strings !== null) {
            $name       = SharedStrings::$strings[$name] ??= $name;
            $visibility = SharedStrings::$strings[$visibility] ??= $visibility;
        }

        $this->name                      = $name;
        $this->visibility                = $visibility;
        $this->hasReturnType             = $data['hasReturnType'];
        $this->isStatic                  = $data['isStatic'];
        $this->paramCount                = $data['paramCount'];
        $this->cyclomaticComplexity      = $data['cyclomaticComplexity'];
        $this->lineCount                 = $data['lineCount'];
        $this->hasExplicitVisibility     = $data['hasExplicitVisibility'];
        $this->line                      = $data['line'];
        $this->isMagic                   = $data['isMagic'];
        $this->overridableParameterNames = $parameterNames;
        $this->nestingDepth              = $data['nestingDepth'];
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
