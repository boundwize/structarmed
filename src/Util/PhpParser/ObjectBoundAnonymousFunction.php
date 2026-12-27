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

    /**
     * An immediately invoked partial application of Closure::bind(), e.g.
     * `Closure::bind(?, $object)(fn () => 42)`: the anonymous function is an
     * argument of the invocation instead of the static call. The partial
     * application may itself be partially applied any number of times, e.g.
     * `Closure::bind(?, ?)(?, $object)(fn () => 42)`.
     */
    public static function fromFuncCall(FuncCall $funcCall): Closure|ArrowFunction|null
    {
        if (! $funcCall->name instanceof StaticCall && ! $funcCall->name instanceof FuncCall) {
            return null;
        }

        return self::fromPartialApplication($funcCall->name, $funcCall->args);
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
     * Closure::bind(), e.g. `(fn () => 42) |> Closure::bind(?, $object)`: the
     * pipe invokes its right side with the left side as the only argument.
     */
    public static function fromPipe(Pipe $pipe): Closure|ArrowFunction|null
    {
        if (
            (! $pipe->left instanceof Closure && ! $pipe->left instanceof ArrowFunction)
            || (! $pipe->right instanceof StaticCall && ! $pipe->right instanceof FuncCall)
        ) {
            return null;
        }

        return self::fromPartialApplication($pipe->right, [new Arg($pipe->left)]);
    }

    /**
     * Resolves the `closure` and `newThis` arguments Closure::bind() ends up
     * with when $args invoke $partial: a partial application of
     * Closure::bind(), or of such a partial application, any levels deep.
     *
     * Each level, innermost first, fills the parameters the previous level
     * left open. As in PHP, a `?` keeps its parameter open, in the order the
     * placeholders are written, and `...` keeps every parameter not named by
     * the level open, in declaration order. A parameter nothing fills is not
     * an explicit null, so the anonymous function counts as object-bound.
     *
     * @param array<Arg|ArgPlaceholder|VariadicPlaceholder> $args
     */
    private static function fromPartialApplication(
        StaticCall|FuncCall $partial,
        array $args
    ): Closure|ArrowFunction|null {
        $levels = [$args];

        while ($partial instanceof FuncCall) {
            $levels[] = $partial->args;
            $partial  = $partial->name;
        }

        if (! $partial instanceof StaticCall || ! self::isClosureBind($partial)) {
            return null;
        }

        $levels[]       = $partial->args;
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

        return self::fromBindArgs($boundArgs['closure'] ?? null, $boundArgs['newThis'] ?? null);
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
