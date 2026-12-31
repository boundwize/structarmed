<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;

use function count;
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
     */
    public function __unserialize(array $data): void
    {
        $strings = &SharedStrings::$strings;
        /** @var string $name */
        $name = $data['name'];
        /** @var string $visibility */
        $visibility = $data['visibility'];
        /** @var list<string> $params */
        $params = $data['overridableParameterNames'];

        if ($strings !== null) {
            $this->name       = $strings[$name] ??= $name;
            $this->visibility = $strings[$visibility] ??= $visibility;

            if ($params === []) {
                $this->overridableParameterNames = [];
            } else {
                $count = count($params);

                if ($count === 1) {
                    $first                           = $params[0];
                    $singles                         = &SharedStrings::$singleLists;
                    $this->overridableParameterNames = $singles[$first] ??= [$strings[$first] ??= $first];
                } elseif ($count === 2) {
                    $first  = $params[0];
                    $second = $params[1];
                    $key    = $first . "\0" . $second;
                    $pairs  = &SharedStrings::$pairLists;
                    $shared = $pairs[$key] ?? null;

                    if ($shared === $params) {
                        $this->overridableParameterNames = $shared;
                    } else {
                        $this->overridableParameterNames = $pairs[$key] = [
                            $strings[$first]  ??= $first,
                            $strings[$second] ??= $second,
                        ];
                    }
                } else {
                    $shared = [];

                    foreach ($params as $param) {
                        $shared[] = $strings[$param] ??= $param;
                    }

                    $this->overridableParameterNames = $shared;
                }
            }
        } else {
            $this->name                      = $name;
            $this->visibility                = $visibility;
            $this->overridableParameterNames = $params === [] ? [] : [...$params];
        }

        /** @var bool $hasReturnType */
        $hasReturnType = $data['hasReturnType'];
        /** @var bool $isStatic */
        $isStatic = $data['isStatic'];
        /** @var int $paramCount */
        $paramCount = $data['paramCount'];
        /** @var int $cyclomaticComplexity */
        $cyclomaticComplexity = $data['cyclomaticComplexity'];
        /** @var int $lineCount */
        $lineCount = $data['lineCount'];
        /** @var bool $hasExplicitVisibility */
        $hasExplicitVisibility = $data['hasExplicitVisibility'];
        /** @var int $line */
        $line = $data['line'];
        /** @var bool $isMagic */
        $isMagic = $data['isMagic'];
        /** @var int $nestingDepth */
        $nestingDepth = $data['nestingDepth'];

        $this->hasReturnType         = $hasReturnType;
        $this->isStatic              = $isStatic;
        $this->paramCount            = $paramCount;
        $this->cyclomaticComplexity  = $cyclomaticComplexity;
        $this->lineCount             = $lineCount;
        $this->hasExplicitVisibility = $hasExplicitVisibility;
        $this->line                  = $line;
        $this->isMagic               = $isMagic;
        $this->nestingDepth          = $nestingDepth;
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
