<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Fixer\PhpParser\Function_;

use Boundwize\StructArmed\Rule\Fixer\PhpParser\Function_\RemoveFunctionVisitor;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Namespace_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Namespace_ as NamespaceStmt;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_values;

#[CoversClass(RemoveFunctionVisitor::class)]
final class RemoveFunctionVisitorTest extends TestCase
{
    public function testRemovesMatchingFunction(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$function]);

        $this->assertSame([], $statements);
    }

    public function testKeepsNonMatchingFunction(): void
    {
        $function                 = new Function_('used');
        $function->namespacedName = new Name('App\\used');

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$function]);

        $this->assertSame([$function], $statements);
    }

    public function testKeepsFunctionWithoutNamespacedName(): void
    {
        $function = new Function_('unused');

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('unused')))
            ->traverse([$function]);

        $this->assertSame([$function], $statements);
    }

    public function testKeepsAlreadyEmptyFunctionExistsGuard(): void
    {
        $if = $this->functionExistsGuard([]);

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$if]);

        $this->assertSame([$if], $statements);
    }

    public function testKeepsNonFunctionExistsIfEmptiedByRemoval(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $if = new If_(new BooleanNot(new FuncCall(new Name('is_callable'))), [
            'stmts' => [$function],
        ]);

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$if]);

        $this->assertSame([$if], $statements);
        $this->assertSame([], $if->stmts);
    }

    public function testRemovesFunctionExistsGuardNamingRemovedFunction(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$this->functionExistsGuard([$function], '\\App\\Unused')]);

        $this->assertSame([], $statements);
    }

    public function testKeepsFunctionExistsGuardNamingAnotherFunction(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $if = $this->functionExistsGuard([$function], 'App\\other');

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$if]);

        $this->assertSame([$if], $statements);
        $this->assertSame([], $if->stmts);
    }

    public function testKeepsNonNegatedFunctionExistsIfEmptiedByRemoval(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $if = new If_(
            new FuncCall(new Name('function_exists'), [new Arg(new String_('App\\unused'))]),
            ['stmts' => [$function]]
        );

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$if]);

        $this->assertSame([$if], $statements);
    }

    public function testKeepsFunctionExistsGuardWithNonLiteralArgument(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $if = new If_(
            new BooleanNot(new FuncCall(new Name('function_exists'), [new Arg(new Variable('name'))])),
            ['stmts' => [$function]]
        );

        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))
            ->traverse([$if]);

        $this->assertSame([$if], $statements);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function partialFunctionExistsApplicationProvider(): iterable
    {
        yield 'placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! function_exists(?)) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'named placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! function_exists(function: ?)) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'bound name before variadic placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! function_exists('App\unused', ...)) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'first-class callable' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! function_exists(...)) {
                    function unused(): void {}
                }
                PHP,
        ];
    }

    #[DataProvider('partialFunctionExistsApplicationProvider')]
    public function testKeepsPartiallyAppliedFunctionExistsIfEmptiedByRemoval(string $code): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);

        $statements = (new NodeTraverser(new NameResolver(), new RemoveFunctionVisitor('App\\unused')))
            ->traverse($ast ?? []);

        $namespace = $statements[0] ?? null;

        $this->assertInstanceOf(NamespaceStmt::class, $namespace);

        // A partial application yields a closure instead of running the
        // check, so the emptied block is no guard of the removed function.
        $this->assertCount(1, $namespace->stmts);
        $this->assertInstanceOf(If_::class, $namespace->stmts[0]);
        $this->assertSame([], $namespace->stmts[0]->stmts);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invokedFunctionExistsGuardProvider(): iterable
    {
        yield 'invoked placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'invoked named placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(function: ?)(function: 'App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'invoked first-class callable' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(...)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe into placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> \function_exists(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe into first-class callable' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> \function_exists(...))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'invoked placeholder, namespace concat' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)(__NAMESPACE__ . '\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe from namespace concat' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ((__NAMESPACE__ . '\unused') |> \function_exists(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'aliased direct call' => [
            <<<'PHP'
                <?php

                namespace App;

                use function function_exists as exists;

                if (! exists('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'aliased invoked placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                use function function_exists as exists;

                if (! exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'aliased pipe' => [
            <<<'PHP'
                <?php

                namespace App;

                use function function_exists as exists;

                if (! ('App\unused' |> exists(...))) {
                    function unused(): void {}
                }
                PHP,
        ];
    }

    #[DataProvider('invokedFunctionExistsGuardProvider')]
    public function testRemovesInvokedFunctionExistsGuardNamingRemovedFunction(string $code): void
    {
        $this->assertSame([], $this->removeUnusedFromNamespace($code));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeFunctionExistsGuardProvider(): iterable
    {
        yield 'relative namespaced function_exists' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! namespace\function_exists('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'namespaced invoked placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \Other\function_exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'namespaced pipe' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> \Other\function_exists(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'another function imported under the name' => [
            <<<'PHP'
                <?php

                namespace App;

                use function Other\exists as function_exists;

                if (! function_exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'unrelated alias' => [
            <<<'PHP'
                <?php

                namespace App;

                use function is_callable as exists;

                if (! exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'unrelated function placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \is_callable(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe into unrelated function' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> \is_callable(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe into a direct call' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> \function_exists('App\unused'))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe into bound name' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> \function_exists('App\unused', ...))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'another function' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)('App\other')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe from another function' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\other' |> \function_exists(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'dynamic argument' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)($name)) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'argument with side effects' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)(name())) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'pipe from side effects' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! (name() |> \function_exists(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'extra argument with side effects' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)('App\unused', name())) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'direct call with extra argument' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists('App\unused', name())) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'unpacked argument' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)(...['App\unused'])) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'other named argument' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)(name: 'App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'placeholder invoked into a placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! \function_exists(?)(?)) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'not a call' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! $declared) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'unqualified invoked placeholder in a namespace' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! function_exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'unqualified invoked first-class callable in a namespace' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! function_exists(...)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'unqualified pipe in a namespace' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! ('App\unused' |> function_exists(?))) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'dynamic callee' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! $exists('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'non-negated invoked placeholder' => [
            <<<'PHP'
                <?php

                namespace App;

                if (\function_exists(?)('App\unused')) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'non-negated pipe' => [
            <<<'PHP'
                <?php

                namespace App;

                if ('App\unused' |> \function_exists(?)) {
                    function unused(): void {}
                }
                PHP,
        ];

        yield 'negation piped' => [
            <<<'PHP'
                <?php

                namespace App;

                if (! 'App\unused' |> \function_exists(?)) {
                    function unused(): void {}
                }
                PHP,
        ];
    }

    #[DataProvider('unsafeFunctionExistsGuardProvider')]
    public function testKeepsFunctionExistsGuardThatIsNotSafelyIdentifiable(string $code): void
    {
        $statements = $this->removeUnusedFromNamespace($code);

        $this->assertCount(1, $statements);
        $this->assertInstanceOf(If_::class, $statements[0]);
        $this->assertSame([], $statements[0]->stmts);
    }

    public function testKeepsAlreadyEmptyInvokedFunctionExistsGuardOfAnotherFunction(): void
    {
        $statements = $this->removeUnusedFromNamespace(<<<'PHP'
            <?php

            namespace App;

            if (! \function_exists(?)('App\other')) {
            }

            function unused(): void {}
            PHP);

        $this->assertCount(1, $statements);
        $this->assertInstanceOf(If_::class, $statements[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function alreadyEmptyGuardOfRemovedFunctionProvider(): iterable
    {
        yield 'direct call' => ["! \\function_exists('App\\unused')"];
        yield 'invoked placeholder' => ["! \\function_exists(?)('App\\unused')"];
        yield 'pipe' => ["! ('App\\unused' |> \\function_exists(?))"];
    }

    #[DataProvider('alreadyEmptyGuardOfRemovedFunctionProvider')]
    public function testKeepsAlreadyEmptyGuardNamingRemovedFunctionAfterItsDeclaration(string $condition): void
    {
        $statements = $this->removeUnusedFromNamespace(<<<PHP
            <?php

            namespace App;

            function unused(): void {}

            if ({$condition}) {
            }
            PHP);

        $this->assertCount(1, $statements);
        $this->assertInstanceOf(If_::class, $statements[0]);
    }

    public function testKeepsGuardEmptiedOfNestedDeclarationOnly(): void
    {
        $statements = $this->removeUnusedFromNamespace(<<<'PHP'
            <?php

            namespace App;

            if (! \function_exists(?)('App\unused')) {
                if (PHP_VERSION_ID >= 80600) {
                    function unused(): void {}
                }
            }
            PHP);

        $this->assertCount(1, $statements);
        $this->assertInstanceOf(If_::class, $statements[0]);
        $this->assertCount(1, $statements[0]->stmts);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function globalNamespaceGuardProvider(): iterable
    {
        yield 'unqualified invoked placeholder' => ["! function_exists(?)('unused')"];
        yield 'unqualified invoked first-class callable' => ["! function_exists(...)('unused')"];
        yield 'unqualified pipe' => ["! ('unused' |> function_exists(?))"];
    }

    #[DataProvider('globalNamespaceGuardProvider')]
    public function testRemovesUnqualifiedInvokedFunctionExistsGuardInGlobalNamespace(string $condition): void
    {
        $code = <<<PHP
            <?php

            if ({$condition}) {
                function unused(): void {}
            }
            PHP;

        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);

        $statements = (new NodeTraverser(new NameResolver(options: ['replaceNodes' => false])))
            ->traverse($ast ?? []);
        $statements = (new NodeTraverser(new RemoveFunctionVisitor('unused')))->traverse($statements);

        $this->assertSame([], $statements);
    }

    public function testFunctionExistsNamespaceFallbackWithoutResolvedNames(): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse(<<<'PHP'
            <?php

            namespace App;

            if (! function_exists(?)('App\unused')) {
                function unused(): void {}
            }

            if (! \function_exists(?)('App\unused')) {
                function unused(): void {}
            }
            PHP);

        // Only the declarations are named, as the hand-built nodes of the
        // other tests are: the condition names carry no resolved name.
        $namespace = $ast[0] ?? null;

        $this->assertInstanceOf(NamespaceStmt::class, $namespace);

        foreach ($namespace->stmts as $if) {
            $this->assertInstanceOf(If_::class, $if);
            $this->assertInstanceOf(Function_::class, $if->stmts[0]);

            $if->stmts[0]->namespacedName = new Name('App\\unused');
        }

        (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))->traverse([$namespace]);

        $this->assertCount(1, $namespace->stmts);
        $this->assertInstanceOf(If_::class, $namespace->stmts[0]);
        $this->assertSame([], $namespace->stmts[0]->stmts);
    }

    public function testKeepsInvokedFunctionExistsGuardWithRemainingStatement(): void
    {
        $statements = $this->removeUnusedFromNamespace(<<<'PHP'
            <?php

            namespace App;

            if (! \function_exists(?)('App\unused')) {
                function unused(): void {}

                echo 'declared';
            }
            PHP);

        $this->assertCount(1, $statements);
        $this->assertInstanceOf(If_::class, $statements[0]);
        $this->assertCount(1, $statements[0]->stmts);
    }

    /**
     * The statements left in the namespace, uses aside, once `App\unused` is
     * removed, with names resolved the way the fixer resolves them.
     *
     * @return list<Stmt>
     */
    private function removeUnusedFromNamespace(string $code): array
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);

        // Names are resolved ahead of the fixer visitors, in a traversal of their own.
        $statements = (new NodeTraverser(new NameResolver(options: ['replaceNodes' => false])))
            ->traverse($ast ?? []);
        $statements = (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))->traverse($statements);

        $namespace = $statements[0] ?? null;

        $this->assertInstanceOf(NamespaceStmt::class, $namespace);

        return array_values(array_filter(
            $namespace->stmts,
            static fn (Stmt $stmt): bool => ! $stmt instanceof Use_,
        ));
    }

    public function testRemovesNamespaceConcatFunctionExistsGuardNamingRemovedFunction(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $namespace = new NamespaceStmt(new Name('App'), [$this->namespaceConcatGuard([$function])]);

        (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))->traverse([$namespace]);

        $this->assertSame([], $namespace->stmts);
    }

    public function testKeepsNamespaceConcatFunctionExistsGuardOfAnotherNamespace(): void
    {
        $function                 = new Function_('unused');
        $function->namespacedName = new Name('App\\unused');

        $if        = $this->namespaceConcatGuard([$function]);
        $namespace = new NamespaceStmt(new Name('Other'), [$if]);

        (new NodeTraverser(new RemoveFunctionVisitor('App\\unused')))->traverse([$namespace]);

        $this->assertSame([$if], $namespace->stmts);
        $this->assertSame([], $if->stmts);
    }

    /** @param list<Function_> $stmts */
    private function namespaceConcatGuard(array $stmts): If_
    {
        return new If_(
            new BooleanNot(new FuncCall(new Name('function_exists'), [
                new Arg(new Concat(new Namespace_(), new String_('\\unused'))),
            ])),
            ['stmts' => $stmts]
        );
    }

    /** @param list<Function_> $stmts */
    private function functionExistsGuard(array $stmts, string $guardedFunctionName = 'App\\unused'): If_
    {
        return new If_(
            new BooleanNot(new FuncCall(new Name('function_exists'), [new Arg(new String_($guardedFunctionName))])),
            ['stmts' => $stmts]
        );
    }

    public function testDoesNotRemoveNonFunctionNode(): void
    {
        $removeFunctionVisitor = new RemoveFunctionVisitor('App\\unused');

        $this->assertNull($removeFunctionVisitor->leaveNode(new ClassMethod('unused')));
    }
}
