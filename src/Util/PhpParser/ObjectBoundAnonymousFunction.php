<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Util\PhpParser;

use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\VariadicPlaceholder;

use function array_diff;
use function count;
use function strcasecmp;

/**
 * Recognises anonymous functions directly bound to an object through the
 * Closure APIs. Static anonymous functions cannot be object-bound.
 */
final class ObjectBoundAnonymousFunction
{
    public static function fromStaticCall(StaticCall $staticCall): Closure|ArrowFunction|null
    {
        if (! self::isClosureBind($staticCall)) {
            return null;
        }

        return self::fromBindArgs($staticCall->getArg('closure', 0), $staticCall->getArg('newThis', 1));
    }

    public static function fromMethodCall(
        MethodCall|NullsafeMethodCall $methodCall
    ): Closure|ArrowFunction|null {
        if (
            (! $methodCall->var instanceof Closure && ! $methodCall->var instanceof ArrowFunction)
            || ! $methodCall->name instanceof Identifier
        ) {
            return null;
        }

        $methodName = $methodCall->name->toLowerString();

        if ($methodName === 'call') {
            return $methodCall->var;
        }

        if ($methodName !== 'bindto') {
            return null;
        }

        $newThisArg = $methodCall->getArg('newThis', 0);

        return self::isExplicitNull($newThisArg) ? null : $methodCall->var;
    }

    /**
     * The anonymous function Closure::bind() ends up with when its partial
     * application is invoked or piped into, and whether that binds it to an
     * object:
     *
     *  - `Closure::bind(?, $object)(fn () => 42)`: the anonymous function is an
     *    argument of the invocation instead of the static call;
     *  - `(fn () => 42) |> Closure::bind(?, $object)`: the pipe invokes its
     *    right side with the left side as the only argument;
     *  - `Closure::bind(?, ?)(?, $object)(fn () => 42)`: the partial application
     *    is itself partially applied, any levels deep.
     *
     * Each level, innermost first, fills the parameters the previous level
     * left open. As in PHP, a `?` keeps its parameter open, in the order the
     * placeholders are written, and `...` keeps every parameter not named by
     * the level open, in declaration order.
     *
     * A `newThis` nothing fills yet is not an explicit null, so the anonymous
     * function counts as object-bound until an outer level says otherwise:
     * `Closure::bind(?, ?)(fn () => 42, ?)` is object-bound on its own, while
     * `Closure::bind(?, ?)(fn () => 42, ?)(null)` is not. The verdict of the
     * outermost call therefore replaces the one of the calls it wraps.
     *
     * @return array{Closure|ArrowFunction, bool}|null
     */
    public static function fromPartialApplication(FuncCall|Pipe $call): ?array
    {
        $partial    = $call instanceof Pipe ? $call->right : $call->name;
        $staticCall = $partial;

        while ($staticCall instanceof FuncCall) {
            $staticCall = $staticCall->name;
        }

        if (! $staticCall instanceof StaticCall || ! self::isClosureBind($staticCall)) {
            return null;
        }

        $levels = [$call instanceof Pipe ? [new Arg($call->left)] : $call->args];

        for (; $partial instanceof FuncCall; $partial = $partial->name) {
            $levels[] = $partial->args;
        }

        $levels[]       = $staticCall->args;
        $openParameters = ['closure', 'newThis', 'newScope'];
        $boundArgs      = [];

        for ($level = count($levels) - 1; $level >= 0; --$level) {
            $parameters     = $openParameters;
            $openParameters = [];
            $levelNames     = [];
            $isPartial      = false;

            foreach ($levels[$level] as $position => $arg) {
                if ($arg instanceof VariadicPlaceholder) {
                    $openParameters = [...$openParameters, ...array_diff($parameters, $levelNames)];
                    $isPartial      = true;

                    break;
                }

                $name         = $arg->name?->toString() ?? $parameters[$position] ?? '';
                $levelNames[] = $name;

                if ($arg instanceof ArgPlaceholder) {
                    $openParameters[] = $name;
                    $isPartial        = true;

                    continue;
                }

                $boundArgs[$name] = $arg;
            }

            // Only the outermost level may be a complete call: an inner one
            // already ran Closure::bind(), so the outer levels invoke its result.
            if (! $isPartial && $level > 0) {
                return null;
            }
        }

        $anonymousFunction = ($boundArgs['closure'] ?? null)?->value;

        if (! $anonymousFunction instanceof Closure && ! $anonymousFunction instanceof ArrowFunction) {
            return null;
        }

        return [$anonymousFunction, ! self::isExplicitNull($boundArgs['newThis'] ?? null)];
    }

    private static function isClosureBind(StaticCall $staticCall): bool
    {
        return $staticCall->name instanceof Identifier
            && $staticCall->name->toLowerString() === 'bind'
            && $staticCall->class instanceof Name
            && self::nameResolvesToClosure($staticCall->class);
    }

    private static function fromBindArgs(?Arg $closureArg, ?Arg $newThisArg): Closure|ArrowFunction|null
    {
        if (
            ! $closureArg instanceof Arg
            || (! $closureArg->value instanceof Closure && ! $closureArg->value instanceof ArrowFunction)
            || self::isExplicitNull($newThisArg)
        ) {
            return null;
        }

        return $closureArg->value;
    }

    private static function nameResolvesToClosure(Name $name): bool
    {
        $resolvedName = $name->getAttribute('resolvedName');

        if (! $resolvedName instanceof Name) {
            $resolvedName = $name->getAttribute('namespacedName');
        }

        return strcasecmp(
            $resolvedName instanceof Name ? $resolvedName->toString() : $name->toString(),
            'Closure'
        ) === 0;
    }

    private static function isExplicitNull(?Arg $arg): bool
    {
        return $arg instanceof Arg
            && $arg->value instanceof ConstFetch
            && $arg->value->name->toLowerString() === 'null';
    }
}
