<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FunctionLikeAnalysis;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\LayerResolver\Resolvers\PathLayerResolver;
use Boundwize\StructArmed\Util\PhpParser\ObjectBoundAnonymousFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_column;
use function sprintf;

/**
 * Collection of named functions, closures, and arrow functions by the
 * AnalysisNodeCollector into FunctionNodes and AnonymousFunctionNodes.
 */
#[CoversClass(AnonymousFunctionNode::class)]
#[CoversClass(AnalysisNodeCollector::class)]
#[CoversClass(FunctionLikeAnalysis::class)]
#[CoversClass(FunctionNode::class)]
#[CoversClass(ObjectBoundAnonymousFunction::class)]
final class FunctionLikeCollectionTest extends TestCase
{
    private const BASE_PATH = '/structarmed-test-project';

    private const FILE = self::BASE_PATH . '/src/Domain/helpers.php';

    private function makeCollector(string $code, string $file = self::FILE): AnalysisNodeCollector
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);
        $parser                = (new ParserFactory())->createForNewestSupportedVersion();
        $ast                   = $parser->parse($code);

        $analysisNodeCollector->setCurrentFile($file);

        $nodeTraverser = new NodeTraverser(new NameResolver(), $analysisNodeCollector);
        $nodeTraverser->traverse($ast ?? []);

        return $analysisNodeCollector;
    }

    private function collectFunction(string $code): FunctionNode
    {
        $functionNodes = $this->makeCollector($code)->getFunctionNodes();
        $this->assertCount(1, $functionNodes, 'Expected exactly one function node');

        return $functionNodes[0];
    }

    private function collectAnonymousFunction(string $code): AnonymousFunctionNode
    {
        $anonymousFunctionNodes = $this->makeCollector($code)->getAnonymousFunctionNodes();
        $this->assertCount(1, $anonymousFunctionNodes, 'Expected exactly one anonymous function node');

        return $anonymousFunctionNodes[0];
    }

    public function testCollectsNamespacedFunctionWithLayerAndSignature(): void
    {
        $functionNode = $this->collectFunction(
            '<?php namespace App\Domain;' . "\n"
            . 'function format(int $amount, string $currency): string { return "x"; }'
        );

        $this->assertSame('App\Domain\format', $functionNode->functionName);
        $this->assertSame(self::FILE, $functionNode->file);
        $this->assertSame(2, $functionNode->line);
        $this->assertSame('Domain', $functionNode->layer);
        $this->assertSame(['Domain'], $functionNode->layers);
        $this->assertTrue($functionNode->hasReturnType);
        $this->assertSame(2, $functionNode->paramCount);
        $this->assertSame(1, $functionNode->cyclomaticComplexity);
        $this->assertSame(1, $functionNode->lineCount);
    }

    public function testCollectsGlobalFunctionOutsideAnyLayer(): void
    {
        $functionNode = $this->makeCollector(
            '<?php function helper() {}',
            self::BASE_PATH . '/bootstrap.php'
        )->getFunctionNodes()[0] ?? null;

        $this->assertInstanceOf(FunctionNode::class, $functionNode);
        $this->assertSame('helper', $functionNode->functionName);
        $this->assertNull($functionNode->layer);
        $this->assertSame([], $functionNode->layers);
        $this->assertFalse($functionNode->hasReturnType);
        $this->assertSame(0, $functionNode->paramCount);
        $this->assertSame(0, $functionNode->lineCount);
    }

    public function testSelectsMostSpecificLayerWhenMultipleLayersMatch(): void
    {
        $pathLayerResolver     = new PathLayerResolver(
            ['Source' => 'src/', 'Domain' => 'src/Domain/'],
            self::BASE_PATH
        );
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);
        $parser                = (new ParserFactory())->createForNewestSupportedVersion();
        $ast                   = $parser->parse('<?php namespace App\Domain; function helper(): void {}');

        $analysisNodeCollector->setCurrentFile(self::FILE);

        $nodeTraverser = new NodeTraverser(new NameResolver(), $analysisNodeCollector);
        $nodeTraverser->traverse($ast ?? []);

        $functionNode = $analysisNodeCollector->getFunctionNodes()[0];

        $this->assertSame('Domain', $functionNode->layer);
        $this->assertSame(['Source', 'Domain'], $functionNode->layers);
    }

    public function testClassDependenciesPreserveOrderAndIgnoreCase(): void
    {
        $functionNode = $this->collectFunction(<<<'PHP'
            <?php

            function run(): void
            {
                \Vendor\helper();
                \Vendor\SHARED();
                new \Vendor\Shared();
                echo \Vendor\VALUE;
                (static fn (): \Vendor\Money => new \Vendor\Money())();
            }
            PHP);

        $this->assertSame(
            ['Vendor\helper', 'Vendor\SHARED', 'Vendor\Shared', 'Vendor\VALUE', 'Vendor\Money'],
            $functionNode->dependencies
        );
        $this->assertSame(
            ['Vendor\SHARED', 'Vendor\Shared', 'Vendor\Money'],
            $functionNode->classDependencies
        );
    }

    public function testClassDependenciesAreEmptyWithoutClassLikeNames(): void
    {
        $functionNode = $this->collectFunction('<?php function run(): void { \Vendor\helper(); echo \Vendor\VALUE; }');

        $this->assertSame(['Vendor\helper', 'Vendor\VALUE'], $functionNode->dependencies);
        $this->assertSame([], $functionNode->classDependencies);
    }

    public function testCollectsFunctionDependenciesWithoutSeedingNamespaceImports(): void
    {
        $functionNode = $this->collectFunction(
            '<?php namespace App\Domain;' . "\n"
            . 'use App\Infrastructure\Mailer;' . "\n"
            . 'use Psr\Log\LoggerInterface;' . "\n"
            . 'function notify(Mailer $mailer, \DateTimeImmutable $at): void {'
            . ' $x = \App\Domain\Order::class; }'
        );

        // Unlike a class-like, the function does not inherit the unused
        // LoggerInterface import: a file's imports are not each function's.
        $this->assertSame(
            ['App\Infrastructure\Mailer', 'DateTimeImmutable', 'App\Domain\Order'],
            $functionNode->dependencies
        );
    }

    public function testFunctionReferencesStillCountAsFileReferences(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'function check(object $value): bool { return $value instanceof Contract; }'
        );

        // Usage-aware rules keep relying on file references for procedural code.
        $this->assertSame([self::FILE => ['App\Domain\Contract']], $analysisNodeCollector->getFileReferences());
        $this->assertSame(['App\Domain\Contract'], $analysisNodeCollector->getFunctionNodes()[0]->dependencies);
    }

    public function testCollectsFunctionCallsSuperglobalsAndLanguageConstructs(): void
    {
        $functionNode = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'function local(): void {}' . "\n"
            . 'function handle(): void { local(); strlen("x"); $id = $_GET["id"]; echo $id; exit(1); }'
        )->getFunctionNodes()[1];

        $this->assertSame('App\Domain\handle', $functionNode->functionName);
        $this->assertSame(['App\Domain\local', '?App\Domain\strlen'], $functionNode->functionCalls);
        $this->assertSame(['$_GET'], $functionNode->superglobals);
        $this->assertSame(['echo', 'exit'], $functionNode->languageConstructs);
        $this->assertTrue($functionNode->callsFunction('App\Domain\local'));
        $this->assertTrue($functionNode->accessesSuperglobals());
        $this->assertTrue($functionNode->usesLanguageConstruct('die'));
    }

    public function testResolvesCallToFunctionDeclaredLaterInFile(): void
    {
        $functionNode = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'function caller(): void { callee(); }' . "\n"
            . 'function callee(): void {}'
        )->getFunctionNodes()[0];

        // Function nodes are built after the whole file is traversed, so a
        // call to a function declared further down still resolves.
        $this->assertSame('App\Domain\caller', $functionNode->functionName);
        $this->assertSame(['App\Domain\callee'], $functionNode->functionCalls);
    }

    public function testCalculatesFunctionCyclomaticComplexityAndLineCount(): void
    {
        $functionNode = $this->collectFunction(
            '<?php namespace App\Domain;' . "\n"
            . 'function score(int $n): int {' . "\n"
            . '    if ($n > 1 && $n < 10) {' . "\n"
            . '        return 1;' . "\n"
            . '    }' . "\n"
            . '    foreach ([1, 2] as $item) {' . "\n"
            . '        $n += $item ?? 0;' . "\n"
            . '    }' . "\n"
            . '    return $n;' . "\n"
            . '}'
        );

        // 1 + if + && + foreach + ??
        $this->assertSame(5, $functionNode->cyclomaticComplexity);
        $this->assertSame(7, $functionNode->lineCount);
    }

    public function testFunctionNodesAreCollectedAfterClassNodesInSourceOrder(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'function first(): void {}' . "\n"
            . 'final class Foo {}' . "\n"
            . 'function second(): void {}'
        );

        $this->assertSame(['App\Domain\Foo'], [$analysisNodeCollector->getClassNodes()[0]->className]);
        $this->assertSame(
            ['App\Domain\first', 'App\Domain\second'],
            [
                $analysisNodeCollector->getFunctionNodes()[0]->functionName,
                $analysisNodeCollector->getFunctionNodes()[1]->functionName,
            ]
        );
    }

    public function testCollectsTopLevelClosure(): void
    {
        $anonymousFunctionNode = $this->collectAnonymousFunction(
            '<?php namespace App\Domain;' . "\n"
            . '$fn = function (int $a, int $b): int { return $a + $b; };'
        );

        $this->assertSame(self::FILE, $anonymousFunctionNode->file);
        $this->assertSame(2, $anonymousFunctionNode->line);
        $this->assertSame('Domain', $anonymousFunctionNode->layer);
        $this->assertFalse($anonymousFunctionNode->isArrowFunction);
        $this->assertFalse($anonymousFunctionNode->isStatic);
        $this->assertNull($anonymousFunctionNode->enclosingClassName);
        $this->assertNull($anonymousFunctionNode->enclosingFunctionName);
        $this->assertTrue($anonymousFunctionNode->hasReturnType);
        $this->assertSame(2, $anonymousFunctionNode->paramCount);
        $this->assertSame(1, $anonymousFunctionNode->cyclomaticComplexity);
        $this->assertSame(1, $anonymousFunctionNode->lineCount);
    }

    public function testCollectsStaticArrowFunction(): void
    {
        $anonymousFunctionNode = $this->collectAnonymousFunction(
            '<?php namespace App\Domain;' . "\n"
            . '$fn = static fn (int $a) => $a > 1 ? $a : 0;'
        );

        $this->assertTrue($anonymousFunctionNode->isArrowFunction);
        $this->assertTrue($anonymousFunctionNode->isStatic);
        $this->assertFalse($anonymousFunctionNode->hasReturnType);
        $this->assertSame(1, $anonymousFunctionNode->paramCount);
        $this->assertSame(2, $anonymousFunctionNode->cyclomaticComplexity);
        $this->assertSame(1, $anonymousFunctionNode->lineCount);
        $this->assertSame('Arrow function', $anonymousFunctionNode->getType());
    }

    public function testRecordsEnclosingClassAndCountsClosureBodyOnBothNodes(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'use App\Infrastructure\Mailer;' . "\n"
            . 'final class Handler {' . "\n"
            . '    public function handle(): void {' . "\n"
            . '        $send = function () { $m = new \App\Infrastructure\Mailer(); strlen("x"); exit; };' . "\n"
            . '    }' . "\n"
            . '}'
        );

        $anonymousFunctionNode = $analysisNodeCollector->getAnonymousFunctionNodes()[0];
        $classNode             = $analysisNodeCollector->getClassNodes()[0];

        $this->assertSame('App\Domain\Handler', $anonymousFunctionNode->enclosingClassName);
        $this->assertNull($anonymousFunctionNode->enclosingFunctionName);
        $this->assertSame('App\Domain\Handler', $anonymousFunctionNode->enclosingScopeName());
        $this->assertSame(5, $anonymousFunctionNode->line);

        // Neither function-like inherits the namespace imports; the class does.
        $this->assertSame(['App\Infrastructure\Mailer'], $anonymousFunctionNode->dependencies);
        $this->assertSame(['App\Infrastructure\Mailer'], $classNode->dependencies);

        $this->assertSame(['?App\Domain\strlen'], $anonymousFunctionNode->functionCalls);
        $this->assertSame(['?App\Domain\strlen'], $classNode->functionCalls);
        $this->assertSame(['exit'], $anonymousFunctionNode->languageConstructs);
        $this->assertSame(['exit'], $classNode->languageConstructs);
    }

    public function testRecordsEnclosingFunctionForClosureInsideNamedFunction(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'function build(): callable { return fn () => $_POST["x"] ?? null; }'
        );

        $anonymousFunctionNode = $analysisNodeCollector->getAnonymousFunctionNodes()[0];
        $functionNode          = $analysisNodeCollector->getFunctionNodes()[0];

        $this->assertNull($anonymousFunctionNode->enclosingClassName);
        $this->assertSame('App\Domain\build', $anonymousFunctionNode->enclosingFunctionName);
        $this->assertSame('App\Domain\build', $anonymousFunctionNode->enclosingScopeName());
        $this->assertSame(['$_POST'], $anonymousFunctionNode->superglobals);
        $this->assertSame(2, $anonymousFunctionNode->cyclomaticComplexity);

        // The enclosing function sees the closure body too.
        $this->assertSame(['$_POST'], $functionNode->superglobals);
        $this->assertSame(2, $functionNode->cyclomaticComplexity);
    }

    public function testRestoresNearestNamedFunctionThroughNestedAnonymousScopes(): void
    {
        $collector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App\Domain;
            function outer(): void
            {
                $closure = function () {
                    fn () => 1;
                    function inner(): void
                    {
                        $nested = function () {
                            return fn () => new class {};
                        };
                    }
                    fn () => new class {};
                };
            }
            fn () => fn () => new class {};
            PHP);

        $this->assertSame(
            [
                'App\Domain\outer',
                'App\Domain\outer',
                'App\Domain\inner',
                'App\Domain\inner',
                'App\Domain\outer',
                null,
                null,
            ],
            array_column($collector->getAnonymousFunctionNodes(), 'enclosingFunctionName'),
        );
        $this->assertSame(
            ['App\Domain\inner', 'App\Domain\outer', null],
            array_column($collector->getAnonymousClassNodes(), 'enclosingFunctionName'),
        );
        $this->assertSame(
            ['App\Domain\outer', 'App\Domain\inner'],
            array_column($collector->getFunctionNodes(), 'functionName'),
        );
    }

    public function testNestedClosuresEachGetTheirOwnNodeAndComplexity(): void
    {
        $anonymousFunctionNodes = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . '$outer = function () {' . "\n"
            . '    $inner = function () { if (true) { return 1; } };' . "\n"
            . '    return $inner;' . "\n"
            . '};'
        )->getAnonymousFunctionNodes();

        $this->assertCount(2, $anonymousFunctionNodes);
        // Source order: the outer closure is entered first.
        $this->assertSame(2, $anonymousFunctionNodes[0]->line);
        $this->assertSame(2, $anonymousFunctionNodes[0]->cyclomaticComplexity);
        $this->assertSame(3, $anonymousFunctionNodes[1]->line);
        $this->assertSame(2, $anonymousFunctionNodes[1]->cyclomaticComplexity);
    }

    public function testClosureInsideAnonymousClassResolvesToTheNamedEnclosingClass(): void
    {
        $anonymousFunctionNode = $this->collectAnonymousFunction(
            '<?php namespace App\Domain;' . "\n"
            . 'final class Factory {' . "\n"
            . '    public function make(): object {' . "\n"
            . '        return new class { public function run(): callable { return fn () => 1; } };' . "\n"
            . '    }' . "\n"
            . '}'
        );

        $this->assertSame('App\Domain\Factory', $anonymousFunctionNode->enclosingClassName);
    }

    public function testClosureInsideTopLevelAnonymousClassHasNoEnclosingScope(): void
    {
        $anonymousFunctionNode = $this->collectAnonymousFunction(
            '<?php namespace App\Domain;' . "\n"
            . 'return new class { public function run(): callable { return fn () => 1; } };'
        );

        $this->assertNull($anonymousFunctionNode->enclosingClassName);
        $this->assertNull($anonymousFunctionNode->enclosingFunctionName);
        $this->assertSame('file scope', $anonymousFunctionNode->enclosingScopeName());
    }

    public function testTracksThisUsageThroughNestedClosuresButNotAcrossAnonymousClasses(): void
    {
        $anonymousFunctionNodes = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'final class Handler {' . "\n"
            . '    public function handle(): void {' . "\n"
            . '        $plain = fn () => 1;' . "\n"
            . '        $outer = function () { return function () { return $this->x; }; };' . "\n"
            . '        $anon  = function () { return new class { public function run() { return $this; } }; };' . "\n"
            . '        $static = static fn () => 2;' . "\n"
            . '    }' . "\n"
            . '}'
        )->getAnonymousFunctionNodes();

        $this->assertCount(5, $anonymousFunctionNodes);
        $this->assertFalse($anonymousFunctionNodes[0]->usesThis, 'plain arrow function');
        $this->assertTrue($anonymousFunctionNodes[1]->usesThis, 'outer closure captures $this for the inner one');
        $this->assertTrue($anonymousFunctionNodes[2]->usesThis, 'inner closure reads $this');
        $this->assertFalse($anonymousFunctionNodes[3]->usesThis, '$this inside the anonymous class is its own');
        $this->assertFalse($anonymousFunctionNodes[4]->usesThis, 'static arrow function');
        $this->assertTrue($anonymousFunctionNodes[4]->isStatic);
    }

    public function testParentCallOfEnclosingNonStaticMethodCountsAsThisUsage(): void
    {
        $anonymousFunctionNodes = $this->makeCollector(
            <<<'PHP'
                <?php

                namespace App\Domain;

                final class Handler extends Base
                {
                    public function run(string $method): array
                    {
                        return [
                            fn () => parent::RUN(),
                            function () { return fn () => parent::run(); },
                            fn () => self::run(),
                            fn () => parent::other(),
                            fn () => parent::$method(),
                        ];
                    }

                    public static function create(): callable
                    {
                        return fn () => new class extends Other {
                            public function run(): callable { return fn () => parent::run(); }
                            public function create(): callable { return fn () => parent::make(); }
                        };
                    }

                    public static function build(): callable
                    {
                        return fn () => parent::build();
                    }
                }

                $outside = fn () => parent::run();

                PHP
        )->getAnonymousFunctionNodes();

        $this->assertCount(11, $anonymousFunctionNodes);
        $this->assertTrue($anonymousFunctionNodes[0]->usesThis, 'method names are case-insensitive');
        $this->assertTrue($anonymousFunctionNodes[1]->usesThis, 'outer closure captures $this for the inner one');
        $this->assertTrue($anonymousFunctionNodes[2]->usesThis, 'inner arrow function');
        $this->assertTrue($anonymousFunctionNodes[3]->usesThis, 'self:: calls a locally declared non-static method');
        $this->assertFalse($anonymousFunctionNodes[4]->usesThis, 'another parent method');
        $this->assertFalse($anonymousFunctionNodes[5]->usesThis, 'dynamic method name');
        $this->assertFalse($anonymousFunctionNodes[6]->usesThis, 'the call belongs to the anonymous class');
        $this->assertTrue($anonymousFunctionNodes[7]->usesThis, 'non-static method of the anonymous class');
        $this->assertFalse($anonymousFunctionNodes[8]->usesThis, 'another parent method of the anonymous class');
        $this->assertFalse($anonymousFunctionNodes[9]->usesThis, 'static method');
        $this->assertFalse($anonymousFunctionNodes[10]->usesThis, 'no enclosing method');
    }

    #[DataProvider('provideImplicitThisMethodCalls')]
    public function testTracksImplicitThisUsageForStaticCallSyntax(
        string $className,
        string $methodName,
        bool $usesThis,
    ): void {
        $anonymousFunctionNode = $this->collectAnonymousFunction(sprintf(
            <<<'PHP'
                <?php

                namespace App\Domain;

                final class Handler
                {
                    public function run(): void {}
                    public static function create(): void {}

                    public function callback(): \Closure
                    {
                        return fn () => %s::%s();
                    }
                }
                PHP,
            $className,
            $methodName,
        ));

        $this->assertSame($usesThis, $anonymousFunctionNode->usesThis);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function provideImplicitThisMethodCalls(): iterable
    {
        yield 'late static binding to instance method' => ['static', 'run', true];
        yield 'self instance method' => ['self', 'run', true];
        yield 'own class instance method' => ['Handler', 'run', true];
        yield 'case-insensitive class and method' => ['HANDLER', 'RUN', true];
        yield 'fully qualified own class' => ['\\App\\Domain\\Handler', 'run', true];
        yield 'another class with the same method name' => ['Other', 'run', false];
        yield 'late static binding to static method' => ['static', 'create', false];
    }

    public function testIgnoresVariableVariablesWhenTrackingThisAndSuperglobals(): void
    {
        $anonymousFunctionNode = $this->collectAnonymousFunction(
            '<?php $name = "this"; $fn = function () use ($name) { return $$name; };'
        );

        $this->assertFalse($anonymousFunctionNode->usesThis);
        $this->assertFalse($anonymousFunctionNode->accessesSuperglobals());
    }

    public function testTracksThisUsageInTopLevelClosure(): void
    {
        $anonymousFunctionNode = $this->collectAnonymousFunction(
            '<?php $bound = function () { return $this->value; };'
        );

        $this->assertTrue($anonymousFunctionNode->usesThis);
    }

    #[DataProvider('objectBindingProvider')]
    public function testTracksDirectObjectBindingSeparatelyFromThisUsage(
        string $expression,
        bool $requiresObjectBinding,
    ): void {
        $anonymousFunctionNode = $this->collectAnonymousFunction('<?php ' . $expression . ';');

        $this->assertSame($requiresObjectBinding, $anonymousFunctionNode->requiresObjectBinding);
        $this->assertFalse($anonymousFunctionNode->usesThis);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function objectBindingProvider(): iterable
    {
        yield 'Closure bind with positional object' => [
            \Closure::class . '::bind(function (): void { foo(); }, new stdClass())',
            true,
        ];
        yield 'Closure bind with reordered named arguments' => [
            \Closure::class . '::bind(newThis: new stdClass(), closure: function (): void { foo(); })',
            true,
        ];
        yield 'arrow bind with positional object' => [
            \Closure::class . '::bind(fn () => foo(), new stdClass())',
            true,
        ];
        yield 'arrow bind with reordered named arguments' => [
            \Closure::class . '::bind(newThis: new stdClass(), closure: fn () => foo())',
            true,
        ];
        yield 'closure bindTo with positional object' => [
            '(function (): void { foo(); })->bindTo(new stdClass())',
            true,
        ];
        yield 'closure bindTo with named object' => [
            '(function (): void { foo(); })->bindTo(newThis: new stdClass())',
            true,
        ];
        yield 'arrow bindTo with positional object' => ['(fn () => foo())->bindTo(new stdClass())', true];
        yield 'arrow bindTo with named object' => ['(fn () => foo())->bindTo(newThis: new stdClass())', true];
        yield 'closure call with positional object' => [
            '(function (): void { foo(); })->call(new stdClass())',
            true,
        ];
        yield 'closure call with named object' => [
            '(function (): void { foo(); })->call(newThis: new stdClass())',
            true,
        ];
        yield 'arrow call with positional object' => ['(fn () => foo())->call(new stdClass())', true];
        yield 'arrow call with named object' => ['(fn () => foo())->call(newThis: new stdClass())', true];
        yield 'nullsafe closure bindTo with object' => [
            '(function (): void { foo(); })?->bindTo(new stdClass())',
            true,
        ];
        yield 'nullsafe arrow bindTo with object' => ['(fn () => foo())?->bindTo(new stdClass())', true];
        yield 'nullsafe closure call with object' => [
            '(function (): void { foo(); })?->call(new stdClass())',
            true,
        ];
        yield 'nullsafe arrow call with object' => ['(fn () => foo())?->call(new stdClass())', true];
        yield 'Closure bind with explicit null' => [
            \Closure::class . '::bind(function (): void { foo(); }, null, Foo::class)',
            false,
        ];
        yield 'arrow bind with explicit null' => [\Closure::class . '::bind(fn () => foo(), null, Foo::class)', false];
        yield 'Closure bind with named explicit null' => [
            \Closure::class
                . '::bind(newThis: null, closure: function (): void { foo(); }, newScope: Foo::class)',
            false,
        ];
        yield 'arrow bind with named explicit null' => [
            \Closure::class . '::bind(newThis: null, closure: fn () => foo(), newScope: Foo::class)',
            false,
        ];
        yield 'closure bindTo with explicit null' => [
            '(function (): void { foo(); })->bindTo(null, Foo::class)',
            false,
        ];
        yield 'arrow bindTo with explicit null' => ['(fn () => foo())->bindTo(null, Foo::class)', false];
        yield 'closure bindTo with named explicit null' => [
            '(function (): void { foo(); })->bindTo(newThis: null, newScope: Foo::class)',
            false,
        ];
        yield 'arrow bindTo with named explicit null' => [
            '(fn () => foo())->bindTo(newThis: null, newScope: Foo::class)',
            false,
        ];
        yield 'unrelated static bind call' => [
            'Other::bind(function (): void { foo(); }, new stdClass())',
            false,
        ];
        yield 'unrelated Closure static method' => [
            \Closure::class . '::fromCallable(function (): void { foo(); })',
            false,
        ];
        yield 'unrelated anonymous function method call' => [
            '(function (): void { foo(); })->__invoke()',
            false,
        ];
        yield 'bindTo on a non-anonymous-function receiver' => [
            '$closure = function (): void { foo(); }; $service->bindTo(new stdClass())',
            false,
        ];
        yield 'call on a non-anonymous-function receiver' => [
            '$closure = function (): void { foo(); }; $service->call(new stdClass())',
            false,
        ];
        yield 'Closure bind with arbitrary newThis expression' => [
            \Closure::class . '::bind(function (): void { foo(); }, $newThis)',
            true,
        ];
        yield 'invoked partial Closure bind with object' => [
            \Closure::class . '::bind(?, new stdClass())(function (): void { foo(); })',
            true,
        ];
        yield 'invoked partial arrow bind with object' => [
            \Closure::class . '::bind(?, new stdClass())(fn () => foo())',
            true,
        ];
        yield 'invoked partial Closure bind with object placeholder' => [
            \Closure::class . '::bind(?, ?)(fn () => foo(), new stdClass())',
            true,
        ];
        yield 'invoked first-class Closure bind with object' => [
            \Closure::class . '::bind(...)(fn () => foo(), new stdClass())',
            true,
        ];
        yield 'invoked partial Closure bind with explicit null' => [
            \Closure::class . '::bind(?, null, Foo::class)(fn () => foo())',
            false,
        ];
        yield 'invoked partial Closure bind with explicit null argument' => [
            \Closure::class . '::bind(?, ?)(fn () => foo(), null)',
            false,
        ];
        yield 'invoked Closure bind result' => [
            \Closure::class . '::bind($closure, new stdClass())(fn () => foo())',
            false,
        ];
        yield 'invoked partial unrelated static bind call' => [
            'Other::bind(?, new stdClass())(fn () => foo())',
            false,
        ];
        yield 'closure piped into partial Closure bind with object' => [
            '(function (): void { foo(); }) |> ' . \Closure::class . '::bind(?, new stdClass())',
            true,
        ];
        yield 'arrow piped into partial Closure bind with object' => [
            '(fn () => foo()) |> ' . \Closure::class . '::bind(?, new stdClass())',
            true,
        ];
        yield 'arrow piped into partial Closure bind with explicit null' => [
            '(fn () => foo()) |> ' . \Closure::class . '::bind(?, null, Foo::class)',
            false,
        ];
        yield 'arrow piped into the newThis placeholder' => [
            '(fn () => foo()) |> ' . \Closure::class . '::bind($closure, ?)',
            false,
        ];
        yield 'arrow piped into partial unrelated static bind call' => [
            '(fn () => foo()) |> Other::bind(?, new stdClass())',
            false,
        ];
        yield 'arrow piped into a function' => ['(fn () => foo()) |> bar(...)', false];
        yield 'variable piped into partial Closure bind' => [
            '$closure = fn () => foo(); $closure |> ' . \Closure::class . '::bind(?, new stdClass())',
            false,
        ];
        yield 'invoked partial bind on an aliased Closure import' => [
            'namespace App; use Closure as Binder; Binder::bind(?, new \stdClass())(fn () => foo())',
            true,
        ];
        yield 'arrow piped into partial bind on an aliased Closure import' => [
            'namespace App; use Closure as Binder; (fn () => foo()) |> Binder::bind(?, new \stdClass())',
            true,
        ];
        yield 'invoked partial bind on a namespaced class named Closure' => [
            'namespace App; Closure::bind(?, new \stdClass())(fn () => foo())',
            false,
        ];
        yield 'arrow piped into partial bind on a namespaced class named Closure' => [
            'namespace App; (fn () => foo()) |> Closure::bind(?, new \stdClass())',
            false,
        ];
        yield 'invoked nested partial Closure bind with object' => [
            \Closure::class . '::bind(?, ?)(?, $object)(fn () => 42)',
            true,
        ];
        yield 'invoked nested partial Closure bind with closure' => [
            \Closure::class . '::bind(?, ?)(?, $object)(function () { return 42; })',
            true,
        ];
        yield 'invoked partial first-class Closure bind with object' => [
            \Closure::class . '::bind(...)(?, $object)(fn () => 42)',
            true,
        ];
        yield 'arrow piped into nested partial Closure bind with object' => [
            '(fn () => 42) |> ' . \Closure::class . '::bind(?, ?)(?, $object)',
            true,
        ];
        yield 'invoked multi-level partial Closure bind with object' => [
            \Closure::class . '::bind(...)(?, ?)(?, $object)(fn () => 42)',
            true,
        ];
        yield 'invoked partial Closure bind with reordered named placeholders' => [
            \Closure::class . '::bind(newThis: ?, closure: ?)($object, fn () => 42)',
            true,
        ];
        yield 'invoked nested partial Closure bind with named object' => [
            \Closure::class . '::bind(?, ?)(newThis: $object, closure: ?)(fn () => 42)',
            true,
        ];
        yield 'invoked partial Closure bind with named object and variadic placeholder' => [
            \Closure::class . '::bind(newThis: $object, ...)(fn () => 42)',
            true,
        ];
        yield 'nested partial Closure bind awaiting its object' => [
            '$bind = ' . \Closure::class . '::bind(?, ?)(fn () => 42, ?)',
            true,
        ];
        yield 'invoked nested partial bind on an aliased Closure import' => [
            'namespace App; use Closure as Binder; Binder::bind(?, ?)(?, $object)(fn () => 42)',
            true,
        ];
        yield 'invoked nested partial Closure bind with explicit null' => [
            \Closure::class . '::bind(?, ?)(?, null)(fn () => 42)',
            false,
        ];
        yield 'invoked partial first-class Closure bind with explicit null' => [
            \Closure::class . '::bind(...)(?, null)(fn () => 42)',
            false,
        ];
        yield 'invoked partial Closure bind with reordered named placeholders and explicit null' => [
            \Closure::class . '::bind(newThis: ?, closure: ?)(null, fn () => 42)',
            false,
        ];
        yield 'invoked nested partial Closure bind with named explicit null' => [
            \Closure::class . '::bind(?, ?)(newThis: null, closure: ?)(fn () => 42)',
            false,
        ];
        yield 'invoked partial Closure bind with named explicit null and variadic placeholder' => [
            \Closure::class . '::bind(newThis: null, ...)(fn () => 42)',
            false,
        ];
        yield 'arrow piped into nested partial Closure bind with explicit null' => [
            '(fn () => 42) |> ' . \Closure::class . '::bind(?, ?)(?, null)',
            false,
        ];
        yield 'arrow piped into nested partial Closure bind as the object' => [
            '(fn () => 42) |> ' . \Closure::class . '::bind(?, ?)($closure, ?)',
            false,
        ];
        yield 'invoked result of a nested partial Closure bind' => [
            \Closure::class . '::bind(?, ?)($closure, $object)(fn () => 42)',
            false,
        ];
        yield 'invoked nested partial unrelated static bind call' => [
            'Other::bind(?, ?)(?, $object)(fn () => 42)',
            false,
        ];
        yield 'invoked nested partial bind on a namespaced class named Closure' => [
            'namespace App; Closure::bind(?, ?)(?, $object)(fn () => 42)',
            false,
        ];
        yield 'ordinary nested function call' => ['wrap()($object)(fn () => 42)', false];
        yield 'nested partial application of a function' => ['array_map(?, ?)(?, [1])(fn () => 42)', false];
        yield 'arrow piped into nested partial application of a function' => [
            '(fn () => 42) |> array_map(?, ?)(?, [1])',
            false,
        ];
        yield 'invoked nested partial Closure bind with object after the closure' => [
            \Closure::class . '::bind(?, ?)(fn () => 42, ?)($object)',
            true,
        ];
        yield 'invoked first-class partial Closure bind with object after the closure' => [
            \Closure::class . '::bind(...)(fn () => 42, ...)($object)',
            true,
        ];
        yield 'invoked partial Closure bind holding the closure with object' => [
            \Closure::class . '::bind(fn () => 42, ?)($object)',
            true,
        ];
        yield 'object piped into partial Closure bind holding the closure' => [
            '$object |> ' . \Closure::class . '::bind(fn () => 42, ?)',
            true,
        ];
        yield 'invoked nested partial Closure bind with explicit null after the closure' => [
            \Closure::class . '::bind(?, ?)(fn () => 42, ?)(null)',
            false,
        ];
        yield 'invoked nested partial Closure bind with named explicit null after the closure' => [
            \Closure::class . '::bind(?, ?)(fn () => 42, ?)(newThis: null)',
            false,
        ];
        yield 'invoked first-class partial Closure bind with explicit null after the closure' => [
            \Closure::class . '::bind(...)(fn () => 42, ...)(null)',
            false,
        ];
        yield 'invoked partial Closure bind holding the closure with explicit null' => [
            \Closure::class . '::bind(fn () => 42, ?)(null)',
            false,
        ];
        yield 'explicit null piped into partial Closure bind holding the closure' => [
            'null |> ' . \Closure::class . '::bind(fn () => 42, ?)',
            false,
        ];
        yield 'explicit null piped into nested partial Closure bind holding the closure' => [
            'null |> ' . \Closure::class . '::bind(?, ?)(fn () => 42, ?)',
            false,
        ];
        yield 'indirect bindTo is outside direct AST scope' => [
            '$closure = function (): void { foo(); }; $closure->bindTo(new stdClass())',
            false,
        ];
    }

    public function testNullsafeObjectBindingStillCountsTowardEnclosingFunctionComplexity(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            '<?php function bind(): void { (function (): void { foo(); })?->bindTo(new stdClass()); }'
        );
        $anonymousFunctionNode = $analysisNodeCollector->getAnonymousFunctionNodes()[0];
        $functionNode          = $analysisNodeCollector->getFunctionNodes()[0];

        $this->assertTrue($anonymousFunctionNode->requiresObjectBinding);
        $this->assertSame(2, $functionNode->cyclomaticComplexity);
    }

    public function testObjectBindingLookupFindsTheClosureBeforeALaterAnonymousFunctionArgument(): void
    {
        $anonymousFunctionNodes = $this->makeCollector(
            '<?php ' . \Closure::class . '::bind(function (): void { foo(); }, (fn () => new stdClass())());'
        )->getAnonymousFunctionNodes();

        $this->assertCount(2, $anonymousFunctionNodes);
        $this->assertTrue($anonymousFunctionNodes[0]->requiresObjectBinding);
        $this->assertFalse($anonymousFunctionNodes[1]->requiresObjectBinding);
    }

    public function testIgnoresFunctionLikeExitWithoutMatchingEntry(): void
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);

        $analysisNodeCollector->leaveNode(new Closure());

        $this->assertSame([], $analysisNodeCollector->getAnonymousFunctionNodes());
    }

    public function testMethodComplexityStillAggregatesNestedClosureBranches(): void
    {
        $classNode = $this->makeCollector(
            '<?php namespace App\Domain;' . "\n"
            . 'final class Handler { public function handle(): void {'
            . ' $fn = function () { if (true) { return; } }; if (false) { return; } } }'
        )->getClassNodes()[0];

        $this->assertSame(3, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testResetsFunctionLikeStateBetweenFiles(): void
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);
        $parser                = (new ParserFactory())->createForNewestSupportedVersion();
        $nodeTraverser         = new NodeTraverser(new NameResolver(), $analysisNodeCollector);

        $analysisNodeCollector->setCurrentFile(self::BASE_PATH . '/src/Domain/a.php');
        $nodeTraverser->traverse($parser->parse('<?php function a() { $f = fn () => 1; }') ?? []);

        $analysisNodeCollector->setCurrentFile(self::BASE_PATH . '/src/Domain/b.php');
        $nodeTraverser->traverse($parser->parse('<?php function b() {}') ?? []);

        $functionNodes = $analysisNodeCollector->getFunctionNodes();

        $this->assertCount(2, $functionNodes);
        $this->assertSame(self::BASE_PATH . '/src/Domain/a.php', $functionNodes[0]->file);
        $this->assertSame(self::BASE_PATH . '/src/Domain/b.php', $functionNodes[1]->file);
        $this->assertCount(1, $analysisNodeCollector->getAnonymousFunctionNodes());
    }
}
