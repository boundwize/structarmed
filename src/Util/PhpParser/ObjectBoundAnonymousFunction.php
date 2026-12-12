<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Util\PhpParser;

use PhpParser\Node\Arg;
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

    /**
     * An immediately invoked partial application of Closure::bind(), e.g.
     * `Closure::bind(?, $object)(fn () => 42)`: the anonymous function is an
     * argument of the invocation instead of the static call.
     */
    public static function fromFuncCall(FuncCall $funcCall): Closure|ArrowFunction|null
    {
        $staticCall = $funcCall->name;

        if (
            ! $staticCall instanceof StaticCall
            || ! self::isClosureBind($staticCall)
            || $staticCall->getArg('closure', 0) instanceof Arg
        ) {
            return null;
        }

        return self::fromBindArgs(
            $funcCall->getArg('closure', 0),
            $staticCall->getArg('newThis', 1) ?? $funcCall->getArg('newThis', 1)
        );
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
     * An anonymous function piped into a partial application of
     * Closure::bind(), e.g. `(fn () => 42) |> Closure::bind(?, $object)`.
     */
    public static function fromPipe(Pipe $pipe): Closure|ArrowFunction|null
    {
        $staticCall = $pipe->right;

        if (
            (! $pipe->left instanceof Closure && ! $pipe->left instanceof ArrowFunction)
            || ! $staticCall instanceof StaticCall
            || ! self::isClosureBind($staticCall)
            || $staticCall->getArg('closure', 0) instanceof Arg
            || self::isExplicitNull($staticCall->getArg('newThis', 1))
        ) {
            return null;
        }

        return $pipe->left;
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
