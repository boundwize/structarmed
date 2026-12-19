<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\AttributeQueryTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\LayerAssignmentTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\NodeQueryTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\PropertyUnserializeTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\ScopeTrait;

use function array_filter;

/**
 * An anonymous function: a closure (`function () {}`) or an arrow function
 * (`fn () => ...`). It has no name of its own, so it is identified by its file
 * and line, plus the named class-like and/or function it is declared in.
 *
 * The body-level facts of an anonymous function declared inside a class-like
 * or named function are also counted on that enclosing node, exactly as the
 * body of a method is counted on its class: a rule that only inspects the
 * enclosing node keeps seeing everything the anonymous function does.
 */
final class AnonymousFunctionNode
{
    use AttributeQueryTrait;
    use LayerAssignmentTrait;
    use NodeQueryTrait;
    use PropertyUnserializeTrait;
    use ScopeTrait;

    /** @var list<string> */
    public array $layers;

    /**
     * @param string|null  $enclosingClassName    Innermost named class-like this anonymous function is declared in
     * @param string|null  $enclosingFunctionName Innermost named function this anonymous function is declared in
     * @param bool         $usesThis              Whether the body (or a nested anonymous function) reads `$this`;
     *                                            such an anonymous function cannot be declared static
     * @param list<string> $dependencies          Fully-qualified class, function, or constant dependencies
     * @param string[]     $functionCalls         Functions called within this anonymous function
     * @param string[]     $superglobals          Superglobals accessed ($_GET, $_POST, etc.)
     * @param string[]     $languageConstructs    Language constructs used (exit, die, etc.)
     * @param list<string> $layers                Layer names this anonymous function belongs to; defaults to [$layer]
     * @param bool         $requiresObjectBinding Whether this anonymous function is directly bound to an object;
     *                                            such an anonymous function cannot be declared static
     * @param list<string> $attributes Fully-qualified attribute names on this declaration
     * @param int          $nestingDepth          Deepest level of control structures (`if`, loops, `switch`,
     *                                            `try`) nested in the body; 0 without any, as for every
     *                                            arrow function. An anonymous function or class written
     *                                            in the body is not counted.
     */
    public function __construct(
        public readonly string $file,
        public readonly int $line,
        public ?string $layer,
        public readonly bool $isArrowFunction = false,
        public readonly bool $isStatic = false,
        public readonly ?string $enclosingClassName = null,
        public readonly ?string $enclosingFunctionName = null,
        public readonly bool $usesThis = false,
        public readonly bool $hasReturnType = false,
        public readonly int $paramCount = 0,
        public readonly int $cyclomaticComplexity = 1,
        public readonly int $lineCount = 0,
        public readonly array $dependencies = [],
        public array $functionCalls = [],
        public readonly array $superglobals = [],
        public readonly array $languageConstructs = [],
        array $layers = [],
        public readonly bool $requiresObjectBinding = false,
        public readonly array $attributes = [],
        public readonly int $nestingDepth = 0,
    ) {
        $this->layers = $layers ?: array_filter([$this->layer]);
    }

    public function getType(): string
    {
        return $this->isArrowFunction ? 'Arrow function' : 'Closure';
    }
}
