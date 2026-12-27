<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Fixer\PhpParser\FunctionLike;

use Boundwize\StructArmed\Rule\Fixer\PhpParser\FunctionLike\AddStaticAnonymousFunctionVisitor;
use Boundwize\StructArmed\Util\PhpParser\ObjectBoundAnonymousFunction;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AddStaticAnonymousFunctionVisitor::class)]
#[CoversClass(ObjectBoundAnonymousFunction::class)]
final class AddStaticAnonymousFunctionVisitorTest extends TestCase
{
    public function testAddsStaticToClosureOnMatchingLine(): void
    {
        $closure = new Closure([], ['startLine' => 12]);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([$closure]);

        $this->assertTrue($closure->static);
    }

    public function testAddsStaticToArrowFunctionOnMatchingLine(): void
    {
        $arrowFunction = new ArrowFunction(['expr' => new Int_(1)], ['startLine' => 12]);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([$arrowFunction]);

        $this->assertTrue($arrowFunction->static);
    }

    public function testDoesNotChangeClosureOnDifferentLine(): void
    {
        $closure = new Closure([], ['startLine' => 13]);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([$closure]);

        $this->assertFalse($closure->static);
    }

    public function testDoesNotChangeAlreadyStaticClosure(): void
    {
        $closure                           = new Closure(['static' => true], ['startLine' => 12]);
        $addStaticAnonymousFunctionVisitor = new AddStaticAnonymousFunctionVisitor(12);

        $this->assertNotInstanceOf(Node::class, $addStaticAnonymousFunctionVisitor->enterNode($closure));
        $this->assertTrue($closure->static);
    }

    public function testDoesNotChangeAnonymousFunctionReadingThisOnTheSameLine(): void
    {
        // `[fn () => 1, fn () => $this->value]` on one line: only the first is a violation.
        $plain     = new ArrowFunction(['expr' => new Int_(1)], ['startLine' => 12]);
        $usingThis = new ArrowFunction(
            ['expr' => new PropertyFetch(new Variable('this'), new Identifier('value'))],
            ['startLine' => 12]
        );

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([$plain, $usingThis]);

        $this->assertTrue($plain->static);
        $this->assertFalse($usingThis->static);
    }

    public function testDoesNotChangeAnonymousFunctionCallingParentOfEnclosingNonStaticMethod(): void
    {
        $callingParent = new ArrowFunction(
            ['expr' => new StaticCall(new Name('parent'), 'RUN')],
            ['startLine' => 12]
        );
        $otherParent   = new ArrowFunction(
            ['expr' => new StaticCall(new Name('parent'), 'save')],
            ['startLine' => 12]
        );
        $callingSelf   = new ArrowFunction(
            ['expr' => new StaticCall(new Name('self'), 'run')],
            ['startLine' => 12]
        );
        $dynamicName   = new ArrowFunction(
            ['expr' => new StaticCall(new Name('parent'), new Variable('method'))],
            ['startLine' => 12]
        );
        $inStatic      = new ArrowFunction(
            ['expr' => new StaticCall(new Name('parent'), 'create')],
            ['startLine' => 12]
        );
        $afterMethods  = new ArrowFunction(
            ['expr' => new StaticCall(new Name('parent'), 'run')],
            ['startLine' => 12]
        );

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([
            new ClassMethod('run', [
                'stmts' => [
                    new Return_($callingParent),
                    new Return_($otherParent),
                    new Return_($callingSelf),
                    new Return_($dynamicName),
                ],
            ]),
            new ClassMethod('create', ['flags' => Modifiers::STATIC, 'stmts' => [new Return_($inStatic)]]),
            new Return_($afterMethods),
        ]);

        $this->assertFalse($callingParent->static, 'the overridden parent method is non-static too');
        $this->assertTrue($otherParent->static);
        $this->assertTrue($callingSelf->static);
        $this->assertTrue($dynamicName->static);
        $this->assertTrue($inStatic->static, 'the overridden parent method is static too');
        $this->assertTrue($afterMethods->static, 'no enclosing method');
    }

    public function testDoesNotChangeAnonymousFunctionCallingNonStaticMethodThroughEnclosingClassName(): void
    {
        $callingOwnName   = new ArrowFunction(
            ['expr' => new StaticCall(new Name('EXAMPLE'), 'VALUE')],
            ['startLine' => 12]
        );
        $callingStatic    = new ArrowFunction(
            ['expr' => new StaticCall(new Name('Example'), 'create')],
            ['startLine' => 12]
        );
        $callingOther     = new ArrowFunction(
            ['expr' => new StaticCall(new Name('Other'), 'value')],
            ['startLine' => 12]
        );
        $inAnonymousClass = new ArrowFunction(
            ['expr' => new StaticCall(new Name('Example'), 'value')],
            ['startLine' => 12]
        );

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([
            new Class_('Example', [
                'stmts' => [
                    new ClassMethod('value'),
                    new ClassMethod('create', ['flags' => Modifiers::STATIC]),
                    new ClassMethod('run', [
                        'stmts' => [
                            new Return_($callingOwnName),
                            new Return_($callingStatic),
                            new Return_($callingOther),
                        ],
                    ]),
                ],
            ]),
            new Class_(null, [
                'stmts' => [
                    new ClassMethod('value'),
                    new ClassMethod('run', ['stmts' => [new Return_($inAnonymousClass)]]),
                ],
            ]),
        ]);

        $this->assertFalse($callingOwnName->static, 'names compare case-insensitively without a resolved name');
        $this->assertTrue($callingStatic->static);
        $this->assertTrue($callingOther->static);
        $this->assertTrue($inAnonymousClass->static, 'an anonymous class has no name to call through');
    }

    public function testDoesNotChangeClosureWhoseNestedClosureReadsThis(): void
    {
        $inner = new Closure(['stmts' => [new Return_(new Variable('this'))]], ['startLine' => 12]);
        $outer = new Closure(['stmts' => [new Return_($inner)]], ['startLine' => 12]);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([$outer]);

        $this->assertFalse($outer->static);
        $this->assertFalse($inner->static);
    }

    public function testChangesClosureWhoseNestedAnonymousClassReadsThis(): void
    {
        $anonymousClass = new Class_(null, [
            'stmts' => [new ClassMethod('run', ['stmts' => [new Return_(new Variable('this'))]])],
        ]);
        $closure        = new Closure(['stmts' => [new Return_(new New_($anonymousClass))]], ['startLine' => 12]);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(12)))->traverse([$closure]);

        $this->assertTrue($closure->static);
    }

    #[DataProvider('nestedClassLikeReadingThisProvider')]
    public function testChangesClosureWhoseNestedClassLikeReadsThis(string $expression): void
    {
        [$statements, $anonymousFunction] = $this->parseExpression($expression);

        $this->assertFalse($anonymousFunction->static);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(1)))->traverse($statements);

        $this->assertTrue($anonymousFunction->static);
    }

    /** @return iterable<string, array{string}> */
    public static function nestedClassLikeReadingThisProvider(): iterable
    {
        yield 'class' => ['function (): void { class C { public function f() { return $this; } } }'];
        yield 'trait' => ['function (): void { trait T { public function f() { return $this; } } }'];
        yield 'enum' => ['function (): void { enum E { case A; public function f() { return $this; } } }'];
    }

    #[DataProvider('objectBoundAnonymousFunctionProvider')]
    public function testDoesNotChangeDirectlyObjectBoundAnonymousFunction(string $expression): void
    {
        [$statements, $anonymousFunction] = $this->parseExpression($expression);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(1)))->traverse($statements);

        $this->assertFalse($anonymousFunction->static);
    }

    /** @return iterable<string, array{string}> */
    public static function objectBoundAnonymousFunctionProvider(): iterable
    {
        yield 'Closure bind with positional object' => [
            \Closure::class . '::bind(function (): void { foo(); }, new stdClass())',
        ];
        yield 'Closure bind with reordered named arguments' => [
            \Closure::class . '::bind(newThis: new stdClass(), closure: function (): void { foo(); })',
        ];
        yield 'arrow bind with positional object' => [\Closure::class . '::bind(fn () => foo(), new stdClass())'];
        yield 'arrow bind with reordered named arguments' => [
            \Closure::class . '::bind(newThis: new stdClass(), closure: fn () => foo())',
        ];
        yield 'closure bindTo with positional object' => [
            '(function (): void { foo(); })->bindTo(new stdClass())',
        ];
        yield 'closure bindTo with named object' => [
            '(function (): void { foo(); })->bindTo(newThis: new stdClass())',
        ];
        yield 'arrow bindTo with positional object' => ['(fn () => foo())->bindTo(new stdClass())'];
        yield 'arrow bindTo with named object' => ['(fn () => foo())->bindTo(newThis: new stdClass())'];
        yield 'closure call with positional object' => [
            '(function (): void { foo(); })->call(new stdClass())',
        ];
        yield 'closure call with named object' => [
            '(function (): void { foo(); })->call(newThis: new stdClass())',
        ];
        yield 'arrow call with positional object' => ['(fn () => foo())->call(new stdClass())'];
        yield 'arrow call with named object' => ['(fn () => foo())->call(newThis: new stdClass())'];
        yield 'nullsafe closure bindTo with object' => [
            '(function (): void { foo(); })?->bindTo(new stdClass())',
        ];
        yield 'nullsafe arrow bindTo with object' => ['(fn () => foo())?->bindTo(new stdClass())'];
        yield 'nullsafe closure call with object' => [
            '(function (): void { foo(); })?->call(new stdClass())',
        ];
        yield 'nullsafe arrow call with object' => ['(fn () => foo())?->call(new stdClass())'];
        yield 'invoked partial Closure bind with object' => [
            \Closure::class . '::bind(?, new stdClass())(function (): void { foo(); })',
        ];
        yield 'invoked partial arrow bind with object' => [
            \Closure::class . '::bind(?, new stdClass())(fn () => foo())',
        ];
        yield 'closure piped into partial Closure bind with object' => [
            '(function (): void { foo(); }) |> ' . \Closure::class . '::bind(?, new stdClass())',
        ];
        yield 'arrow piped into partial Closure bind with object' => [
            '(fn () => foo()) |> ' . \Closure::class . '::bind(?, new stdClass())',
        ];
        yield 'invoked nested partial Closure bind with object' => [
            \Closure::class . '::bind(?, ?)(?, $object)(fn () => 42)',
        ];
        yield 'invoked nested partial Closure bind with closure' => [
            \Closure::class . '::bind(?, ?)(?, $object)(function () { return 42; })',
        ];
        yield 'invoked partial first-class Closure bind with object' => [
            \Closure::class . '::bind(...)(?, $object)(fn () => 42)',
        ];
        yield 'arrow piped into nested partial Closure bind with object' => [
            '(fn () => 42) |> ' . \Closure::class . '::bind(?, ?)(?, $object)',
        ];
        yield 'invoked multi-level partial Closure bind with object' => [
            \Closure::class . '::bind(...)(?, ?)(?, $object)(fn () => 42)',
        ];
        yield 'invoked partial Closure bind with reordered named placeholders' => [
            \Closure::class . '::bind(newThis: ?, closure: ?)($object, fn () => 42)',
        ];
        yield 'invoked nested partial Closure bind with named object' => [
            \Closure::class . '::bind(?, ?)(newThis: $object, closure: ?)(fn () => 42)',
        ];
        yield 'invoked nested partial Closure bind with object after the closure' => [
            \Closure::class . '::bind(?, ?)(fn () => 42, ?)($object)',
        ];
        yield 'invoked first-class partial Closure bind with object after the closure' => [
            \Closure::class . '::bind(...)(fn () => 42, ...)($object)',
        ];
        yield 'invoked partial Closure bind holding the closure with object' => [
            \Closure::class . '::bind(fn () => 42, ?)($object)',
        ];
        yield 'object piped into partial Closure bind holding the closure' => [
            '$object |> ' . \Closure::class . '::bind(fn () => 42, ?)',
        ];
    }

    public function testObjectBindingLookupFindsTheClosureBeforeALaterAnonymousFunctionArgument(): void
    {
        [$statements, $closure] = $this->parseExpression(
            \Closure::class . '::bind(function (): void { foo(); }, (fn () => new stdClass())())'
        );
        $arrowFunction          = (new NodeFinder())->findFirstInstanceOf($statements, ArrowFunction::class);
        $this->assertInstanceOf(ArrowFunction::class, $arrowFunction);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(1)))->traverse($statements);

        $this->assertFalse($closure->static);
        $this->assertTrue($arrowFunction->static);
    }

    #[DataProvider('scopeOnlyAnonymousFunctionProvider')]
    public function testChangesScopeOnlyBoundAnonymousFunction(string $expression): void
    {
        [$statements, $anonymousFunction] = $this->parseExpression($expression);

        (new NodeTraverser(new AddStaticAnonymousFunctionVisitor(1)))->traverse($statements);

        $this->assertTrue($anonymousFunction->static);
    }

    /** @return iterable<string, array{string}> */
    public static function scopeOnlyAnonymousFunctionProvider(): iterable
    {
        yield 'arrow piped into partial Closure bind with explicit null' => [
            '(fn () => foo()) |> ' . \Closure::class . '::bind(?, null, Foo::class)',
        ];
        yield 'invoked partial Closure bind with explicit null' => [
            \Closure::class . '::bind(?, null, Foo::class)(fn () => foo())',
        ];
        yield 'invoked nested partial Closure bind with explicit null' => [
            \Closure::class . '::bind(?, ?)(?, null)(fn () => 42)',
        ];
        yield 'arrow piped into nested partial Closure bind with explicit null' => [
            '(fn () => 42) |> ' . \Closure::class . '::bind(?, ?)(?, null)',
        ];
        yield 'invoked nested partial Closure bind with named explicit null' => [
            \Closure::class . '::bind(?, ?)(newThis: null, closure: ?)(fn () => 42)',
        ];
        yield 'invoked nested partial unrelated static bind call' => [
            'Other::bind(?, ?)(?, $object)(fn () => 42)',
        ];
        yield 'ordinary nested function call' => ['wrap()($object)(fn () => 42)'];
        yield 'nested partial application of a function' => ['array_map(?, ?)(?, [1])(fn () => 42)'];
        yield 'invoked nested partial Closure bind with explicit null after the closure' => [
            \Closure::class . '::bind(?, ?)(fn () => 42, ?)(null)',
        ];
        yield 'invoked nested partial Closure bind with named explicit null after the closure' => [
            \Closure::class . '::bind(?, ?)(fn () => 42, ?)(newThis: null)',
        ];
        yield 'invoked first-class partial Closure bind with explicit null after the closure' => [
            \Closure::class . '::bind(...)(fn () => 42, ...)(null)',
        ];
        yield 'invoked partial Closure bind holding the closure with explicit null' => [
            \Closure::class . '::bind(fn () => 42, ?)(null)',
        ];
        yield 'explicit null piped into partial Closure bind holding the closure' => [
            'null |> ' . \Closure::class . '::bind(fn () => 42, ?)',
        ];
        yield 'explicit null piped into nested partial Closure bind holding the closure' => [
            'null |> ' . \Closure::class . '::bind(?, ?)(fn () => 42, ?)',
        ];
        yield 'Closure bind with explicit null' => [
            \Closure::class . '::bind(function (): void { foo(); }, null, Foo::class)',
        ];
        yield 'arrow bind with explicit null' => [\Closure::class . '::bind(fn () => foo(), null, Foo::class)'];
        yield 'Closure bind with named explicit null' => [
            \Closure::class
                . '::bind(newThis: null, closure: function (): void { foo(); }, newScope: Foo::class)',
        ];
        yield 'arrow bind with named explicit null' => [
            \Closure::class . '::bind(newThis: null, closure: fn () => foo(), newScope: Foo::class)',
        ];
        yield 'closure bindTo with explicit null' => [
            '(function (): void { foo(); })->bindTo(null, Foo::class)',
        ];
        yield 'arrow bindTo with explicit null' => ['(fn () => foo())->bindTo(null, Foo::class)'];
        yield 'closure bindTo with named explicit null' => [
            '(function (): void { foo(); })->bindTo(newThis: null, newScope: Foo::class)',
        ];
        yield 'arrow bindTo with named explicit null' => [
            '(fn () => foo())->bindTo(newThis: null, newScope: Foo::class)',
        ];
        yield 'unrelated static bind call' => [
            'Other::bind(function (): void { foo(); }, new stdClass())',
        ];
        yield 'unrelated Closure static method' => [
            \Closure::class . '::fromCallable(function (): void { foo(); })',
        ];
        yield 'unrelated anonymous function method call' => [
            '(function (): void { foo(); })->__invoke()',
        ];
        yield 'bindTo on a non-anonymous-function receiver' => [
            '$closure = function (): void { foo(); }; $service->bindTo(new stdClass())',
        ];
        yield 'call on a non-anonymous-function receiver' => [
            '$closure = function (): void { foo(); }; $service->call(new stdClass())',
        ];
    }

    public function testDoesNotChangeNonAnonymousFunctionNode(): void
    {
        $addStaticAnonymousFunctionVisitor = new AddStaticAnonymousFunctionVisitor(12);

        $this->assertNotInstanceOf(
            Node::class,
            $addStaticAnonymousFunctionVisitor->enterNode(
                new ClassMethod('save', [], ['startLine' => 12])
            )
        );
    }

    /**
     * @return array{array<Node\Stmt>, Closure|ArrowFunction}
     */
    private function parseExpression(string $expression): array
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $expression . ';');
        $this->assertIsArray($statements);

        $anonymousFunction = (new NodeFinder())->findFirst(
            $statements,
            static fn (Node $node): bool => $node instanceof Closure || $node instanceof ArrowFunction
        );
        if (! $anonymousFunction instanceof Closure && ! $anonymousFunction instanceof ArrowFunction) {
            self::fail('Expected an anonymous function in the parsed expression');
        }

        return [$statements, $anonymousFunction];
    }
}
