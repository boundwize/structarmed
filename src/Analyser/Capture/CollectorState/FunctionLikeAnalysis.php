<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture\CollectorState;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Function_;

/**
 * Body-level facts collected while traversing a named function, closure, or
 * arrow function. Unlike {@see ClassLikeAnalysis}, a function-like has a
 * single body, so its cyclomatic complexity is one counter.
 *
 * @internal
 */
final class FunctionLikeAnalysis extends AbstractNestingAwareAnalysis
{
    /** @var array<string, true> */
    public array $dependencies = [];

    /** @var array<string, true> dependencies referenced as a class-like name */
    public array $classDependencies = [];

    /** @var list<Name> */
    public array $functionCallNames = [];

    /** @var array<string, true> */
    public array $superglobals = [];

    /** @var array<string, true> */
    public array $languageConstructs = [];

    public int $cyclomaticComplexity = 1;

    public bool $usesThis = false;

    public bool $requiresObjectBinding = false;

    public function __construct(
        public readonly Function_|Closure|ArrowFunction $functionLike,
        public readonly ?string $enclosingClassName,
        public readonly ?string $enclosingFunctionName,
        /** Class-like and function-like scopes active once the function-like is entered, itself included. */
        public readonly int $scopeCount,
    ) {
    }
}
