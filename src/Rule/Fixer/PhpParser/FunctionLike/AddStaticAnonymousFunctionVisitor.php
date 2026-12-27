<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Fixer\PhpParser\FunctionLike;

use Boundwize\StructArmed\Util\PhpParser\ObjectBoundAnonymousFunction;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

use function array_pop;
use function end;
use function in_array;
use function spl_object_id;

/**
 * Adds the `static` modifier to the anonymous functions starting on the given
 * line that neither read `$this`, call the parent of the enclosing non-static
 * method, call a locally declared non-static method through self/static or
 * the enclosing class's own name,
 * nor require object binding.
 *
 * An anonymous function has no name, so its start line is the only identity
 * a violation can carry, and several may start on one line. Re-applying the
 * rule's own condition here — instead of trusting the line alone — means
 * every function this visitor changes is one the rule flags, so an unsafe
 * anonymous function sharing the line with a flagged one is left untouched.
 */
final class AddStaticAnonymousFunctionVisitor extends NodeVisitorAbstract
{
    /**
     * Whether each anonymous function a Closure API call binds is bound to an
     * object, by object id. Calls are entered outermost first, so the first
     * verdict is kept: the `(null)` invoking `Closure::bind(?, ?)(fn () => 42, ?)`
     * settles what the partial application on its own leaves open.
     *
     * @var array<int, bool>
     */
    private array $objectBindingRequirements = [];

    /** @var list<array{string, bool}> lowercased name and static flag of each method being entered, innermost last */
    private array $activeMethodStaticFlags = [];

    /** @var list<array<string, bool>> Lowercased method names and static flags per class-like, innermost last */
    private array $activeClassMethodStaticFlags = [];

    /** @var list<string|null> Lowercased resolved name per class-like, null when anonymous, innermost last */
    private array $activeClassNames = [];

    public function __construct(
        private readonly int $line,
    ) {
    }

    /** @param Node[] $nodes */
    public function beforeTraverse(array $nodes): null
    {
        $this->objectBindingRequirements    = [];
        $this->activeMethodStaticFlags      = [];
        $this->activeClassMethodStaticFlags = [];
        $this->activeClassNames             = [];

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof ClassLike) {
            $methodStaticFlags = [];

            foreach ($node->getMethods() as $method) {
                $methodStaticFlags[$method->name->toLowerString()] = $method->isStatic();
            }

            $this->activeClassMethodStaticFlags[] = $methodStaticFlags;
            $this->activeClassNames[]             = ($node->namespacedName ?? $node->name)?->toLowerString();

            return null;
        }

        if ($node instanceof ClassMethod) {
            $this->activeMethodStaticFlags[] = [$node->name->toLowerString(), $node->isStatic()];

            return null;
        }

        if ($node instanceof FuncCall || $node instanceof Pipe) {
            $binding = ObjectBoundAnonymousFunction::fromPartialApplication($node);

            if ($binding !== null) {
                $this->objectBindingRequirements[spl_object_id($binding[0])] ??= $binding[1];
            }

            return null;
        }

        if ($node instanceof StaticCall || $node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
            $anonymousFunction = $node instanceof StaticCall
                ? ObjectBoundAnonymousFunction::fromStaticCall($node)
                : ObjectBoundAnonymousFunction::fromMethodCall($node);

            if ($anonymousFunction instanceof Closure || $anonymousFunction instanceof ArrowFunction) {
                $this->objectBindingRequirements[spl_object_id($anonymousFunction)] ??= true;
            }

            return null;
        }

        if (! $node instanceof Closure && ! $node instanceof ArrowFunction) {
            return null;
        }

        if ($node->static || $node->getStartLine() !== $this->line) {
            return null;
        }

        if ($this->requiresObjectBinding($node) || $this->usesThis($node)) {
            return null;
        }

        $node->static = true;

        return $node;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof ClassLike) {
            array_pop($this->activeClassMethodStaticFlags);
            array_pop($this->activeClassNames);
        }

        if ($node instanceof ClassMethod) {
            array_pop($this->activeMethodStaticFlags);
        }

        return null;
    }

    private function requiresObjectBinding(Closure|ArrowFunction $anonymousFunction): bool
    {
        return $this->objectBindingRequirements[spl_object_id($anonymousFunction)] ?? false;
    }

    /**
     * Whether the body reads `$this`, including through nested anonymous
     * functions.
     * `$this` inside a nested class-like body (an anonymous class, or a class,
     * trait, or enum declared in the body) is that class-like's own, so
     * class-likes are not descended into.
     * A `parent::method()` call forwards `$this` to a non-static parent
     * method. It counts when it calls the method the enclosing non-static
     * method overrides: an override is static exactly when the method it
     * overrides is.
     * Calls through self/static or the current class-like's own name count
     * when the current class-like declares the target method as non-static.
     * The name is the one the NameResolver resolved, when it ran. Unresolved
     * methods remain fixable.
     */
    private function usesThis(Closure|ArrowFunction $anonymousFunction): bool
    {
        [$methodName, $isStatic] = end($this->activeMethodStaticFlags) ?: [null, true];
        $thisFinder              = new class (
            $isStatic ? null : $methodName,
            end($this->activeClassMethodStaticFlags) ?: [],
            end($this->activeClassNames) ?: null,
        ) extends NodeVisitorAbstract {
            public bool $found = false;

            /** @param array<string, bool> $methodStaticFlags */
            public function __construct(
                private readonly ?string $nonStaticMethodName,
                private readonly array $methodStaticFlags,
                private readonly ?string $className,
            ) {
            }

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if (
                    ($node instanceof Variable && $node->name === 'this')
                    || ($node instanceof StaticCall
                        && $node->class instanceof Name
                        && $node->class->toLowerString() === 'parent'
                        && $node->name instanceof Identifier
                        && $node->name->toLowerString() === $this->nonStaticMethodName)
                    || ($node instanceof StaticCall
                        && $node->class instanceof Name
                        && $node->name instanceof Identifier
                        && ($this->methodStaticFlags[$node->name->toLowerString()] ?? null) === false
                        && in_array(
                            $this->resolvedClassName($node->class),
                            ['self', 'static', $this->className],
                            true
                        ))
                ) {
                    $this->found = true;

                    return NodeVisitor::STOP_TRAVERSAL;
                }

                return null;
            }

            /** The NameResolver, when it ran, left the resolved name as an attribute. */
            private function resolvedClassName(Name $name): string
            {
                $resolvedName = $name->getAttribute('resolvedName');

                return ($resolvedName instanceof Name ? $resolvedName : $name)->toLowerString();
            }
        };

        (new NodeTraverser($thisFinder))->traverse([$anonymousFunction]);

        return $thisFinder->found;
    }
}
