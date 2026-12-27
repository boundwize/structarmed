<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\ClassLikeAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FileReferenceAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FileSyntaxAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\MethodAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\NamespaceAnalysis;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ClassSignature;
use Boundwize\StructArmed\Analyser\EnumCaseNode;
use Boundwize\StructArmed\LayerResolver\Resolvers\PathLayerResolver;
use PhpParser\Modifiers;
use PhpParser\Node\Const_;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;

use function array_column;
use function array_combine;
use function array_map;
use function function_exists;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function in_array;
use function xdebug_info;

#[CoversClass(AnonymousClassNode::class)]
#[CoversClass(AnalysisNodeCollector::class)]
#[CoversClass(ClassLikeAnalysis::class)]
#[CoversClass(EnumCaseNode::class)]
#[CoversClass(FileReferenceAnalysis::class)]
#[CoversClass(FileSyntaxAnalysis::class)]
#[CoversClass(MethodAnalysis::class)]
#[CoversClass(NamespaceAnalysis::class)]
final class AnalysisNodeCollectorTest extends TestCase
{
    private const BASE_PATH = '/structarmed-test-project';

    public function testCollectsNonCanonicalKeywordConstantSpellings(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

if (TRUE) {
    return \NULL;
}

final class Foo
{
    public function bar(): bool
    {
        return False ?? \tRuE ?? true ?? \null ?? FOO ?? \BAR ?? M_PI ?? \E_ALL;
    }
}
PHP);

        $this->assertSame(
            [[3, 'TRUE'], [4, '\\NULL'], [11, 'False'], [11, '\\tRuE']],
            $analysisNodeCollector->getNonCanonicalKeywordConstants()
        );
    }

    public function testDistinguishesUnqualifiedFromFullyQualifiedKeywordConstantInsideNamespace(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

namespace App;

$a = NULL;
$b = \NULL;
$c = namespace\NULL;
PHP);

        $this->assertSame([[5, 'NULL'], [6, '\\NULL']], $analysisNodeCollector->getNonCanonicalKeywordConstants());
    }

    public function testIgnoresRelativeKeywordConstantSpellingOutsideNamespace(): void
    {
        $analysisNodeCollector = $this->makeCollector('<?php $a = namespace\FALSE;');

        $this->assertSame([], $analysisNodeCollector->getNonCanonicalKeywordConstants());
    }

    public function testResetsKeywordConstantSpellingsPerFile(): void
    {
        $analysisNodeCollector = $this->makeCollector('<?php $a = TRUE;');

        $this->assertSame([[1, 'TRUE']], $analysisNodeCollector->getNonCanonicalKeywordConstants());

        $analysisNodeCollector->setCurrentFile('/fake/path/Bar.php');

        $this->assertSame([], $analysisNodeCollector->getNonCanonicalKeywordConstants());
    }

    public function testCollectsLargeNumericLiteralSpellingsAndValues(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

10000;
10_000;
0xFFFFFF;
1e10;
10000.5;
999;
999.9;
1000;
PHP);

        $this->assertSame(
            [
                [3, '10000', 10000],
                [4, '10_000', 10000],
                [5, '0xFFFFFF', 16777215],
                [6, '1e10', 10000000000.0],
                [7, '10000.5', 10000.5],
                [10, '1000', 1000],
            ],
            $analysisNodeCollector->getLargeNumericLiterals(),
        );

        $analysisNodeCollector->setCurrentFile('/fake/path/Bar.php');

        $this->assertSame([], $analysisNodeCollector->getLargeNumericLiterals());
    }

    public function testCollectsAttributesSpellingEmptyParentheses(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

namespace App;

#[Entity(), \Deprecated ( ), Plain, WithArgument(1), Commented(/* none */)]
final class Foo
{
    public function bar(#[\SensitiveParameter()] string $secret): void
    {
    }
}
PHP);

        $this->assertSame(
            [[5, 'App\\Entity'], [5, 'Deprecated'], [8, 'SensitiveParameter']],
            $analysisNodeCollector->getAttributesWithEmptyParentheses()
        );

        $analysisNodeCollector->setCurrentFile('/fake/path/Bar.php');

        $this->assertSame([], $analysisNodeCollector->getAttributesWithEmptyParentheses());
    }

    public function testSkipsFileAnalysisFactsWhenDisabledButStillCollectsClassDependencies(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

namespace App;

final class Foo
{
    #[\Deprecated()]
    public function bar(): int
    {
        return TRUE ? 10000 : \M_PI + 1.5;
    }
}
PHP, withFileAnalysis: false);

        $this->assertSame([], $analysisNodeCollector->getNonCanonicalKeywordConstants());
        $this->assertSame([], $analysisNodeCollector->getLargeNumericLiterals());
        $this->assertSame([], $analysisNodeCollector->getAttributesWithEmptyParentheses());

        $classNodes = $analysisNodeCollector->getClassNodes();

        $this->assertCount(1, $classNodes);
        $this->assertTrue($classNodes[0]->usesConstant('M_PI'));
    }

    public function testExposesUnconditionallyDeclaredFunctionsOfTheFileTraversedLast(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

namespace App;

function Helper(): void
{
}

if (true) {
    function conditional(): void
    {
    }
}
PHP);

        $this->assertSame(['app\\helper' => true], $analysisNodeCollector->getFileFunctions());

        // The conditional function only exists once its block has run.
        $functionNodes = $analysisNodeCollector->getFunctionNodes();

        $this->assertCount(2, $functionNodes);
        $this->assertFalse($functionNodes[0]->isConditional);
        $this->assertTrue($functionNodes[1]->isConditional);

        $analysisNodeCollector->setCurrentFile('/fake/path/Bar.php');

        $this->assertSame([], $analysisNodeCollector->getFileFunctions());
    }

    private function collect(string $code): ClassNode
    {
        $nodes = $this->collectNodes($code);
        $this->assertNotEmpty($nodes, 'No class nodes collected');

        return $nodes[0];
    }

    /** @return ClassNode[] */
    private function collectNodes(string $code): array
    {
        return $this->makeCollector($code)->getClassNodes();
    }

    /** @return list<AnonymousClassNode> */
    private function collectAnonymousClassNodes(string $code): array
    {
        return $this->makeCollector($code)->getAnonymousClassNodes();
    }

    /** @return list<array{string, string, string, string, int, bool}> */
    private function collectSignatures(string $code): array
    {
        $classNode = $this->makeCollector($code, withSignatures: true)->getClassNodes()[0];

        return array_map(
            static fn (ClassSignature $classSignature): array => [
                $classSignature->type,
                $classSignature->name,
                $classSignature->kind,
                $classSignature->visibility,
                $classSignature->line,
                $classSignature->isPromoted,
            ],
            $classNode->signatures
        );
    }

    private function makeCollector(
        string $code,
        bool $withFileAnalysis = true,
        bool $withSignatures = false,
        bool $withFileReferences = true,
    ): AnalysisNodeCollector {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector(
            $pathLayerResolver,
            $withFileAnalysis,
            $withSignatures,
            $withFileReferences
        );
        $parser                = (new ParserFactory())->createForNewestSupportedVersion();
        $ast                   = $parser->parse($code);

        $analysisNodeCollector->setCurrentFile('/fake/path/Foo.php', $parser->getTokens());

        $nodeTraverser = new NodeTraverser(new NameResolver(), $analysisNodeCollector);
        $nodeTraverser->traverse($ast ?? []);

        return $analysisNodeCollector;
    }

    public function testSkippingFileReferencesLeavesEveryOtherFactUnchanged(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

use App\Contract\Handler;
use ReflectionClass;

use function App\Support\imported;

if (! function_exists('App\\' . 'helper')) {
    function helper(): string
    {
        return strlen('App\Service') . local() . missing() . \trim(' ');
    }
}

function local(): string
{
    exit(status: trim('1'));

    return \App\Util\Text::class . 'App\\' . 'Nested\\' . 'Name';
}

missing();
\strlen('x');
\App\Support\boot();
new \App\Kernel();
new ('App\\' . 'Dynamic');
$handler = 'App\Handler::run';
$runtime = __NAMESPACE__ . '\Runtime' . $handler;
(new ReflectionClass(Handler::class))->newInstance();
(new ReflectionClass('App\Reflected'))->run();

#[\App\Attribute\Top()]
const LIMIT = 1000;

#[\App\Attribute\Marker]
final class Service implements Handler
{
    public const NAME = self::class . 'Suffix';

    #[\App\Attribute\Route()]
    public function run(Handler $next, int $count = 0x1000): ?object
    {
        if (function_exists('App\optional')) {
            return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        }

        $closure = static fn (): string => missing() . imported() . \strtoupper('App\Closure');

        return TRUE ? new static() : new ('App\Model\\' . $closure() . 'Entity');
    }
}
PHP;

        $with    = $this->makeCollector($code, withSignatures: true);
        $without = $this->makeCollector($code, withSignatures: true, withFileReferences: false);

        $facts = static fn (AnalysisNodeCollector $analysisNodeCollector): array => [
            $analysisNodeCollector->getClassNodes(),
            $analysisNodeCollector->getAnonymousClassNodes(),
            $analysisNodeCollector->getFunctionNodes(),
            $analysisNodeCollector->getAnonymousFunctionNodes(),
            $analysisNodeCollector->getFileFunctions(),
            $analysisNodeCollector->getNonCanonicalKeywordConstants(),
            $analysisNodeCollector->getLargeNumericLiterals(),
            $analysisNodeCollector->getAttributesWithEmptyParentheses(),
        ];

        $this->assertEquals($facts($with), $facts($without));

        // The fixture exercises every fact compared above, and every kind of
        // reference the run without them skips.
        $this->assertSame(
            ['?App\strlen', 'App\local', '?App\missing', 'trim'],
            $with->getFunctionNodes()[0]->functionCalls
        );
        $this->assertTrue($with->getFunctionNodes()[0]->isConditional);
        $this->assertSame(['exit'], $with->getFunctionNodes()[1]->languageConstructs);
        $this->assertSame(
            ['?App\function_exists', '?App\missing', 'App\Support\imported', 'strtoupper'],
            $with->getClassNodes()[0]->functionCalls
        );
        $this->assertCount(1, $with->getClassNodes()[0]->signatures);
        $this->assertCount(1, $with->getAnonymousFunctionNodes());
        $this->assertSame(['app\local' => true], $with->getFileFunctions());
        $this->assertSame([[51, 'TRUE']], $with->getNonCanonicalKeywordConstants());
        $this->assertSame([[35, '1000', 1000], [43, '0x1000', 4096]], $with->getLargeNumericLiterals());
        $this->assertSame(
            [[34, 'App\Attribute\Top'], [42, 'App\Attribute\Route']],
            $with->getAttributesWithEmptyParentheses()
        );

        $this->assertSame(
            [
                '?App\function_exists',
                '@App\Service',
                'App\Util\Text',
                '@App\Util\TextApp\Nested\Name',
                '?App\missing',
                '!strlen',
                '@x',
                '!App\Support\boot',
                'App\Kernel',
                '@App\Dynamic',
                'App\Handler',
                '@App\Runtime',
                'ReflectionClass',
                'App\Contract\Handler',
                '@App\Reflected',
                'App\Attribute\Top',
                '@App\ServiceSuffix',
                '@App\Closure',
                '@Entity',
                '!trim',
            ],
            $with->getFileReferences()['/fake/path/Foo.php']
        );
        $this->assertSame(
            [
                'App\Kernel',
                'App\Dynamic',
                'ReflectionClass',
                'App\Contract\Handler',
                'App\Attribute\Top',
                'App\Attribute\Marker',
                'App\Attribute\Route',
                'App\Service',
                'static@App\Service',
            ],
            $with->getFileInstantiations()['/fake/path/Foo.php']
        );

        $this->assertSame([], $without->getFileReferences());
        $this->assertSame([], $without->getFileInstantiations());
    }

    public function testSeparatesResolvedFunctionReferencesFromClassReferences(): void
    {
        $collector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;
            use function Other\Imported;
            use const Other\VALUE;

            \App\Direct();
            Imported(...);
            echo \App\VALUE, VALUE;
            function run(\App\Contract $value): void
            {
                \App\Inside();
                $value instanceof \App\Checked;
                echo \App\Named::class;
                new \App\Created();
            }
            PHP);

        $this->assertSame([
            '/fake/path/Foo.php' => [
                '!App\Direct',
                '!Other\Imported',
                'App\Contract',
                'App\Checked',
                'App\Named',
                'App\Created',
            ],
        ], $collector->getFileReferences());
        $this->assertSame(['App\Inside'], $collector->getFunctionNodes()[0]->functionCalls);
        $this->assertSame('App\Direct', AnalysisNodeCollector::parseFunctionReference('!App\Direct'));
        $this->assertNull(AnalysisNodeCollector::parseFunctionReference('App\Direct'));
    }

    public function testStringReferenceCountsAsBothAClassAndAFunction(): void
    {
        $this->assertSame('App\Shared', AnalysisNodeCollector::parseClassReference('@App\Shared'));
        $this->assertSame('App\Shared', AnalysisNodeCollector::parseFunctionReference('@App\Shared'));
        $this->assertSame('App\Shared', AnalysisNodeCollector::parseClassReference('App\Shared'));
        $this->assertNull(AnalysisNodeCollector::parseClassReference('!App\Shared'));
        $this->assertNull(AnalysisNodeCollector::parseClassReference('?App\Shared'));
    }

    public function testCollectsFileReferencesFromProceduralCode(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'function handle(Contract $contract): void {}' . "\n"
            . 'function check(object $value): bool { return $value instanceof Contract; }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Contract']],
            $analysisNodeCollector->getFileReferences()
        );
    }

    public function testDoesNotCollectFileReferencesFromClassBodies(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Checker { public function check(object $value): bool'
            . ' { return $value instanceof Contract; } }';

        $analysisNodeCollector = $this->makeCollector($code);

        // References inside a named class-like land on its ClassNode
        // dependencies, not in the file-level references.
        $this->assertSame([], $analysisNodeCollector->getFileReferences());
    }

    public function testCollectsClassNameShapedStringValuesAsFileReferences(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Checker { public function check(object $obj): bool {'
            . ' $contract = \'App\\Contract\'; return $obj instanceof $contract; } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['@App\Contract']],
            $analysisNodeCollector->getFileReferences()
        );
    }

    public function testCollectsLeadingBackslashStringValuesAsNormalizedFileReferences(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'interface_exists(\'\\App\\Contract\');';

        $analysisNodeCollector = $this->makeCollector($code);

        // '\App\Contract' is a valid fully-qualified spelling; the stored
        // name drops the leading separator so it matches ClassNode::$className.
        // The top-level call itself is recorded as a fallback marker.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['?App\interface_exists', '@App\Contract']],
            $analysisNodeCollector->getFileReferences()
        );
    }

    public function testCollectsNamespaceMagicConstantConcatenationsAsFileReferences(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;

            final class Mapper
            {
                public function map(array $values): array
                {
                    // the function_exists() probe and the non-name-shaped value are no references
                    if (! function_exists(__NAMESPACE__ . '\probed')) {
                        return [__NAMESPACE__ . '\not a name'];
                    }

                    return array_map(__NAMESPACE__ . '\double', $values);
                }
            }
            PHP);

        $fileReferences = $analysisNodeCollector->getFileReferences()['/fake/path/Foo.php'];

        $this->assertContains('@App\double', $fileReferences);
        $this->assertNotContains('@App\probed', $fileReferences);
        $this->assertNotContains('@App\not a name', $fileReferences);
    }

    public function testDoesNotCollectNamespaceMagicConstantConcatenationFragmentAsGlobalReference(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;

            final class Mapper
            {
                public function map(array $values): array
                {
                    if (! function_exists(__NAMESPACE__ . '\probed')) {
                        return [];
                    }

                    array_map('\standalone', $values);

                    return array_map(__NAMESPACE__ . '\double', $values);
                }
            }
            PHP);

        // The '\name' fragment of the concatenation is not the global name:
        // only the namespaced name is referenced, and a probe references none.
        // A standalone '\name' string still references the global name. The
        // in-method calls themselves stay with their scope.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    '@standalone',
                    '@App\double',
                ],
            ],
            $analysisNodeCollector->getFileReferences()
        );
    }

    public function testCollectsNamespaceMagicConstantConcatenationInGlobalNamespace(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App {
            }

            namespace {
                array_map(__NAMESPACE__ . '\double', []);
            }
            PHP);

        $fileReferences = $analysisNodeCollector->getFileReferences()['/fake/path/Foo.php'];

        $this->assertContains('@double', $fileReferences);
        $this->assertNotContains('@App\double', $fileReferences);
    }

    public function testCollectsClassOfStaticCallableStringsAsFileReferences(): void
    {
        $code = <<<'PHP'
            <?php

            call_user_func('App\Handler::run');
            $callback = '\App\Other::run';
            $invalid  = 'not-a-class::run';
            $nested   = 'App\Nested::Handler::run';
            $noMethod = 'App\NoMethod::';
            $digits   = 'App\Digits::123';
            $dashed   = 'App\Dashed::a-b';

            PHP;

        $analysisNodeCollector = $this->makeCollector($code);

        // Only the class part is a reference: the method name is neither a
        // class nor a function, and calling it statically instantiates nothing.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['!call_user_func', 'App\Handler', 'App\Other']],
            $analysisNodeCollector->getFileReferences()
        );
        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testCollectsClassOfNamespaceMagicConstantStaticCallableConcatenations(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;

            call_user_func(__NAMESPACE__ . '\Handler::run');
            $nested   = __NAMESPACE__ . '\Nested::Other::run';
            $noMethod = __NAMESPACE__ . '\NoMethod::';
            $digits   = __NAMESPACE__ . '\Digits::123';
            $invalid  = __NAMESPACE__ . '\not-a-class::run';
            $plain    = __NAMESPACE__ . '\Plain';

            if (! function_exists(__NAMESPACE__ . '\Probed::run')) {
                return;
            }
            PHP);

        // As with the literal 'App\Handler::run', only the class part is a
        // reference; an invalid method part references nothing, and the plain
        // class-name concatenation carries one marker for both uses.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    '?App\call_user_func',
                    'App\Handler',
                    '@App\Plain',
                    '?App\function_exists',
                ],
            ],
            $analysisNodeCollector->getFileReferences()
        );
        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testCollectsClassOfNamespaceMagicConstantStaticCallableInGlobalNamespace(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            call_user_func(__NAMESPACE__ . '\Handler::run');
            $digits = __NAMESPACE__ . '\Digits::123';
            PHP);

        // The leading separator left by the empty namespace is stripped.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['!call_user_func', 'Handler']],
            $analysisNodeCollector->getFileReferences()
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function concatenationFileReferenceProvider(): iterable
    {
        // A static concatenation is the name its complete value spells.
        yield 'two fragments' => [
            <<<'PHP'
                <?php

                $name = 'App\\' . 'Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'three fragments' => [
            <<<'PHP'
                <?php

                $name = 'App' . '\\' . 'Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'fragment with leading separator' => [
            <<<'PHP'
                <?php

                $name = 'App' . '\Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'trailing empty string' => [
            <<<'PHP'
                <?php

                $name = 'App\Service' . '';
                PHP,
            ['@App\Service'],
        ];

        yield 'leading empty string' => [
            <<<'PHP'
                <?php

                $name = '' . 'App\Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'nested right operand' => [
            <<<'PHP'
                <?php

                $name = 'App' . ('\\' . 'Service');
                PHP,
            ['@App\Service'],
        ];

        yield 'leading separator fragment' => [
            <<<'PHP'
                <?php

                $name = '\\' . 'App\\' . 'Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'leading separator fragment before namespace constant' => [
            <<<'PHP'
                <?php
                namespace App;

                $name = '\\' . __NAMESPACE__ . '\\' . 'Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'namespace constant' => [
            <<<'PHP'
                <?php
                namespace App;

                $name = __NAMESPACE__ . '\Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'namespace constant and fragments' => [
            <<<'PHP'
                <?php
                namespace App;

                $name = __NAMESPACE__ . '\\' . 'Service';
                PHP,
            ['@App\Service'],
        ];

        yield 'standalone string next to a concatenation' => [
            <<<'PHP'
                <?php

                $names = ['Lone\Standalone', 'App\\' . 'Service'];
                PHP,
            ['@Lone\Standalone', '@App\Service'],
        ];

        // A value that is no name is no reference, and neither are its fragments.
        yield 'not a name' => [
            <<<'PHP'
                <?php

                $message = 'Hello ' . 'World';
                PHP,
            [],
        ];

        // A static callable references its class only.
        yield 'static callable fragment' => [
            <<<'PHP'
                <?php

                $callable = 'App\\' . 'Handler::run';
                PHP,
            ['App\Handler'],
        ];

        yield 'static callable after leading separator fragment' => [
            <<<'PHP'
                <?php

                $callable = '\\' . 'App\\' . 'Handler::run';
                PHP,
            ['App\Handler'],
        ];

        yield 'static callable method fragment' => [
            <<<'PHP'
                <?php

                $callable = 'App' . '\Handler' . '::run';
                PHP,
            ['App\Handler'],
        ];

        // The name probed by function_exists() is no reference at any nesting
        // level; the top-level call itself is recorded as a fallback marker.
        yield 'probe of two fragments' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists('App\\' . 'helper');
                PHP,
            ['?App\function_exists'],
        ];

        yield 'probe of fragment with leading separator' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists('App' . '\helper');
                PHP,
            ['?App\function_exists'],
        ];

        yield 'probe of nested namespace constant' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(__NAMESPACE__ . '\helper' . '');
                PHP,
            ['?App\function_exists'],
        ];

        yield 'probe of namespace constant and fragments' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(__NAMESPACE__ . '\\' . 'helper');
                PHP,
            ['?App\function_exists'],
        ];

        yield 'probe after leading separator fragment' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists('\\' . 'App\\' . 'helper');
                PHP,
            ['?App\function_exists'],
        ];

        yield 'probe of runtime prefix' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists($prefix . 'helper');
                PHP,
            ['?App\function_exists'],
        ];

        yield 'probe of runtime suffix' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(__NAMESPACE__ . '\helper' . $suffix);
                PHP,
            ['?App\function_exists'],
        ];

        // A constant expression the evaluator supports is part of the value. The
        // class it names is a reference of its own.
        yield 'imported class name' => [
            <<<'PHP'
                <?php
                namespace App;

                use Other\SomeClass;

                $name = SomeClass::class . 'Suffix';
                PHP,
            ['Other\SomeClass', '@Other\SomeClassSuffix'],
        ];

        yield 'class name static callable' => [
            <<<'PHP'
                <?php
                namespace App;

                use Other\SomeClass;

                $callable = SomeClass::class . '::run';
                PHP,
            ['Other\SomeClass'],
        ];

        yield 'self class name' => [
            <<<'PHP'
                <?php
                namespace App;

                final class Factory
                {
                    public function proxy(): string
                    {
                        return self::class . 'Proxy';
                    }
                }
                PHP,
            ['@App\FactoryProxy'],
        ];

        // A runtime value leaves the concatenation unresolved: its literal
        // fragments, and the nested concatenations that did resolve, are
        // collected on their own.
        yield 'runtime prefix' => [
            <<<'PHP'
                <?php

                $name = $prefix . 'Service';
                PHP,
            ['@Service'],
        ];

        yield 'runtime suffix' => [
            <<<'PHP'
                <?php

                $name = 'App\\' . $className;
                PHP,
            [],
        ];

        yield 'class constant prefix' => [
            <<<'PHP'
                <?php

                $name = App::PREFIX . 'Service';
                PHP,
            ['App', '@Service'],
        ];

        yield 'non-string constant operand' => [
            <<<'PHP'
                <?php

                $name = 'App\Version' . 1;
                PHP,
            ['@App\Version'],
        ];

        yield 'resolved fragments before runtime suffix' => [
            <<<'PHP'
                <?php

                $name = 'App\\' . 'Service' . $suffix;
                PHP,
            ['@App\Service'],
        ];

        yield 'resolved namespace constant before runtime suffix' => [
            <<<'PHP'
                <?php
                namespace App;

                $name = __NAMESPACE__ . '\Service' . $suffix;
                PHP,
            ['@App\Service'],
        ];
    }

    /**
     * @param list<string> $expectedFileReferences
     */
    #[DataProvider('concatenationFileReferenceProvider')]
    public function testCollectsConcatenationValueAsFileReference(string $code, array $expectedFileReferences): void
    {
        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            $expectedFileReferences,
            $analysisNodeCollector->getFileReferences()['/fake/path/Foo.php'] ?? []
        );
    }

    public function testCollectsLeadingBackslashStringInstantiationsNormalized(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Factory { public function make(): object { return new (\'\\App\\Service\')(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Service']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testResolvesConcatenatedConstantClassExpressionAsInstantiation(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Factory { public function make(): object { return new (\'App\\Service\' . 1)(); } }' . "\n"
            . 'final class Other { public function make(): object { return new (1 + 1)(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        // 'App\Service1' is a class-shaped string; `1 + 1` is not a constant
        // class expression the collector evaluates at all.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Service1']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testDoesNotCollectFunctionExistsNameAsFileReference(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            namespace App;

            if (! function_exists('App\top_level_helper')) {
                function top_level_helper(): void {}
            }

            function guarded(): void
            {
                if (! function_exists('App\nested_helper')) {
                    function nested_helper(): void {}
                }

                function_exists();
                is_callable('App\kept_helper');
            }
            PHP);

        // The function_exists() argument probes for a function, it does not
        // use it; other function-name strings stay references. The top-level
        // guard call itself is recorded as a fallback marker; the in-function
        // calls stay with their scope.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    '?App\function_exists',
                    '@App\kept_helper',
                ],
            ],
            $analysisNodeCollector->getFileReferences()
        );
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function partialFunctionApplicationProvider(): iterable
    {
        yield 'ordinary function call' => [
            <<<'PHP'
                <?php
                namespace App;

                foo('App\Value');
                PHP,
            ['?App\foo', '@App\Value'],
            [],
        ];

        // A placeholder is no argument: the callable stays referenced, and
        // there is no value to inspect.
        yield 'first-class callable' => [
            <<<'PHP'
                <?php
                namespace App;

                foo(...);
                PHP,
            ['?App\foo'],
            [],
        ];

        yield 'placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                foo(?);
                PHP,
            ['?App\foo'],
            [],
        ];

        yield 'named placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                foo(first: ?);
                PHP,
            ['?App\foo'],
            [],
        ];

        // The arguments bound next to a placeholder are still collected.
        yield 'mixed arguments' => [
            <<<'PHP'
                <?php
                namespace App;

                foo('App\Value', ?, 123);
                PHP,
            ['?App\foo', '@App\Value'],
            [],
        ];

        yield 'named argument next to named placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                foo(first: ?, second: 'App\Value');
                PHP,
            ['?App\foo', '@App\Value'],
            [],
        ];

        yield 'bound argument before variadic placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                foo('App\Value', ...);
                PHP,
            ['?App\foo', '@App\Value'],
            [],
        ];

        yield 'bound object' => [
            <<<'PHP'
                <?php
                namespace App;

                foo(new Service(), ?);
                PHP,
            ['?App\foo', 'App\Service'],
            ['App\Service'],
        ];

        yield 'static method' => [
            <<<'PHP'
                <?php
                namespace App;

                Service::create(?);
                PHP,
            ['App\Service'],
            [],
        ];

        yield 'instance method' => [
            <<<'PHP'
                <?php
                namespace App;

                $service->run(?, 'App\Value');
                PHP,
            ['@App\Value'],
            [],
        ];

        yield 'function_exists() placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(?);
                PHP,
            ['?App\function_exists'],
            [],
        ];

        yield 'function_exists() named placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(function: ?);
                PHP,
            ['?App\function_exists'],
            [],
        ];

        // The closure a partial application creates still only probes for
        // the name it binds, so that name is no reference.
        yield 'function_exists() bound name' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists('App\helper', ...);
                PHP,
            ['?App\function_exists'],
            [],
        ];

        yield 'function_exists() bound named argument' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(function: __NAMESPACE__ . '\helper', ...);
                PHP,
            ['?App\function_exists'],
            [],
        ];

        // Invoking or piping into function_exists() with its name left open
        // still only probes for that name.
        yield 'function_exists() placeholder invoked' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists(?)('App\helper');
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() named placeholder invoked' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists(function: ?)(function: 'App\helper');
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() first-class callable invoked' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists(...)('App\helper');
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() placeholder invoked with concatenation' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists(?)('App\hel' . 'per');
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() placeholder piped' => [
            <<<'PHP'
                <?php
                namespace App;

                'App\helper' |> \function_exists(?);
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() first-class callable piped' => [
            <<<'PHP'
                <?php
                namespace App;

                'App\helper' |> \function_exists(...);
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() placeholder piped concatenation' => [
            <<<'PHP'
                <?php
                namespace App;

                (__NAMESPACE__ . '\helper') |> \function_exists(?);
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'renamed function_exists() import invoked and piped' => [
            <<<'PHP'
                <?php
                namespace App;

                use function function_exists as has;

                has(?)('App\helper');
                'App\helper' |> has(...);
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'unqualified function_exists() invoked and piped in the global namespace' => [
            <<<'PHP'
                <?php

                function_exists(?)('App\helper');
                'App\helper' |> function_exists(...);
                PHP,
            ['!function_exists'],
            [],
        ];

        // A namespaced function_exists() may call the name it is given, and
        // whether one exists is only known once every function is collected.
        yield 'unqualified function_exists() invoked and piped in a namespace' => [
            <<<'PHP'
                <?php
                namespace App;

                function_exists(?)('App\helper');
                'App\helper' |> function_exists(...);
                PHP,
            ['?App\function_exists', '@App\helper'],
            [],
        ];

        yield 'shadowing namespaced function_exists() invoked' => [
            <<<'PHP'
                <?php
                namespace App;

                function function_exists(string $name): void
                {
                    $name();
                }

                function_exists(?)('App\helper');
                PHP,
            ['?App\function_exists', '@App\helper'],
            [],
        ];

        yield 'imported function_exists() invoked and piped' => [
            <<<'PHP'
                <?php
                namespace App;

                use function function_exists;

                function_exists(?)('App\helper');
                'App\helper' |> function_exists(...);
                PHP,
            ['!function_exists'],
            [],
        ];

        yield 'function_exists() invoked and piped inside a class method' => [
            <<<'PHP'
                <?php
                namespace App;

                final class Caller
                {
                    public function run(): void
                    {
                        \function_exists(?)('App\helper');
                        'App\helper' |> \function_exists(...);
                    }
                }
                PHP,
            [],
            [],
        ];

        yield 'function_exists() invoked and piped inside a function' => [
            <<<'PHP'
                <?php
                namespace App;

                function run(): void
                {
                    \function_exists(...)('App\helper');
                    (__NAMESPACE__ . '\helper') |> \function_exists(?);
                }
                PHP,
            [],
            [],
        ];

        // Any other callee leaves the name a reference.
        yield 'other function placeholder invoked' => [
            <<<'PHP'
                <?php
                namespace App;

                \is_callable(?)('App\helper');
                PHP,
            ['!is_callable', '@App\helper'],
            [],
        ];

        yield 'other function placeholder piped' => [
            <<<'PHP'
                <?php
                namespace App;

                'App\helper' |> \is_callable(?);
                PHP,
            ['@App\helper', '!is_callable'],
            [],
        ];

        yield 'namespaced function_exists() invoked and piped' => [
            <<<'PHP'
                <?php
                namespace App;

                \Other\function_exists(?)('App\helper');
                'App\helper' |> \Other\function_exists(...);
                PHP,
            ['!Other\function_exists', '@App\helper'],
            [],
        ];

        yield 'relative function_exists() invoked and piped' => [
            <<<'PHP'
                <?php
                namespace App;

                namespace\function_exists(?)('App\helper');
                'App\helper' |> namespace\function_exists(...);
                PHP,
            ['!App\function_exists', '@App\helper'],
            [],
        ];

        yield 'unrelated function aliased as function_exists' => [
            <<<'PHP'
                <?php
                namespace App;

                use function Other\helper as function_exists;

                function_exists(?)('App\helper');
                'App\helper' |> function_exists(...);
                PHP,
            ['!Other\helper', '@App\helper'],
            [],
        ];

        yield 'unrelated group-imported function_exists()' => [
            <<<'PHP'
                <?php
                namespace App;

                use function Other\{function_exists};

                function_exists(?)('App\helper');
                'App\helper' |> function_exists(...);
                PHP,
            ['!Other\function_exists', '@App\helper'],
            [],
        ];

        // The name is already bound, so the invoked or piped value is not it.
        yield 'function_exists() with its name bound invoked and piped' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists('App\bound', ?)('App\helper');
                'App\helper' |> \function_exists('App\bound', ...);
                PHP,
            ['!function_exists', '@App\helper'],
            [],
        ];

        yield 'function_exists() result invoked' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists()('App\helper');
                PHP,
            ['!function_exists', '@App\helper'],
            [],
        ];

        yield 'non-call pipe target' => [
            <<<'PHP'
                <?php
                namespace App;

                'App\helper' |> $callback;
                PHP,
            ['@App\helper'],
            [],
        ];

        yield 'bound string argument piped' => [
            <<<'PHP'
                <?php
                namespace App;

                'App\helper' |> foo('App\Value', ?);
                PHP,
            ['@App\helper', '?App\foo', '@App\Value'],
            [],
        ];

        // A probe does not hide a reference to the same name elsewhere.
        yield 'probed name referenced elsewhere' => [
            <<<'PHP'
                <?php
                namespace App;

                \function_exists(?)('App\helper');
                'App\helper' |> \function_exists(...);
                foo('App\helper');
                PHP,
            ['!function_exists', '?App\foo', '@App\helper'],
            [],
        ];

        yield 'define() placeholder' => [
            <<<'PHP'
                <?php
                namespace App;

                define('KEY', ?);
                PHP,
            ['?App\define', '@KEY'],
            [],
        ];
    }

    /**
     * @param list<string> $expectedFileReferences
     * @param list<string> $expectedFileInstantiations
     */
    #[DataProvider('partialFunctionApplicationProvider')]
    public function testCollectsBoundArgumentsOfPartialFunctionApplication(
        string $code,
        array $expectedFileReferences,
        array $expectedFileInstantiations,
    ): void {
        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            $expectedFileReferences,
            $analysisNodeCollector->getFileReferences()['/fake/path/Foo.php'] ?? []
        );
        $this->assertSame(
            $expectedFileInstantiations,
            $analysisNodeCollector->getFileInstantiations()['/fake/path/Foo.php'] ?? []
        );
    }

    public function testOpenFunctionExistsCheckCollectsNoFileReferencesWhenTheyAreSkipped(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            namespace App;

            final class Caller
            {
                public function run(): void
                {
                    \function_exists(?)('App\helper');
                    'App\helper' |> \function_exists(...);
                    'App\helper' |> \is_callable(?);
                }
            }
            PHP, withFileReferences: false);

        $this->assertSame([], $analysisNodeCollector->getFileReferences());
        $this->assertSame(
            ['function_exists', 'is_callable'],
            $analysisNodeCollector->getClassNodes()[0]->functionCalls
        );
    }

    public function testRecordsPartialFunctionApplicationAsFunctionCallOfItsScope(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            namespace App;

            final class Caller
            {
                public function run(): void
                {
                    helper(?);
                    \Other\qualified('value', ?, 1234);
                    \strlen(string: ?);
                }
            }
            PHP);

        // A partially applied function is referenced like a called one, so a
        // rule on function calls still sees it; the bound arguments stay
        // analysable.
        $this->assertSame(
            ['?App\helper', 'Other\qualified', 'strlen'],
            $analysisNodeCollector->getClassNodes()[0]->functionCalls
        );
        $this->assertSame([[10, '1234', 1234]], $analysisNodeCollector->getLargeNumericLiterals());
    }

    public function testCollectsTopLevelUnqualifiedFunctionCallAsFallbackMarker(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            namespace App;

            helper();
            PHP);

        // PHP calls the namespaced function when it exists and the global one
        // otherwise, which is only known once every function is collected.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['?App\helper']],
            $analysisNodeCollector->getFileReferences()
        );
    }

    public function testCollectsScopedUnqualifiedFunctionCallAsFallbackMarker(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            namespace App;

            function local_helper(): void {}

            final class Caller
            {
                public function run(): void
                {
                    local_helper();
                    helper();
                    \Other\qualified();
                }
            }

            final class GlobalCaller
            {
                public function run(): void
                {
                    \helper();
                    \strlen('');
                }
            }
            PHP);

        // helper() is not declared in this file, so it is a fallback marker
        // on the call itself, not a file reference, until every function is
        // known; the same-file and fully-qualified calls resolve exactly. The
        // marker stands for this file's helper() calls, so the fully-qualified
        // \helper() is also referenced by name.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['!helper']],
            $analysisNodeCollector->getFileReferences()
        );
        $this->assertSame(
            ['App\local_helper', '?App\helper', 'Other\qualified'],
            $analysisNodeCollector->getClassNodes()[0]->functionCalls
        );
    }

    public function testNonClassDependenciesPreserveOrderAndExcludeClassNamesIgnoringCase(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
            <?php

            final class Caller
            {
                public function run(): void
                {
                    \Vendor\helper();
                    \Vendor\SHARED();
                    new \Vendor\Shared();
                    echo \Vendor\VALUE;
                    \Vendor\HELPER();
                    \Vendor\helper();
                }
            }
            PHP);

        $this->assertSame(
            ['Vendor\helper', 'Vendor\VALUE', 'Vendor\HELPER'],
            $nodes[0]->nonClassDependencies,
        );
    }

    public function testRepeatedFunctionCallsKeepTheirNamespaceAndSpelling(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
            <?php

            namespace App {
                function helper(): void {}

                final class LocalCaller
                {
                    public function run(): void
                    {
                        helper();
                        helper();
                        HELPER();
                        \helper();
                    }
                }
            }

            namespace Other {
                final class ExternalCaller
                {
                    public function run(): void
                    {
                        helper();
                        helper();
                        HELPER();
                        \helper();
                    }
                }
            }
            PHP);

        $this->assertSame(['App\helper', 'App\HELPER', 'helper'], $nodes[0]->functionCalls);
        $this->assertSame(['?Other\helper', '?Other\HELPER', 'helper'], $nodes[1]->functionCalls);
    }

    public function testIsReleasedWithoutTheCycleCollector(): void
    {
        // Xdebug's develop mode keeps the stack frames of the last thrown
        // exceptions, and with them the collector an evaluation failure ran in.
        if (function_exists('xdebug_info') && in_array('develop', (array) xdebug_info('mode'), true)) {
            $this->markTestSkipped('Xdebug develop mode retains the collector.');
        }

        $isGcEnabled = gc_enabled();
        gc_disable();

        try {
            // The enum evaluates a constant of its own and a class name, so
            // both the enum evaluator and the collector's own one have run.
            $analysisNodeCollector = $this->makeCollector(<<<'PHP'
<?php

namespace Acme;

enum Suit: string
{
    private const PREFIX = self::class . ':';

    case Hearts = self::PREFIX . 'hearts';
}

enum Rank: string
{
    case Ace = Suit::class;
}
PHP);

            $weakReference = WeakReference::create($analysisNodeCollector);
            unset($analysisNodeCollector);

            $this->assertNull($weakReference->get());
        } finally {
            if ($isGcEnabled) {
                gc_enable();
            }
        }
    }

    public function testFunctionCallResolutionDoesNotLeakBetweenFiles(): void
    {
        $analysisNodeCollector = new AnalysisNodeCollector(new PathLayerResolver([], self::BASE_PATH));
        $parser                = (new ParserFactory())->createForNewestSupportedVersion();
        $nodeTraverser         = new NodeTraverser(new NameResolver(), $analysisNodeCollector);

        // A local declaration resolves directly; the following files need
        // their own fallback markers and global references for the same call.
        foreach (['function helper(): void {}', '', ''] as $index => $declaration) {
            $ast = $parser->parse('<?php namespace App; ' . $declaration . <<<'PHP'
                final class Caller
                {
                    public function run(): void
                    {
                        helper();
                        helper();
                        \helper();
                    }
                }
                PHP);

            $analysisNodeCollector->setCurrentFile('/fake/path/Caller' . $index . '.php', $parser->getTokens());
            $nodeTraverser->traverse($ast ?? []);
        }

        $nodes = $analysisNodeCollector->getClassNodes();

        $this->assertSame(['App\helper', 'helper'], $nodes[0]->functionCalls);
        $this->assertSame(['?App\helper', 'helper'], $nodes[1]->functionCalls);
        $this->assertSame(['?App\helper', 'helper'], $nodes[2]->functionCalls);
        $this->assertSame([
            '/fake/path/Caller1.php' => ['!helper'],
            '/fake/path/Caller2.php' => ['!helper'],
        ], $analysisNodeCollector->getFileReferences());
    }

    public function testDoesNotCollectNonClassNameShapedStringValues(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Greeter { public function greet(): string {'
            . ' $mode = true ? \'foo-bar\' : \'hello world\'; return $mode . \'123abc\' . \'\'; } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame([], $analysisNodeCollector->getFileReferences());
    }

    public function testDoesNotCollectClassNameShapedStringValuesWithTrailingNewline(): void
    {
        $code = <<<'PHP'
            <?php

            $contract = "App\\Contract\n";
            $callback = "App\\Handler\n::run";
            $method   = "App\\Method::run\n";

            PHP;

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame([], $analysisNodeCollector->getFileReferences());
    }

    public function testCollectsInstantiations(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Factory { public function make(): object { return new Service(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Service']],
            $analysisNodeCollector->getFileInstantiations()
        );
        $this->assertSame([], $analysisNodeCollector->getFileReferences());
    }

    public function testCollectsAttributesAsInstantiations(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use App\Attribute\Route;

#[Tag]
final class HomeController
{
    #[Route('/home'), \Vendor\Cached]
    public function home(#[Inject] object $service): void
    {
    }
}
PHP;

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Tag', 'App\Attribute\Route', 'Vendor\Cached', 'App\Inject']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testResolvesSelfStaticAndParentInstantiations(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'class Repository extends BaseRepository {' . "\n"
            . '    public function one(): self { return new self(); }' . "\n"
            . '    public function two(): static { return new static(); }' . "\n"
            . '    public function three(): BaseRepository { return new parent(); }' . "\n"
            . '}';

        $analysisNodeCollector = $this->makeCollector($code);

        // `static` is late-bound, so it is recorded as a marker the analyser
        // resolves to Repository and its descendants.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    'App\Repository',
                    AnalysisNodeCollector::deferredInstantiationMarker('static', 'App\Repository'),
                    'App\BaseRepository',
                ],
            ],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testDeferredInstantiationMarkerRoundTrips(): void
    {
        foreach (['self', 'static', 'parent'] as $keyword) {
            $marker = AnalysisNodeCollector::deferredInstantiationMarker($keyword, 'App\\Factory');

            $this->assertSame(
                [$keyword, 'App\\Factory'],
                AnalysisNodeCollector::parseDeferredInstantiationMarker($marker)
            );
        }

        $this->assertNull(AnalysisNodeCollector::parseDeferredInstantiationMarker('App\\Factory'));
        $this->assertNull(AnalysisNodeCollector::parseDeferredInstantiationMarker('other@App\\Factory'));
    }

    public function testParsesFunctionFallbackMarker(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php

            namespace App;

            helper();
            PHP);

        [$marker] = $analysisNodeCollector->getFileReferences()['/fake/path/Foo.php'];

        // The collected marker carries the namespaced name; a plain reference
        // is not a marker.
        $this->assertSame('App\helper', AnalysisNodeCollector::parseFunctionFallbackMarker($marker));
        $this->assertNull(AnalysisNodeCollector::parseFunctionFallbackMarker('App\helper'));
    }

    public function testDoesNotRecordStringWithMarkerSeparatorAsInstantiation(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'class Host { public function make(): object { return new (\'other@App\\Host\')(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        // `@` never occurs in a class name, and only self/static/parent form
        // a marker: anything else records nothing.
        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testRecordsTraitSelfStaticAndParentInstantiationsAsMarkers(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'trait Factory {' . "\n"
            . '    public static function createParent(): object { return new parent(); }' . "\n"
            . '    public static function viaClassConstant(): object { return new (parent::class)(); }' . "\n"
            . '    public static function createSelf(): object { return new self(); }' . "\n"
            . '    public static function createStatic(): object { return new static(); }' . "\n"
            . '    public static function selfViaClassConstant(): object { return new (self::class)(); }' . "\n"
            . '    public static function staticViaClassConstant(): object { return new (static::class)(); }' . "\n"
            . '}';

        $analysisNodeCollector = $this->makeCollector($code);

        // A trait is never instantiated itself: each marker is resolved by the
        // analyser against every class using the trait. `new (X::class)()`
        // yields the same marker as `new X()`, deduplicated per file.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    AnalysisNodeCollector::deferredInstantiationMarker('parent', 'App\Factory'),
                    AnalysisNodeCollector::deferredInstantiationMarker('self', 'App\Factory'),
                    AnalysisNodeCollector::deferredInstantiationMarker('static', 'App\Factory'),
                ],
            ],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testRecordsClassSelfAsNameAndStaticAsMarker(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'class Model extends Base {' . "\n"
            . '    public static function createSelf(): object { return new self(); }' . "\n"
            . '    public static function staticViaClassConstant(): object { return new (static::class)(); }' . "\n"
            . '    public static function createParent(): object { return new parent(); }' . "\n"
            . '}';

        $analysisNodeCollector = $this->makeCollector($code);

        // `self` and `parent` are lexically bound; `static` is late-bound, so
        // its marker lets the analyser include the descendants of Model.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    'App\Model',
                    AnalysisNodeCollector::deferredInstantiationMarker('static', 'App\Model'),
                    'App\Base',
                ],
            ],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testResolvesParentInsideAnonymousClassAgainstTheAnonymousClass(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'trait Factory {' . "\n"
            . '    public static function create(): object {' . "\n"
            . '        return new class extends Base {' . "\n"
            . '            public static function createParent(): object { return new parent(); }' . "\n"
            . '            public static function createSelf(): object { return new self(); }' . "\n"
            . '            public static function createStatic(): object { return new static(); }' . "\n"
            . '        };' . "\n"
            . '    }' . "\n"
            . '    public static function createOwnParent(): object { return new parent(); }' . "\n"
            . '}' . "\n"
            . 'class Host extends Other {' . "\n"
            . '    public function make(): object {' . "\n"
            . '        return new class { public function p(): object { return new parent(); } };' . "\n"
            . '    }' . "\n"
            . '    public function own(): object { return new parent(); }' . "\n"
            . '}';

        $analysisNodeCollector = $this->makeCollector($code);

        // `parent` belongs to the innermost class-like: the anonymous class,
        // not the enclosing trait or class. An anonymous class without a
        // parent (and `self`/`static` inside one) resolves to nothing.
        $this->assertSame(
            [
                '/fake/path/Foo.php' => [
                    'App\Base',
                    AnalysisNodeCollector::deferredInstantiationMarker('parent', 'App\Factory'),
                    'App\Other',
                ],
            ],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testDoesNotRecordParentAccessWithoutNewAsInstantiation(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'trait Factory {' . "\n"
            . '    public function call(): mixed { return parent::build(); }' . "\n"
            . '    public function constant(): mixed { return parent::NAME; }' . "\n"
            . '    public function name(): string { return parent::class; }' . "\n"
            . '    public function property(): mixed { return parent::$shared; }' . "\n"
            . '}' . "\n"
            . 'class Host extends Base { use Factory; public function __construct() { parent::__construct(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        // Only `new` instantiates: static calls, constants, ::class, and
        // static properties on parent never mark it (or a trait marker).
        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testResolvesConstantClassExpressionInstantiations(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Maker {' . "\n"
            . '    public function fromClassConstant(): object { return new (Base::class)(); }' . "\n"
            . '    public function fromString(): object { return new (\'App\\StringBase\')(); }' . "\n"
            . '    public function fromConcat(): object { return new (\'App\\\\\' . \'Joined\')(); }' . "\n"
            . '    public function fromNamespace(): object { return new (__NAMESPACE__ . \'\Spaced\')(); }' . "\n"
            . '}';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Base', 'App\StringBase', 'App\Joined', 'App\Spaced']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testResolvesSelfClassConstantInstantiation(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'class Registry { public function fresh(): object { return new (self::class)(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Registry']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testIgnoresRuntimeFedDynamicInstantiations(): void
    {
        // The class name flows in from a call site or property the collector
        // cannot see — part of the documented scanned-code boundary.
        $code = '<?php namespace App;' . "\n"
            . 'function make(string $class): object { return new $class(); }' . "\n"
            . 'final class Holder { public function __construct(private string $class) {}'
            . ' public function make(): object { return new ($this->class)(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testResolvesChainedReflectionConstruction(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Booter { public function boot(): object {'
            . ' return (new \ReflectionClass(Base::class))->newInstance(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        // ReflectionClass itself is instantiated, and so is the class it
        // reflects.
        $this->assertSame(
            ['/fake/path/Foo.php' => ['ReflectionClass', 'App\Base']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testResolvesNullsafeChainedReflectionConstruction(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Booter { public function boot(): ?object {'
            . ' return (new \\ReflectionClass(\'App\\Child\'))?->newInstanceWithoutConstructor(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['ReflectionClass', 'App\Child']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testIgnoresReflectionConstructionWithUnresolvableTarget(): void
    {
        // Runtime-named targets and variable-held reflections stay within the
        // documented scanned-code boundary — nothing is recorded for them.
        $code = '<?php namespace App;' . "\n"
            . 'final class Booter { public function boot(\\ReflectionClass $r, string $name): object {'
            . ' $other = new \\ReflectionClass($name); return $r->newInstance() ?? $other->newInstance(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['ReflectionClass']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testIgnoresNonReflectionChainedConstructionCalls(): void
    {
        // A newInstance() chained on something that is not a resolvable
        // ReflectionClass records nothing for the chain — only the receiver's
        // own `new` counts where resolvable.
        $code = '<?php namespace App;' . "\n"
            . 'final class Booter { public function boot(object $x): mixed {'
            . ' $a = (new Container())->newInstance(); $b = (new ($x::class))->newInstance();'
            . ' $c = (new \\ReflectionClass())->newInstance(); return $a ?? $b ?? $c; } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\Container', 'ReflectionClass']],
            $analysisNodeCollector->getFileInstantiations()
        );
    }

    public function testIgnoresOrdinaryMethodCalls(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Caller { public function run(object $service): mixed {'
            . ' return $service->handle(); } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testIgnoresUnresolvableClassNameExpressions(): void
    {
        // Runtime-dependent class expressions and non-class-shaped strings
        // resolve to nothing — no instantiation is recorded.
        $code = '<?php namespace App;' . "\n"
            . 'final class Maker { public function make(string $suffix, object $obj): object {'
            . ' $a = new (\'App\\\\\' . $suffix)(); $b = new ($obj::class)();'
            . ' $c = new (\'not a class name!\')(); return $a ?? $b ?? $c; } }';

        $analysisNodeCollector = $this->makeCollector($code);

        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testDoesNotCollectAnonymousInstantiations(): void
    {
        $code = '<?php namespace App;' . "\n"
            . 'final class Maker { public function make(): object { return new class {}; } }';

        $analysisNodeCollector = $this->makeCollector($code);

        // Anonymous classes are tracked as AnonymousClassNodes, and their
        // known declaration does not make any named class instantiable.
        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testIgnoresRelativeInstantiationOutsideClassScope(): void
    {
        // `new self` outside a class parses but cannot be resolved to a name;
        // PHP itself rejects it at runtime.
        $analysisNodeCollector = $this->makeCollector('<?php namespace App; new self();');

        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testCollectsFinalClass(): void
    {
        $classNode = $this->collect('<?php final class Foo {}');

        $this->assertTrue($classNode->isFinal);
        $this->assertFalse($classNode->isAbstract);
        $this->assertFalse($classNode->isInterface);
    }

    public function testCollectsAbstractClass(): void
    {
        $classNode = $this->collect('<?php abstract class Foo {}');

        $this->assertTrue($classNode->isAbstract);
        $this->assertFalse($classNode->isFinal);
    }

    public function testCollectsApiAndInternalDocBlockTags(): void
    {
        $classNodes = $this->collectNodes(<<<'CODE_SAMPLE'
            <?php

            /**
             * Public entry point.
             *
             * @api
             */
            final class PublicFacade {}

            /** @internal */
            interface InternalContract {}

            /**
             * Keeps the `@api` surface apart from @internal code.
             *
             * @apiVersion 1.0
             * @api-version 2.0
             * @internal-test
             * {@internal not a tag on the class}
             */
            class Untagged {}

            class WithoutDocBlock {}
            CODE_SAMPLE);

        $this->assertSame(
            [
                'PublicFacade'     => [true, false],
                'InternalContract' => [false, true],
                'Untagged'         => [false, false],
                'WithoutDocBlock'  => [false, false],
            ],
            array_combine(
                array_column($classNodes, 'className'),
                array_map(
                    static fn (ClassNode $classNode): array => [$classNode->isApi, $classNode->isInternal],
                    $classNodes
                )
            )
        );
    }

    public function testCollectsAttributesOfTheClassLikeDeclarationOnly(): void
    {
        $classNodes = $this->collectNodes(<<<'CODE_SAMPLE'
            <?php

            namespace App;

            use App\Support\Exported;
            use App\Support\Marker as Tag;

            #[Exported]
            #[Tag('a'), \Deprecated, Local]
            class Api
            {
                #[Member]
                public const A = 1;

                #[Member]
                public int $value = 1;

                #[Member]
                public function run(#[Member] int $value): void
                {
                    new #[Member] class {};
                }
            }

            #[Exported]
            interface Contract {}

            #[Exported]
            trait Shared {}

            #[Exported]
            enum Status {}

            class Plain extends Api {}
            CODE_SAMPLE);

        $this->assertSame(
            [
                'App\Api'      => ['App\Support\Exported', 'App\Support\Marker', 'Deprecated', 'App\Local'],
                'App\Contract' => ['App\Support\Exported'],
                'App\Shared'   => ['App\Support\Exported'],
                'App\Status'   => ['App\Support\Exported'],
                'App\Plain'    => [],
            ],
            array_column($classNodes, 'attributes', 'className')
        );
        $this->assertTrue($classNodes[0]->hasAttribute('\app\support\EXPORTED'));
        $this->assertFalse($classNodes[0]->hasAttribute('App\Member'));
    }

    public function testLeavesSignaturesEmptyWhenCollectionIsDisabled(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'CODE_SAMPLE'
            <?php

            class Foo
            {
                public Bar $bar;

                public string $hooked {
                    set(string|Corge $value) => (string) $value;
                }

                public function __construct(public Baz $baz)
                {
                }

                public function run(Qux $qux): Quux
                {
                }
            }
            CODE_SAMPLE);

        $this->assertSame([], $analysisNodeCollector->getClassNodes()[0]->signatures);
    }

    public function testCollectsSignatureNameKindVisibilityLineAndFullyQualifiedType(): void
    {
        $this->assertSame(
            [
                ['Vendor\Imported', 'publicProperty', ClassSignature::PROPERTY, 'public', 9, false],
                ['App\Second', 'protectedProperty', ClassSignature::PROPERTY, 'protected', 10, false],
                ['App\Third', 'privateProperty', ClassSignature::PROPERTY, 'private', 11, false],
                ['App\Param', 'param', ClassSignature::PARAM, 'public', 14, false],
                ['App\Result', 'publicMethod', ClassSignature::METHOD, 'public', 14, false],
                ['App\Param', 'param', ClassSignature::PARAM, 'protected', 18, false],
                ['App\Result', 'protectedMethod', ClassSignature::METHOD, 'protected', 18, false],
                ['Fully\Qualified', 'param', ClassSignature::PARAM, 'private', 22, false],
                ['App\Result', 'privateMethod', ClassSignature::METHOD, 'private', 22, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                namespace App;

                use Vendor\Imported;

                class Foo extends Base
                {
                    public Imported $publicProperty;
                    protected Second $protectedProperty;
                    private Third $privateProperty;
                    public int $builtin;

                    public function publicMethod(Param $param): Result
                    {
                    }

                    protected function protectedMethod(Param $param): Result
                    {
                    }

                    private function privateMethod(\Fully\Qualified $param): Result
                    {
                    }

                    public function keywords(self $self, int $int): static
                    {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testFlattensCompositeSignatureTypes(): void
    {
        $this->assertSame(
            [
                ['Nullable', 'nullable', ClassSignature::PARAM, 'public', 6, false],
                ['First', 'union', ClassSignature::PARAM, 'public', 7, false],
                ['Second', 'union', ClassSignature::PARAM, 'public', 8, false],
                ['Left', 'intersection', ClassSignature::PARAM, 'public', 9, false],
                ['Right', 'intersection', ClassSignature::PARAM, 'public', 9, false],
                ['Dnf', 'dnf', ClassSignature::PARAM, 'public', 10, false],
                ['Form', 'dnf', ClassSignature::PARAM, 'public', 10, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                class Foo
                {
                    public function run(
                        ?Nullable $nullable,
                        First
                            |Second|int $union,
                        Left&Right $intersection,
                        (Dnf&Form)|null $dnf,
                    ): void {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testResolvesParentSignatureTypeToTheDirectParentClass(): void
    {
        $this->assertSame(
            [
                ['App\Base', 'property', ClassSignature::PROPERTY, 'protected', 7, false],
                ['App\Base', 'param', ClassSignature::PARAM, 'public', 9, false],
                ['App\Base', 'run', ClassSignature::METHOD, 'public', 9, false],
                ['App\Base', 'promoted', ClassSignature::PROPERTY, 'public', 13, true],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                namespace App;

                class Foo extends Base
                {
                    protected ?parent $property;

                    public function run(parent $param, self $self): ?parent
                    {
                    }

                    public function __construct(public PARENT|null $promoted)
                    {
                    }

                    public function fluent(): static
                    {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testSkipsParentSignatureTypeWithoutADirectParentClass(): void
    {
        $this->assertSame(
            [],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                trait Foo
                {
                    public function run(parent $param): parent
                    {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testCollectsPromotedParameterAsPropertyAndAlsoAsParameterWhenPrivate(): void
    {
        $this->assertSame(
            [
                ['Hidden', 'a', ClassSignature::PROPERTY, 'private', 5, true],
                ['Hidden', 'a', ClassSignature::PARAM, 'public', 5, true],
                ['Guarded', 'b', ClassSignature::PROPERTY, 'protected', 5, true],
                ['Open', 'c', ClassSignature::PROPERTY, 'public', 5, true],
                ['Plain', 'd', ClassSignature::PARAM, 'public', 5, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                class Foo
                {
                    public function __construct(private Hidden $a, protected Guarded $b, readonly Open $c, Plain $d)
                    {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testPrivateConstructorExposesOnlyThroughPromotedPropertyVisibility(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            <<<'CODE_SAMPLE'
            <?php

            class Foo
            {
                private function __construct(private Hidden $a, public Exposed $b, Plain $c)
                {
                }
            }
            CODE_SAMPLE,
            withSignatures: true,
        );

        $exposedTypes = [];

        foreach ($analysisNodeCollector->getClassNodes()[0]->signatures as $signature) {
            if ($signature->isExposed()) {
                $exposedTypes[] = $signature->type;
            }
        }

        $this->assertSame(['Exposed'], $exposedTypes);
    }

    public function testKeepsRepeatedSignatureTypeInEachContext(): void
    {
        $this->assertSame(
            [
                ['Shared', 'shared', ClassSignature::PROPERTY, 'private', 5, false],
                ['Shared', 'shared', ClassSignature::PARAM, 'public', 7, false],
                ['Shared', 'run', ClassSignature::METHOD, 'public', 7, false],
                ['Shared', 'other', ClassSignature::METHOD, 'protected', 11, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                class Foo
                {
                    private Shared $shared;

                    public function run(Shared $shared): Shared
                    {
                    }

                    protected function other(): Shared
                    {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testCollectsOneSignaturePerPropertyOfADeclaration(): void
    {
        $this->assertSame(
            [
                ['Shared', 'first', ClassSignature::PROPERTY, 'public', 5, false],
                ['Shared', 'second', ClassSignature::PROPERTY, 'public', 5, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                class Foo
                {
                    public Shared $first, $second;
                }
                CODE_SAMPLE)
        );
    }

    public function testCollectsTypedConstantSignatures(): void
    {
        $this->assertSame(
            [
                ['App\Status', 'FIRST', ClassSignature::CONSTANT, 'public', 7, false],
                ['App\Status', 'SECOND', ClassSignature::CONSTANT, 'public', 7, false],
                ['App\Status', 'NULLABLE', ClassSignature::CONSTANT, 'protected', 9, false],
                ['App\Status', 'HIDDEN', ClassSignature::CONSTANT, 'private', 11, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                namespace App;

                class Foo
                {
                    const Status FIRST = Status::Pending, SECOND = Status::Done;

                    protected const ?Status NULLABLE = null;

                    private const Status HIDDEN = Status::Pending;

                    public const UNTYPED = Status::Pending;

                    public const string BUILT_IN = 'value';

                    public const ?self SELF_TYPED = null;
                }
                CODE_SAMPLE)
        );
    }

    public function testKeepsOnlyThePropertySignatureForGetHookAndUntypedSetHook(): void
    {
        $this->assertSame(
            [
                ['Shared', 'getOnly', ClassSignature::PROPERTY, 'public', 5, false],
                ['Shared', 'implicitSet', ClassSignature::PROPERTY, 'public', 9, false],
                ['Shared', 'blockSet', ClassSignature::PROPERTY, 'public', 14, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                class Foo
                {
                    public Shared $getOnly {
                        get => $this->getOnly;
                    }

                    public Shared $implicitSet {
                        get => $this->implicitSet;
                        set => $value;
                    }

                    public Shared $blockSet {
                        set {
                            $this->blockSet = $value;
                        }
                    }

                    public $untyped {
                        set($value) => $value;
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testCollectsExplicitSetHookParameterTypesAsParameters(): void
    {
        $this->assertSame(
            [
                ['Vendor\Imported', 'value', ClassSignature::PARAM, 'public', 11, false],
                ['Fully\Qualified', 'value', ClassSignature::PARAM, 'public', 11, false],
                ['App\Local', 'composite', ClassSignature::PROPERTY, 'public', 14, false],
                ['App\Local', 'composite', ClassSignature::PARAM, 'public', 15, false],
                ['App\First', 'composite', ClassSignature::PARAM, 'public', 15, false],
                ['App\Second', 'composite', ClassSignature::PARAM, 'public', 15, false],
                ['App\Local', 'nullable', ClassSignature::PROPERTY, 'public', 20, false],
                ['App\Local', 'renamed', ClassSignature::PARAM, 'public', 21, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                namespace App;

                use Vendor\Imported;

                class Foo
                {
                    public string $union {
                        get => $this->union;
                        set(string|Imported|\Fully\Qualified $value) => (string) $value;
                    }

                    public Local $composite {
                        set(Local|(First&Second) $composite) {
                            $this->composite = new Local();
                        }
                    }

                    public ?Local $nullable {
                        set(?Local $renamed) => $renamed;
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testCollectsSetHookParameterUnderTheVisibilityThePropertyIsSetWith(): void
    {
        $this->assertSame(
            [
                ['PublicProperty', 'value', ClassSignature::PARAM, 'public', 6, false],
                ['ProtectedProperty', 'value', ClassSignature::PARAM, 'protected', 10, false],
                ['PrivateProperty', 'value', ClassSignature::PARAM, 'private', 14, false],
                ['ProtectedSet', 'value', ClassSignature::PARAM, 'protected', 18, false],
                ['PrivateSet', 'value', ClassSignature::PARAM, 'private', 22, false],
                ['Declared', 'implicitlyPublic', ClassSignature::PROPERTY, 'public', 25, false],
                ['Declared', 'value', ClassSignature::PARAM, 'private', 26, false],
                ['Wider', 'value', ClassSignature::PARAM, 'private', 26, false],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                class Foo
                {
                    public string $publicProperty {
                        set(string|PublicProperty $value) => (string) $value;
                    }

                    protected string $protectedProperty {
                        set(string|ProtectedProperty $value) => (string) $value;
                    }

                    private string $privateProperty {
                        set(string|PrivateProperty $value) => (string) $value;
                    }

                    public protected(set) string $protectedSet {
                        set(string|ProtectedSet $value) => (string) $value;
                    }

                    protected private(set) string $privateSet {
                        set(string|PrivateSet $value) => (string) $value;
                    }

                    private(set) Declared $implicitlyPublic {
                        set(Declared|Wider $value) {
                            $this->implicitlyPublic = new Declared();
                        }
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testCollectsSetHookParameterOfPromotedPropertyUnderItsSetVisibility(): void
    {
        $this->assertSame(
            [
                ['Vendor\Imported', 'value', ClassSignature::PARAM, 'public', 11, false],
                ['App\Guarded', 'value', ClassSignature::PARAM, 'protected', 14, false],
                ['App\Hidden', 'value', ClassSignature::PARAM, 'private', 17, false],
                ['App\Declared', 'declared', ClassSignature::PROPERTY, 'private', 19, true],
                ['App\Declared', 'value', ClassSignature::PARAM, 'private', 20, false],
                ['App\Wider', 'value', ClassSignature::PARAM, 'private', 20, false],
                ['App\Declared', 'declared', ClassSignature::PARAM, 'public', 19, true],
            ],
            $this->collectSignatures(<<<'CODE_SAMPLE'
                <?php

                namespace App;

                use Vendor\Imported;

                class Foo
                {
                    public function __construct(
                        public string $open {
                            set(string|Imported $value) => (string) $value;
                        },
                        public protected(set) string $guarded {
                            set(string|Guarded $value) => (string) $value;
                        },
                        public private(set) string $hidden {
                            set(string|Hidden $value) => (string) $value;
                        },
                        private Declared $declared {
                            set(Declared|Wider $value) {
                                $this->declared = new Declared();
                            }
                        },
                    ) {
                    }
                }
                CODE_SAMPLE)
        );
    }

    public function testKeepsSignaturesWithTheirDeclaringClassLike(): void
    {
        $analysisNodeCollector = $this->makeCollector(
            <<<'CODE_SAMPLE'
            <?php

            class Outer
            {
                public function make(): OuterResult
                {
                    return new class {
                        public AnonymousProperty $property;

                        public function anonymous(AnonymousParam $param): void
                        {
                        }
                    };
                }
            }

            interface Second
            {
                public function run(SecondParam $param): void;
            }
            CODE_SAMPLE,
            withSignatures: true,
        );

        $classNodes = $analysisNodeCollector->getClassNodes();
        $types      = static fn (ClassNode $classNode): array => array_map(
            static fn (ClassSignature $classSignature): string => $classSignature->type,
            $classNode->signatures
        );

        $this->assertSame(['OuterResult'], $types($classNodes[0]));
        $this->assertSame(['SecondParam'], $types($classNodes[1]));
    }

    public function testCollectsInterface(): void
    {
        $classNode = $this->collect('<?php interface FooInterface {}');

        $this->assertTrue($classNode->isInterface);
    }

    public function testCollectsInterfaceExtends(): void
    {
        $classNode = $this->collect('<?php interface FooInterface extends FirstInterface, SecondInterface {}');

        $this->assertTrue($classNode->isInterface);
        $this->assertSame(['FirstInterface', 'SecondInterface'], $classNode->interfaceExtends);
    }

    public function testCollectsTrait(): void
    {
        $classNode = $this->collect('<?php trait FooTrait {}');

        $this->assertSame('FooTrait', $classNode->className);
        $this->assertFalse($classNode->isInterface);
        $this->assertTrue($classNode->isTrait);
    }

    public function testCollectsTraitWithPsr4Namespace(): void
    {
        $classNode = $this->collect('<?php namespace App\Domain; trait FooTrait {}');

        $this->assertSame('App\Domain\FooTrait', $classNode->className);
        $this->assertTrue($classNode->isTrait);
        $this->assertFalse($classNode->isInterface);
    }

    public function testCollectsEnum(): void
    {
        $classNode = $this->collect('<?php enum Status: string implements Stringable { case Draft = "draft"; }');

        $this->assertSame('Status', $classNode->className);
        $this->assertSame(['Stringable'], $classNode->implements);
        $this->assertTrue($classNode->isEnum);
        $this->assertFalse($classNode->isInterface);
    }

    public function testIgnoresAnonymousClasses(): void
    {
        $nodes = $this->collectNodes('<?php $foo = new class {};');

        $this->assertSame([], $nodes);
    }

    public function testCollectsAnonymousClassNodeDeclaredInsideMethod(): void
    {
        $anonymousClassNodes = $this->collectAnonymousClassNodes('<?php
        namespace App;
        class HandlerFactory {
            public function make(): BaseHandler { return new class extends BaseHandler {}; }
        }');

        $this->assertCount(1, $anonymousClassNodes);
        $this->assertSame('App\BaseHandler', $anonymousClassNodes[0]->extends);
        $this->assertSame('/fake/path/Foo.php', $anonymousClassNodes[0]->file);
    }

    public function testCollectsAnonymousClassEnclosingScopesAndEmptyParentheses(): void
    {
        $anonymousClassNodes = $this->collectAnonymousClassNodes(<<<'PHP'
            <?php
            namespace App;
            class HandlerFactory {
                public function make(): object { return new class () {}; }
            }
            function make(): object { return new #[Attr] readonly class ( ) implements \Stringable {
                public function __toString(): string { return ""; }
            }; }
            $handler = new class(1) {};
            return new class {};
            PHP);

        $this->assertCount(4, $anonymousClassNodes);

        $this->assertSame('App\HandlerFactory', $anonymousClassNodes[0]->enclosingClassName);
        $this->assertNull($anonymousClassNodes[0]->enclosingFunctionName);
        $this->assertSame('App\HandlerFactory', $anonymousClassNodes[0]->enclosingScopeName());
        $this->assertTrue($anonymousClassNodes[0]->hasEmptyParentheses);

        $this->assertNull($anonymousClassNodes[1]->enclosingClassName);
        $this->assertSame('App\make', $anonymousClassNodes[1]->enclosingFunctionName);
        $this->assertSame('App\make', $anonymousClassNodes[1]->enclosingScopeName());
        $this->assertTrue($anonymousClassNodes[1]->hasEmptyParentheses);
        $this->assertSame(['Stringable'], $anonymousClassNodes[1]->implements);

        $this->assertSame(AnonymousClassNode::FILE_SCOPE, $anonymousClassNodes[2]->enclosingScopeName());
        $this->assertFalse($anonymousClassNodes[2]->hasEmptyParentheses);

        $this->assertSame(AnonymousClassNode::FILE_SCOPE, $anonymousClassNodes[3]->enclosingScopeName());
        $this->assertFalse($anonymousClassNodes[3]->hasEmptyParentheses);

        // The fake file is outside every configured layer path.
        $this->assertNull($anonymousClassNodes[0]->layer);
        $this->assertSame([], $anonymousClassNodes[0]->layers);
        $this->assertFalse($anonymousClassNodes[0]->isInLayer('Domain'));
    }

    public function testAnonymousClassParenthesesAreUnknownWithoutTokens(): void
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);
        $parser                = (new ParserFactory())->createForNewestSupportedVersion();

        $analysisNodeCollector->setCurrentFile('/fake/path/Foo.php');
        (new NodeTraverser(new NameResolver(), $analysisNodeCollector))
            ->traverse($parser->parse('<?php $foo = new class () {};') ?? []);

        $anonymousClassNodes = $analysisNodeCollector->getAnonymousClassNodes();

        $this->assertCount(1, $anonymousClassNodes);
        $this->assertFalse($anonymousClassNodes[0]->hasEmptyParentheses);
    }

    public function testCollectsTopLevelAnonymousClassNodeInFileWithoutNamedClasses(): void
    {
        $anonymousClassNodes = $this->collectAnonymousClassNodes('<?php
        use App\BaseHandler;
        return new class extends BaseHandler {};');

        $this->assertCount(1, $anonymousClassNodes);
        $this->assertSame('App\BaseHandler', $anonymousClassNodes[0]->extends);
    }

    public function testCollectsAnonymousClassMembersAndBodyFactsLikeANamedClass(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;
            use App\Support\Unused;
            use App\Support\Clock;
            class HandlerFactory {
                public function make(): object {
                    return new readonly class (new Clock()) implements \Stringable {
                        use Helper;
                        public const LIMIT = 1;
                        private int $count = 0;
                        public function __construct(private Clock $clock) {}
                        public function __toString(): string {
                            if (isset($_GET['debug'])) { exit(1); }
                            return strtoupper(Other::class);
                        }
                    };
                }
            }
            PHP);

        $anonymousClassNodes = $analysisNodeCollector->getAnonymousClassNodes();
        $classNodes          = $analysisNodeCollector->getClassNodes();

        $this->assertCount(1, $anonymousClassNodes);
        $anonymousClassNode = $anonymousClassNodes[0];

        $this->assertTrue($anonymousClassNode->isReadonly);
        $this->assertSame(['App\Helper'], $anonymousClassNode->traits);
        $this->assertSame(['LIMIT'], array_column($anonymousClassNode->constants, 'name'));
        $this->assertSame(['count', 'clock'], array_column($anonymousClassNode->properties, 'name'));
        $this->assertSame(['__construct', '__toString'], array_column($anonymousClassNode->methods, 'name'));
        $this->assertSame(1, $anonymousClassNode->constructorParamCount());
        $this->assertSame(['?App\strtoupper'], $anonymousClassNode->functionCalls);
        $this->assertSame(['$_GET'], $anonymousClassNode->superglobals);
        $this->assertSame(['isset', 'exit'], $anonymousClassNode->languageConstructs);
        $this->assertTrue($anonymousClassNode->dependsOn('Stringable'));
        $this->assertTrue($anonymousClassNode->dependsOn('App\Helper'));
        $this->assertTrue($anonymousClassNode->dependsOn('App\Support\Clock'));
        $this->assertTrue($anonymousClassNode->dependsOn('App\Other'));
        // The file's imports belong to the file, not to the anonymous class.
        $this->assertFalse($anonymousClassNode->dependsOn('App\Support\Unused'));

        // The enclosing class keeps seeing the anonymous class body, as it
        // sees a closure's, but the members belong to the anonymous class.
        $this->assertCount(1, $classNodes);
        $this->assertSame(['make'], array_column($classNodes[0]->methods, 'name'));
        $this->assertSame([], $classNodes[0]->constants);
        $this->assertSame([], $classNodes[0]->properties);
        $this->assertSame([], $classNodes[0]->traits);
        $this->assertTrue($classNodes[0]->dependsOn('App\Other'));
        $this->assertTrue($classNodes[0]->dependsOn('App\Support\Unused'));
        $this->assertSame(['?App\strtoupper'], $classNodes[0]->functionCalls);
        $this->assertSame(['$_GET'], $classNodes[0]->superglobals);
        $this->assertSame(['isset', 'exit'], $classNodes[0]->languageConstructs);
    }

    public function testTopLevelAnonymousClassBodyReferencesAreItsOwnDependencies(): void
    {
        $analysisNodeCollector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;
            return new class extends BaseHandler {
                public function handle(): string { return helper(Other::class); }
            };
            function helper(string $class): string { return $class; }
            PHP);

        $anonymousClassNodes = $analysisNodeCollector->getAnonymousClassNodes();

        $this->assertCount(1, $anonymousClassNodes);
        $this->assertSame(['App\BaseHandler', 'App\Other', 'App\helper'], $anonymousClassNodes[0]->dependencies);
        // Resolved once the whole file is traversed, like a named class's.
        $this->assertSame(['App\helper'], $anonymousClassNodes[0]->functionCalls);
        $this->assertSame([], $analysisNodeCollector->getFileReferences());
    }

    public function testNestedAnonymousClassesKeepTheirOwnMembersAndShareBodyDependencies(): void
    {
        $anonymousClassNodes = $this->collectAnonymousClassNodes(<<<'PHP'
            <?php
            namespace App;
            return new class {
                public function outer(): object
                {
                    return new class {
                        public function inner(): Clock { return new Clock(); }
                    };
                }
            };
            PHP);

        $this->assertCount(2, $anonymousClassNodes);
        [$inner, $outer] = $anonymousClassNodes;

        $this->assertSame(['inner'], array_column($inner->methods, 'name'));
        $this->assertSame(['outer'], array_column($outer->methods, 'name'));
        $this->assertNull($outer->enclosingClassName);
        $this->assertNull($inner->enclosingClassName);

        // The inner body is counted on both, like a closure's on its enclosing scopes.
        $this->assertSame(['App\Clock'], $inner->dependencies);
        $this->assertSame(['App\Clock'], $outer->dependencies);
    }

    public function testRestoresClassAndMethodStateAfterNestedAnonymousClass(): void
    {
        $collector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;
            class OuterClass extends OuterBase {
                public function run(): void
                {
                    fn () => self::run();
                    $factory = function () {
                        return new class extends InnerBase {
                            public static function run(): void
                            {
                                if (true) {
                                    new self();
                                    new parent();
                                }
                                fn () => self::run();
                                fn () => parent::run();
                            }
                            public function instance(): void
                            {
                                fn () => $this;
                            }
                        };
                    };
                    fn () => self::run();
                    fn () => parent::run();
                    if (true) {
                        new self();
                        new parent();
                        new static();
                    }
                }
                public function next(): void {}
            }
            PHP);

        $this->assertSame(
            [true, false, false, false, true, true, true],
            array_column($collector->getAnonymousFunctionNodes(), 'usesThis'),
        );
        $this->assertSame(
            [3, 1],
            array_column($collector->getClassNodes()[0]->methods, 'cyclomaticComplexity'),
        );
        $anonymousClass = $collector->getAnonymousClassNodes()[0];
        $this->assertSame('App\OuterClass', $anonymousClass->enclosingClassName);
        $this->assertSame([2, 1], array_column($anonymousClass->methods, 'cyclomaticComplexity'));
        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\InnerBase', 'App\OuterClass', 'App\OuterBase', 'static@App\OuterClass']],
            $collector->getFileInstantiations(),
        );
    }

    public function testFileFactsResetWhileCollectedReferencesRemainAvailable(): void
    {
        $collector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;
            use Vendor\Imported;
            #[Marker()]
            function helper(): void { TRUE; 4200; }
            new Created();
            PHP);

        $this->assertSame([[5, 'TRUE']], $collector->getNonCanonicalKeywordConstants());
        $this->assertSame([[5, '4200', 4200]], $collector->getLargeNumericLiterals());
        $this->assertSame([[4, 'App\Marker']], $collector->getAttributesWithEmptyParentheses());
        $this->assertSame(['app\helper' => true], $collector->getFileFunctions());
        $references     = $collector->getFileReferences();
        $instantiations = $collector->getFileInstantiations();
        $this->assertNotEmpty($references);
        $this->assertNotEmpty($instantiations);

        $collector->setCurrentFile('/fake/path/Empty.php');
        $traverser = new NodeTraverser(new NameResolver(), $collector);
        $traverser->traverse([]);

        $this->assertSame([], $collector->getNonCanonicalKeywordConstants());
        $this->assertSame([], $collector->getLargeNumericLiterals());
        $this->assertSame([], $collector->getAttributesWithEmptyParentheses());
        $this->assertSame([], $collector->getFileFunctions());
        $this->assertSame($references, $collector->getFileReferences());
        $this->assertSame($instantiations, $collector->getFileInstantiations());
    }

    public function testScopeStateDoesNotLeakBetweenFiles(): void
    {
        $collector = $this->makeCollector(<<<'PHP'
            <?php
            namespace App;
            class First extends FirstBase {
                public function run(): void
                {
                    fn () => self::run();
                    if (true) {
                        new parent();
                    }
                }
            }
            PHP);

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse(<<<'PHP'
            <?php
            fn () => self::run();
            new self();
            new static();
            new parent();
            class Second extends SecondBase {
                public static function run(): void
                {
                    fn () => parent::run();
                    new parent();
                }
            }
            PHP);
        $collector->setCurrentFile('/fake/path/Second.php', $parser->getTokens());
        $traverser = new NodeTraverser(new NameResolver(), $collector);
        $traverser->traverse($ast ?? []);

        $this->assertSame([true, false, false], array_column($collector->getAnonymousFunctionNodes(), 'usesThis'));
        $this->assertSame(
            ['App\First', null, 'Second'],
            array_column($collector->getAnonymousFunctionNodes(), 'enclosingClassName'),
        );
        $this->assertSame(1, $collector->getClassNodes()[1]->methods[0]->cyclomaticComplexity);
        $this->assertSame(
            ['/fake/path/Foo.php' => ['App\FirstBase'], '/fake/path/Second.php' => ['SecondBase']],
            $collector->getFileInstantiations(),
        );
    }

    public function testCollectsAnonymousClassNodeWithoutExtends(): void
    {
        $anonymousClassNodes = $this->collectAnonymousClassNodes('<?php
        namespace App;
        class HandlerFactory {
            public function make(): object { return new class implements \Stringable {
                public function __toString(): string { return ""; }
            }; }
        }');

        $this->assertCount(1, $anonymousClassNodes);
        $this->assertNull($anonymousClassNodes[0]->extends);
    }

    public function testCollectsExtendedClassAndImplementedInterfaces(): void
    {
        $classNode = $this->collect('<?php class Foo extends BaseFoo implements First, Second {}');

        $this->assertSame('BaseFoo', $classNode->extends);
        $this->assertSame(['First', 'Second'], $classNode->implements);
    }

    public function testCollectsUsedTraits(): void
    {
        $classNode = $this->collect('<?php class Foo { use FirstTrait, SecondTrait; }');

        $this->assertSame(['FirstTrait', 'SecondTrait'], $classNode->traits);
    }

    public function testCollectsNoTraitsFromInterfaceWithTraitUse(): void
    {
        // PHP rejects trait use inside interfaces at compile time, but the
        // parser accepts it, so the collector must skip such statements.
        $nodes = $this->collectNodes('<?php interface Foo { use FirstTrait; }');

        $this->assertCount(1, $nodes);
        $this->assertTrue($nodes[0]->isInterface);
        $this->assertSame([], $nodes[0]->traits);
    }

    public function testCollectsUsedTraitsInAnonymousClass(): void
    {
        $anonymousClassNodes = $this->collectAnonymousClassNodes('<?php
        namespace App;
        return new class { use FirstTrait, SecondTrait; };');

        $this->assertCount(1, $anonymousClassNodes);
        $this->assertSame(['App\FirstTrait', 'App\SecondTrait'], $anonymousClassNodes[0]->traits);
    }

    public function testCollectsUsedTraitsInEnum(): void
    {
        $nodes    = $this->collectNodes('
        <?php
        trait HasLabel {
            public function label(): string { return $this->name; }
        }
        enum Status {
            use HasLabel;
            case Draft; case Published;
        }
        ');
        $enumNode = $nodes[1];

        $this->assertTrue($enumNode->isEnum);
        $this->assertSame(['HasLabel'], $enumNode->traits);
    }

    public function testCollectsUsedTraitsInTrait(): void
    {
        $nodes       = $this->collectNodes('
        <?php
        trait HasSlug {
            public function slug(): string { return strtolower($this->name()); }
        }
        trait HasName {
            use HasSlug;
            public function name(): string { return "Hello World"; }
        }
        ');
        $hasNameNode = $nodes[1];

        $this->assertTrue($hasNameNode->isTrait);
        $this->assertSame(['HasSlug'], $hasNameNode->traits);
    }

    public function testCollectsMethodReturnType(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): string { return "x"; } }');

        $this->assertCount(1, $classNode->methods);
        $this->assertTrue($classNode->methods[0]->hasReturnType);
        $this->assertSame('bar', $classNode->methods[0]->name);
    }

    public function testCollectsOverridableParameterNamesInDeclarationOrderWithoutTheVariadicOne(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php

            abstract class Foo
            {
                public function __construct(private int $id, protected string $label = '')
                {
                }

                abstract protected static function find(int $id, array &$found, ?string $type = null): ?object;

                public function push(string $first, string ...$rest): void
                {
                }

                public function all(...$items): array
                {
                    return $items;
                }

                public function none(): void
                {
                }

                private function hidden(int $id): void
                {
                }
            }

            PHP);

        // A private method and a constructor are never compared with a parent's
        $this->assertSame(
            [
                '__construct' => [],
                'find'        => ['id', 'found', 'type'],
                'push'        => ['first'],
                'all'         => [],
                'none'        => [],
                'hidden'      => [],
            ],
            array_column($classNode->methods, 'overridableParameterNames', 'name')
        );
        // The variadic parameter still counts as a parameter
        $this->assertSame(2, $classNode->methods[2]->paramCount);
    }

    public function testSkipsOverridableParameterNamesOnlyForAFinalClassWithoutParentAndInterface(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
            <?php

            final class Standalone
            {
                use SomeTrait;

                public function run(string $input): void
                {
                }
            }

            final class Child extends Base
            {
                public function run(string $input): void
                {
                }
            }

            final class Implementation implements Contract
            {
                public function run(string $input): void
                {
                }
            }

            class Open
            {
                final public function run(string $input): void
                {
                }
            }

            PHP);

        $names = [];

        foreach ($nodes as $node) {
            $names[$node->className] = $node->methods[0]->overridableParameterNames;
        }

        // Nothing extends a final class, and without a parent it overrides nothing
        $this->assertSame(
            [
                'Standalone'     => [],
                'Child'          => ['input'],
                'Implementation' => ['input'],
                'Open'           => ['input'],
            ],
            $names
        );
    }

    public function testCollectsMagicMethodFlag(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function __construct() {} public function __DoThing() {} }'
        );

        $this->assertTrue($classNode->methods[0]->isMagic);
        $this->assertFalse($classNode->methods[1]->isMagic);
    }

    /**
     * Node dispatch is keyed by exact node class, as the parser never
     * subclasses its nodes, so a hand-built Class_ (not a subclass of it) is
     * traversed like a parsed one.
     */
    public function testCollectsEachClassMethodOnce(): void
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);
        $class                 = new Class_('Foo', [
            'stmts' => [new ClassMethod('__construct'), new ClassMethod('bar')],
        ]);

        $analysisNodeCollector->setCurrentFile('/fake/path/Foo.php');

        (new NodeTraverser(new NameResolver(), $analysisNodeCollector))->traverse([$class]);

        $this->assertSame(
            ['__construct', 'bar'],
            array_column($analysisNodeCollector->getClassNodes()[0]->methods, 'name'),
        );
    }

    public function testMemoizesMethodsIndependentlyForSiblingClassLikesIncludingEmpty(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
            <?php

            class First
            {
                public function one(): void {}
                public function two(): void {}
            }

            class Second {}
            PHP);

        $this->assertCount(2, $nodes);
        $this->assertSame(['one', 'two'], array_column($nodes[0]->methods, 'name'));
        $this->assertSame([], $nodes[1]->methods);
    }

    public function testCollectsClassConstants(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public const VERSION = "1.0"; private const dateApproved = "x"; }'
        );

        $this->assertCount(2, $classNode->constants);
        $this->assertSame('VERSION', $classNode->constants[0]->name);
        $this->assertSame('dateApproved', $classNode->constants[1]->name);
    }

    public function testCollectsEnumCases(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            enum Suit: string
            {
                case Hearts = 'H';
                case Spades = 'S';

                public const Wild = self::Spades;

                public function label(): string
                {
                    return $this->name;
                }
            }
            PHP);

        $this->assertTrue($classNode->isEnum);
        $this->assertTrue($classNode->isBackedEnum());
        $this->assertSame('string', $classNode->enumBackingType);
        $this->assertSame(['Hearts', 'Spades'], array_column($classNode->enumCases, 'name'));
        $this->assertSame([4, 5], array_column($classNode->enumCases, 'line'));
        $this->assertSame(['H', 'S'], array_column($classNode->enumCases, 'value'));
        $this->assertSame([false, false], array_column($classNode->enumCases, 'sharesLine'));
        $this->assertTrue($classNode->enumCases[0]->hasResolvedValue());
        $this->assertSame(['Wild'], array_column($classNode->constants, 'name'));
        $this->assertSame(['label'], array_column($classNode->methods, 'name'));
    }

    public function testRecordsEnumCasesSharingALine(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            enum Suit: string { case Hearts = 'H';
                case Spades = 'S'; case Clubs = 'C';
                case Diamonds = 'D';
            }
            PHP);

        $this->assertSame([true, true, true, false], array_column($classNode->enumCases, 'sharesLine'));
        $this->assertSame([2, 3, 3, 4], array_column($classNode->enumCases, 'line'));
    }

    public function testResolvesImportedClassNameInEnumCaseValue(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            namespace App;

            use Vendor\Foo as AliasedFoo;

            enum Type: string
            {
                case Foo = AliasedFoo::class;
                case Own = self::class;
            }
            PHP);

        $this->assertSame(['Vendor\Foo', 'App\Type'], array_column($classNode->enumCases, 'value'));
    }

    public function testIgnoresEnumCaseDeclaredInAnonymousClass(): void
    {
        // php-parser accepts a case in a class body; only PHP's compiler
        // rejects it, so the collector must not attribute it to any class.
        $classNode = $this->collect(<<<'PHP'
            <?php
            enum Outer: int
            {
                case One = 1;

                public function make(): object
                {
                    return new class {
                        case Stray = 2;
                    };
                }
            }
            PHP);

        $this->assertSame(['One'], array_column($classNode->enumCases, 'name'));
    }

    public function testCollectsIntBackedEnumCaseValues(): void
    {
        $classNode = $this->collect(
            '<?php enum Status: int { case Active = 1; case Shifted = 1 << 3; case Unresolvable = PHP_INT_MAX; }'
        );

        $this->assertSame('int', $classNode->enumBackingType);
        $this->assertSame([1, 8, null], array_column($classNode->enumCases, 'value'));
        // Still a backed case: the analyser just cannot evaluate PHP_INT_MAX.
        $this->assertTrue($classNode->isBackedEnum());
        $this->assertFalse($classNode->enumCases[2]->hasResolvedValue());
    }

    public function testResolvesEnumCaseValuesFromOwnConstants(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            namespace App;

            enum Status: int
            {
                case Active    = self::BASE;
                case Pending   = self::NEXT;
                case Completed = Status::NEXT + 1;
                case Zero      = self::BASE - 100;
                case Upper     = STATUS::BASE + 3;

                private const NEXT = self::BASE + 1;
                private const BASE = 100;
            }
            PHP);

        $this->assertSame([100, 101, 102, 0, 103], array_column($classNode->enumCases, 'value'));
        $this->assertTrue($classNode->enumCases[3]->hasResolvedValue());
    }

    public function testResolvesStringEnumCaseValuesFromOwnConstants(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            enum Prefix: string
            {
                public const SEPARATOR = '.';
                public const EMPTY = '';

                case App   = 'app' . self::SEPARATOR;
                case Empty = self::EMPTY;
                case First = self::LIST[0];
                case Own   = self::class;

                public const LIST = ['first', 'second'];
            }
            PHP);

        $this->assertSame(['app.', '', 'first', 'Prefix'], array_column($classNode->enumCases, 'value'));
        $this->assertTrue($classNode->enumCases[1]->hasResolvedValue());
    }

    public function testLeavesEnumCaseValuesFromUnresolvableConstantsUnresolved(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            namespace App;

            use Vendor\Codes;

            enum Status: int
            {
                private const A = self::B;
                private const B = self::A + 1;
                private const SELF = self::SELF;
                private const GLOBAL = E_ALL;
                private const DEFAULT = self::Known;

                case Known     = 1;
                case Cyclic    = self::A;
                case Recursive = self::SELF;
                case Global    = self::GLOBAL + 1;
                case Missing   = self::MISSING;
                case Foreign   = Codes::BASE;
                case OfCase    = self::DEFAULT;
                case Again     = self::A;
            }
            PHP);

        $this->assertSame(
            [1, null, null, null, null, null, null, null],
            array_column($classNode->enumCases, 'value')
        );
    }

    public function testResolvesEnumConstantsPerEnum(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
            <?php
            enum First: int
            {
                private const BASE = 10;

                case One = self::BASE;
            }

            enum Second: int
            {
                case One = self::BASE;
                case Other = First::BASE;
            }
            PHP);

        $this->assertSame([10], array_column($nodes[0]->enumCases, 'value'));
        $this->assertSame([null, null], array_column($nodes[1]->enumCases, 'value'));
    }

    public function testPureEnumHasNoBackingTypeOrCaseValues(): void
    {
        $classNode = $this->collect('<?php enum Suit { case Hearts; case Spades; }');

        $this->assertTrue($classNode->isEnum);
        $this->assertFalse($classNode->isBackedEnum());
        $this->assertNull($classNode->enumBackingType);
        $this->assertSame([null, null], array_column($classNode->enumCases, 'value'));
    }

    public function testNonEnumHasNoEnumCases(): void
    {
        $classNode = $this->collect('<?php class Foo { const A = 1; }');

        $this->assertSame([], $classNode->enumCases);
        $this->assertNull($classNode->enumBackingType);
        $this->assertFalse($classNode->isBackedEnum());
    }

    public function testCollectsProperties(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public string $name; private int $count = 0; }'
        );

        $this->assertCount(2, $classNode->properties);
        $this->assertSame('name', $classNode->properties[0]->name);
        $this->assertSame('public', $classNode->properties[0]->visibility);
        $this->assertTrue($classNode->properties[0]->hasExplicitVisibility);
        $this->assertSame('count', $classNode->properties[1]->name);
        $this->assertSame('private', $classNode->properties[1]->visibility);
        $this->assertTrue($classNode->properties[1]->hasExplicitVisibility);
    }

    public function testPropertiesFollowSourceOrderWhenConstructorPrecedesDeclaredProperties(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function __construct(public int $id) {} public string $name; }'
        );

        $this->assertSame(['id', 'name'], array_column($classNode->properties, 'name'));
    }

    public function testPropertiesFollowSourceOrderWhenDeclaredPropertiesPrecedeConstructor(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public string $name; public function __construct(public int $id) {} }'
        );

        $this->assertSame(['name', 'id'], array_column($classNode->properties, 'name'));
    }

    public function testDetectsImplicitPropertyVisibility(): void
    {
        $classNode = $this->collect('<?php class Foo { var $legacy; }');

        $this->assertCount(1, $classNode->properties);
        $this->assertSame('public', $classNode->properties[0]->visibility);
        $this->assertFalse($classNode->properties[0]->hasExplicitVisibility);
    }

    public function testSetVisibilityAloneIsExplicitPropertyVisibility(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php

            class Foo
            {
                private(set) string $name = 'a';

                public function __construct(
                    protected(set) string $title,
                ) {
                }
            }
            PHP);

        $this->assertSame(['name', 'title'], array_column($classNode->properties, 'name'));
        $this->assertSame('public', $classNode->properties[0]->visibility);
        $this->assertTrue($classNode->properties[0]->hasExplicitVisibility);
        $this->assertSame('public', $classNode->properties[1]->visibility);
        $this->assertTrue($classNode->properties[1]->hasExplicitVisibility);
    }

    public function testCollectsPromotedProperties(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function __construct(private string $name, public readonly int $count) {} }'
        );

        $this->assertCount(2, $classNode->properties);
        $this->assertSame('name', $classNode->properties[0]->name);
        $this->assertSame('private', $classNode->properties[0]->visibility);
        $this->assertTrue($classNode->properties[0]->hasExplicitVisibility);
        $this->assertSame('count', $classNode->properties[1]->name);
        $this->assertSame('public', $classNode->properties[1]->visibility);
        $this->assertTrue($classNode->properties[1]->hasExplicitVisibility);
    }

    public function testDoesNotCollectNonPromotedConstructorParams(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function __construct(string $name) {} }'
        );

        $this->assertCount(0, $classNode->properties);
    }

    public function testCollectsMixedTraditionalAndPromotedProperties(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public string $title; public function __construct(private int $id) {} }'
        );

        $this->assertCount(2, $classNode->properties);
        $this->assertSame('title', $classNode->properties[0]->name);
        $this->assertSame('id', $classNode->properties[1]->name);
        $this->assertSame('private', $classNode->properties[1]->visibility);
    }

    public function testCollectsProtectedAndPrivateMethodVisibility(): void
    {
        $classNode = $this->collect(
            <<<CODE
            <?php class Foo {
                protected function one(): void {}
                private function two(): void {}
            }
            CODE
        );

        $this->assertSame('protected', $classNode->methods[0]->visibility);
        $this->assertSame('private', $classNode->methods[1]->visibility);
    }

    public function testDetectsMissingReturnType(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar() { return "x"; } }');

        $this->assertCount(1, $classNode->methods);
        $this->assertFalse($classNode->methods[0]->hasReturnType);
    }

    public function testCollectsFunctionCalls(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { var_dump("x"); } }');

        $this->assertContains('var_dump', $classNode->functionCalls);
    }

    public function testCollectsBacktickOperatorAsShellExecCall(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): ?string { return `ls`; } }');

        $this->assertContains('shell_exec', $classNode->functionCalls);
    }

    public function testCollectsBacktickOperatorAsShellExecCallInNamespace(): void
    {
        $code      = <<<'PHP'
<?php
namespace App\Support;

class Foo {
    public function bar(string $directory): ?string {
        return `ls {$directory}`;
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertSame(['shell_exec'], $classNode->functionCalls);
    }

    public function testCollectsImportedFunctionCalls(): void
    {
        $code      = <<<'PHP'
<?php
namespace App\Support;

use function Vendor\debug;

class Foo {
    public function bar(): void {
        debug("x");
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('Vendor\debug', $classNode->functionCalls);
    }

    public function testResolvesAliasedImportedFunctionCallToOriginalName(): void
    {
        $code      = <<<'PHP'
<?php
namespace App;

use function Other\debug as log;

class Foo {
    public function run(): void {
        log("x");
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('Other\debug', $classNode->functionCalls);
        $this->assertNotContains('log', $classNode->functionCalls);
        $this->assertNotContains('App\log', $classNode->functionCalls);
    }

    public function testResolvesSameNamespaceFunctionCallCaseInsensitively(): void
    {
        $code      = <<<'PHP'
<?php
namespace App\Domain;

function Dangerous(): void
{
}

final class Service
{
    public function run(): void
    {
        dangerous();
    }
}
PHP;
        $classNode = $this->collect($code);

        // PHP function names are case-insensitive: dangerous() calls
        // App\Domain\Dangerous(), so the call resolves to the namespaced function.
        $this->assertSame(['App\Domain\dangerous'], $classNode->functionCalls);
        $this->assertTrue($classNode->callsFunction('App\Domain\Dangerous'));
    }

    public function testCollectsFallbackMarkerWhenNamespacedFunctionIsDeclaredInsideAnotherFunction(): void
    {
        $code      = <<<'PHP'
<?php
namespace App;

function boot(): void
{
    function strlen(string $value): int
    {
        return 999;
    }
}

final class Service
{
    public function run(): int
    {
        return strlen('abc');
    }
}
PHP;
        $classNode = $this->collect($code);

        // App\strlen only exists once boot() has run: until then strlen()
        // falls back to the global function, so the call stays a fallback
        // marker.
        $this->assertSame(['?App\strlen'], $classNode->functionCalls);
    }

    public function testCollectsFallbackMarkerWhenNamespacedFunctionIsDeclaredConditionally(): void
    {
        $code      = <<<'PHP_WRAP'
        <?php
        namespace App;
        
        if (PHP_VERSION_ID > 0) {
            function strlen(string $value): int
            {
                return 999;
            }
        }
        
        final class Service
        {
            public function run(): int
            {
                return strlen('abc');
            }
        }
        PHP_WRAP;
        $classNode = $this->collect($code);

        $this->assertSame(['?App\strlen'], $classNode->functionCalls);
    }

    public function testResolvesSameNamespaceFunctionCallDeclaredInsideDeclareBlock(): void
    {
        $code      = <<<'PHP'
<?php
namespace App;

declare(ticks=1) {
    function dangerous(): void
    {
    }
}

final class Service
{
    public function run(): void
    {
        dangerous();
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertSame(['App\dangerous'], $classNode->functionCalls);
    }

    public function testResolvesQualifiedCallViaNamespaceAlias(): void
    {
        $code      = <<<'PHP'
<?php
namespace App;

use Foo;

class Bar
{
    public function run()
    {
        return Foo\strlen('test');
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('Foo\strlen', $classNode->functionCalls);
        $this->assertNotContains('App\Foo\strlen', $classNode->functionCalls);
    }

    public function testCollectsNativeFunctionCallInsideNamespaceAsFallbackMarker(): void
    {
        $classNode = $this->collect(
            '<?php namespace App\Support; class Foo { public function bar(): int { return strlen("x"); } }'
        );

        $this->assertSame(['?App\Support\strlen'], $classNode->functionCalls);
    }

    public function testCollectsDeclaredNamespacedFunctionCalls(): void
    {
        $code      = <<<'PHP'
<?php
namespace App\Support;

class Foo {
    public function bar(): void {
        debug("x");
    }
}

function debug(string $value): void {}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('App\Support\debug', $classNode->functionCalls);
        $this->assertContains('App\Support\debug', $classNode->dependencies);
        $this->assertContains('App\Support\debug', $classNode->nonClassDependencies);
    }

    public function testCollectsUnresolvedFunctionCallInsideNamespaceAsFallbackMarker(): void
    {
        $classNode = $this->collect(
            '<?php namespace App\Support; class Foo { public function bar(): void { missing_function("x"); } }'
        );

        $this->assertSame(['?App\Support\missing_function'], $classNode->functionCalls);
    }

    public function testResolvesNamespacedFunctionCallWhenNameShadowsInternalFunction(): void
    {
        $code      = <<<'PHP'
<?php
namespace App;

function strlen(string $s)
{
    return 100;
}

class Bar
{
    public function run()
    {
        return strlen('test');
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('App\strlen', $classNode->functionCalls);
        $this->assertNotContains('strlen', $classNode->functionCalls);
    }

    public function testExplicitUseFunctionOverridesLocalNamespacedDefinition(): void
    {
        $code      = <<<'PHP'
<?php
namespace App;

use function strlen;

function strlen(string $s)
{
    return 100;
}

class Bar
{
    public function run()
    {
        return strlen('test');
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('strlen', $classNode->functionCalls);
        $this->assertNotContains('App\strlen', $classNode->functionCalls);
    }

    public function testCollectsSuperglobals(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { $x = $_GET["id"]; } }');

        $this->assertContains('$_GET', $classNode->superglobals);
    }

    public function testCollectsExitAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { exit(1); } }');

        $this->assertContains('exit', $classNode->languageConstructs);
        $this->assertNotContains('exit', $classNode->functionCalls);
    }

    public function testCollectsDieAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { die("error"); } }');

        $this->assertContains('die', $classNode->languageConstructs);
        $this->assertNotContains('die', $classNode->functionCalls);
    }

    public function testCollectsNamedArgumentExitAsLanguageConstruct(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function bar(): never { exit(status: 1); } }'
        );

        $this->assertContains('exit', $classNode->languageConstructs);
        $this->assertNotContains('exit', $classNode->functionCalls);
    }

    public function testCollectsNamedArgumentDieAsLanguageConstruct(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function bar(): never { die(status: 1); } }'
        );

        $this->assertContains('die', $classNode->languageConstructs);
        $this->assertNotContains('die', $classNode->functionCalls);
    }

    public function testCollectsUppercaseNamedArgumentExitAsLanguageConstruct(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function bar(): never { EXIT(status: 1); } }'
        );

        $this->assertContains('exit', $classNode->languageConstructs);
        $this->assertNotContains('EXIT', $classNode->functionCalls);
        $this->assertNotContains('exit', $classNode->functionCalls);
    }

    public function testDeduplicatesLanguageConstructs(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function bar(): void { exit(0); exit(1); } }'
        );

        $this->assertSame(['exit'], $classNode->languageConstructs);
    }

    public function testKeepsIncludeFamilyConstructsDistinct(): void
    {
        $classNode = $this->collect(
            '<?php class Foo { public function bar(): void {'
            . ' include "a.php"; include_once "b.php";'
            . ' require "c.php"; require_once "d.php"; } }'
        );

        $this->assertSame(
            ['include', 'include_once', 'require', 'require_once'],
            $classNode->languageConstructs
        );
    }

    public function testCollectsEchoAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { echo "hello"; } }');

        $this->assertContains('echo', $classNode->languageConstructs);
        $this->assertNotContains('echo', $classNode->functionCalls);
    }

    public function testCollectsPrintAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { print "hello"; } }');

        $this->assertContains('print', $classNode->languageConstructs);
        $this->assertNotContains('print', $classNode->functionCalls);
    }

    public function testCollectsIncludeAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { include "file.php"; } }');

        $this->assertContains('include', $classNode->languageConstructs);
    }

    public function testCollectsIncludeOnceAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { include_once "file.php"; } }');

        $this->assertContains('include_once', $classNode->languageConstructs);
    }

    public function testCollectsRequireAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { require "file.php"; } }');

        $this->assertContains('require', $classNode->languageConstructs);
    }

    public function testCollectsRequireOnceAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { require_once "file.php"; } }');

        $this->assertContains('require_once', $classNode->languageConstructs);
    }

    public function testCollectsIssetAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { $x = isset($y); } }');

        $this->assertContains('isset', $classNode->languageConstructs);
        $this->assertNotContains('isset', $classNode->functionCalls);
    }

    public function testCollectsEmptyAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { $x = empty($y); } }');

        $this->assertContains('empty', $classNode->languageConstructs);
        $this->assertNotContains('empty', $classNode->functionCalls);
    }

    public function testCollectsUnsetAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { unset($x); } }');

        $this->assertContains('unset', $classNode->languageConstructs);
        $this->assertNotContains('unset', $classNode->functionCalls);
    }

    public function testCollectsEvalAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { eval("echo 1;"); } }');

        $this->assertContains('eval', $classNode->languageConstructs);
        $this->assertNotContains('eval', $classNode->functionCalls);
    }

    public function testCollectsListAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { list($a, $b) = [1, 2]; } }');

        $this->assertContains('list', $classNode->languageConstructs);
    }

    public function testCollectsShortListDestructuringAsLanguageConstruct(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { [$a, $b] = [1, 2]; } }');

        $this->assertContains('list', $classNode->languageConstructs);
    }

    public function testEarlyReturnsPreserveChildNodeAnalysis(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            class Foo
            {
                public function run(): void
                {
                    if (isset($_GET['enabled'])) {
                        process(new \DateTimeImmutable());
                    }
                }
            }
            PHP);

        $this->assertSame(2, $classNode->methods[0]->cyclomaticComplexity);
        $this->assertContains('isset', $classNode->languageConstructs);
        $this->assertContains('$_GET', $classNode->superglobals);
        $this->assertContains('process', $classNode->functionCalls);
        $this->assertContains('DateTimeImmutable', $classNode->dependencies);
    }

    public function testCalculatesCyclomaticComplexity(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function bar(int $x): string {
        if ($x > 0) {
            return "positive";
        } elseif ($x < 0) {
            return "negative";
        } else {
            return "zero";
        }
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + if + elseif = 3
        $this->assertSame(3, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testCountsNullCoalescingAsCyclomaticComplexity(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            final class Foo
            {
                public function value(?string $a, ?string $b): string
                {
                    $a ??= 'a';

                    return $a ?? $b ?? 'b';
                }
            }
            PHP);

        // Base 1 + ??= + two ?? operators = 4.
        $this->assertSame(4, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testCountsNullsafeOperatorAsCyclomaticComplexity(): void
    {
        $classNode = $this->collect(<<<'PHP'
            <?php
            final class Foo
            {
                public function name(?User $user): ?string
                {
                    return $user?->profile()?->name;
                }
            }
            PHP);

        // Base 1 + two ?-> operators (method call + property fetch) = 3.
        $this->assertSame(3, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesNestedClosureBranchesIntoEnclosingMethodComplexity(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function simple(array $list): array {
        return array_filter($list, function ($x) {
            return $x > 0 && $x < 10;
        });
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + the closure's && = 2.
        $this->assertSame(2, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesArrowFunctionBranchesIntoEnclosingMethodComplexity(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function simple(array $list): array {
        return array_map(fn ($x) => $x > 0 ? 1 : 0, $list);
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + the arrow function's ternary = 2.
        $this->assertSame(2, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesMethodBranchesAndNestedClosureBranches(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function m($a, array $list): array {
        if ($a) {
            return array_filter($list, fn ($x) => $x > 0 && $x < 5);
        }

        return [];
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + own if + the closure's && = 3.
        $this->assertSame(3, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesAssignedClosureBranchesWithSubsequentMethodBranch(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function simple(array $list): array {
        $data = array_filter($list, function ($x) {
            return $x > 0 && $x < 10;
        });

        if ($data === []) {
            return [1];
        }

        return $data;
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + the closure's && + own if = 3.
        $this->assertSame(3, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesMultipleIfsInsideClosureIntoEnclosingMethodComplexity(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function simple(array $list): array {
        return array_filter($list, function ($x) {
            if ($x < 0) {
                return false;
            }

            if ($x > 100) {
                return false;
            }

            if ($x === 42) {
                return false;
            }

            return true;
        });
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + the closure's three ifs = 4.
        $this->assertSame(4, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesAnonymousClassMethodBranchesIntoEnclosingMethod(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function outer(): object {
        return new class {
            public function inner($x): int {
                if ($x) {
                    return 1;
                }

                return 0;
            }
        };
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + the anonymous class method's if = 2.
        $this->assertSame(2, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testAggregatesOwnAndAnonymousClassMethodBranchesWithoutDoubleCounting(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function outer($a): ?object {
        if ($a) {
            return new class {
                public function first($x): int {
                    if ($x) {
                        return 1;
                    }

                    return 0;
                }

                public function second($y): int {
                    if ($y) {
                        return 1;
                    }

                    return 0;
                }
            };
        }

        return null;
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + own if + first()'s if + second()'s if = 4, each counted once.
        $this->assertSame(4, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testCountsEachMatchArmAsComplexityBranch(): void
    {
        $code      = <<<'PHP'
<?php
class Foo {
    public function bar(int $x): string {
        return match ($x) {
            1 => 'a',
            2 => 'b',
            3 => 'c',
            default => 'd',
        };
    }
}
PHP;
        $classNode = $this->collect($code);

        // Base 1 + 4 match arms = 5.
        $this->assertSame(5, $classNode->methods[0]->cyclomaticComplexity);
    }

    public function testMatchAndEquivalentSwitchHaveEqualComplexity(): void
    {
        $matchCode  = <<<'PHP'
<?php
class Foo {
    public function bar(int $x): string {
        return match ($x) {
            1 => 'a',
            2 => 'b',
            default => 'c',
        };
    }
}
PHP;
        $switchCode = <<<'PHP'
<?php
class Foo {
    public function bar(int $x): string {
        switch ($x) {
            case 1:
                return 'a';
            case 2:
                return 'b';
            default:
                return 'c';
        }
    }
}
PHP;

        $this->assertSame(
            $this->collect($switchCode)->methods[0]->cyclomaticComplexity,
            $this->collect($matchCode)->methods[0]->cyclomaticComplexity,
        );
    }

    public function testCollectsDependencies(): void
    {
        $code      = <<<'PHP'
<?php
use DateTime;
use App\Domain\Order;

class Foo {}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('DateTime', $classNode->dependencies);
        $this->assertContains('App\Domain\Order', $classNode->dependencies);
    }

    public function testCollectsImportUsedOnlyInDocblockAsDependency(): void
    {
        // StructArmed does not read docblocks; it treats the `use` import itself as the
        // dependency, so a class imported solely for a `@param`/`@return`/`@var` annotation
        // is still collected — even though the symbol is never referenced in real code.
        $code      = <<<'PHP'
<?php
namespace App\Domain;

use App\Infrastructure\Persistence\OrderRepository;

class Foo
{
    /**
     * @param OrderRepository $repository
     */
    public function handle($repository): void
    {
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('App\Infrastructure\Persistence\OrderRepository', $classNode->dependencies);
    }

    public function testDoesNotShareImportsAcrossNamespaceBlocks(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
<?php

namespace App\First {
    use App\Infrastructure\Service;

    final class First {}
}

namespace App\Second {
    final class Second {}
}
PHP);

        $this->assertCount(2, $nodes);
        $this->assertContains('App\Infrastructure\Service', $nodes[0]->dependencies);
        $this->assertNotContains('App\Infrastructure\Service', $nodes[1]->dependencies);
    }

    public function testDoesNotShareNamespaceImportsOrFullyQualifiedDependenciesAcrossNamespaceBlocks(): void
    {
        $nodes = $this->collectNodes(<<<'PHP'
<?php

namespace App\First {
    use App\Infrastructure;

    final class First
    {
        public function __construct(
            private Infrastructure\Service $service,
            private \App\Infrastructure\Repository $repository,
        ) {
        }
    }
}

namespace App\Second {
    final class Second {}
}
PHP);

        $this->assertCount(2, $nodes);
        $this->assertContains('App\Infrastructure', $nodes[0]->dependencies);
        $this->assertContains('App\Infrastructure\Service', $nodes[0]->dependencies);
        $this->assertContains('App\Infrastructure\Repository', $nodes[0]->dependencies);
        $this->assertNotContains('App\Infrastructure', $nodes[1]->dependencies);
        $this->assertNotContains('App\Infrastructure\Service', $nodes[1]->dependencies);
        $this->assertNotContains('App\Infrastructure\Repository', $nodes[1]->dependencies);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function groupedImportDependencyProvider(): iterable
    {
        yield 'class imports' => [
            <<<'PHP'
<?php
namespace App\Domain;

use App\Infrastructure\{Bar, Baz};

class Foo
{
    public function __construct(private Bar $bar, private Baz $baz)
    {
    }
}
PHP,
            [
                'App\Infrastructure\Bar',
                'App\Infrastructure\Baz',
            ],
        ];

        yield 'constant imports' => [
            <<<'PHP'
<?php
namespace App\Domain;

use const App\Infrastructure\Config\{FEATURE_ENABLED, OTHER_FLAG};

class Foo
{
    public function isEnabled(): bool
    {
        return FEATURE_ENABLED && OTHER_FLAG;
    }
}
PHP,
            [
                'App\Infrastructure\Config\FEATURE_ENABLED',
                'App\Infrastructure\Config\OTHER_FLAG',
            ],
        ];

        yield 'function imports' => [
            <<<'PHP'
<?php
namespace App\Domain;

use function App\Infrastructure\Support\{debug, trace};

class Foo
{
    public function run(): void
    {
        debug();
        trace();
    }
}
PHP,
            [
                'App\Infrastructure\Support\debug',
                'App\Infrastructure\Support\trace',
            ],
        ];
    }

    /**
     * @param list<string> $expectedDependencies
     */
    #[DataProvider('groupedImportDependencyProvider')]
    public function testCollectsGroupedImportedUsageAsDependenciesWithoutShortNames(
        string $code,
        array $expectedDependencies
    ): void {
        $classNode = $this->collect($code);

        $this->assertSame($expectedDependencies, $classNode->dependencies);
    }

    public function testCollectsImportedConstantUsageAsDependency(): void
    {
        $code      = <<<'PHP'
<?php
namespace App\Domain;

use const App\Infrastructure\Config\FEATURE_ENABLED;

class Foo
{
    public function isEnabled(): bool
    {
        return FEATURE_ENABLED;
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('App\Infrastructure\Config\FEATURE_ENABLED', $classNode->dependencies);
    }

    public function testCollectsConstantFetchesApartFromDependencies(): void
    {
        $classNode = $this->collect(
            <<<'PHP_WRAP'
            <?php

            namespace App\Domain;

            use const App\Infrastructure\Config\FEATURE_ENABLED;

            class Foo
            {
                public const SEPARATOR = PHP_EOL;

                public function bar(?int $limit = null): bool
                {
                    new \STDIN();
                    \STDOUT();

                    return $limit === \PHP_INT_MAX || FEATURE_ENABLED || true || false;
                }
            }
            PHP_WRAP
        );

        // An unqualified fetch in a namespace is the namespaced constant when
        // it exists and the global one otherwise, so both are collected; true,
        // false, and null are keywords, and a class-like or function named
        // like a constant is not a fetch.
        $this->assertSame(
            ['App\Domain\PHP_EOL', 'PHP_EOL', 'PHP_INT_MAX', 'App\Infrastructure\Config\FEATURE_ENABLED'],
            $classNode->constantFetches
        );
        $this->assertNotContains('PHP_EOL', $classNode->dependencies);
    }

    public function testCollectsUnqualifiedConstantFetchOfSameNamespaceConstant(): void
    {
        $classNode = $this->collect(
            <<<'PHP'
            <?php

            namespace Vendor\Config;

            const DEBUG = true;

            class Foo
            {
                public function run(): bool
                {
                    return DEBUG;
                }
            }
            PHP
        );

        $this->assertTrue($classNode->usesConstant('Vendor\Config\DEBUG'));
        $this->assertTrue($classNode->usesConstant('DEBUG'));
    }

    public function testCollectsFullyQualifiedDependencies(): void
    {
        $classNode = $this->collect('<?php class Foo { public function bar(): void { new \DateTimeImmutable(); } }');

        $this->assertContains('DateTimeImmutable', $classNode->dependencies);
    }

    public function testShortNameExtraction(): void
    {
        $classNode = $this->collect('<?php namespace App\Domain; final class OrderEntity {}');

        $this->assertSame('App\Domain\OrderEntity', $classNode->className);
        $this->assertSame('OrderEntity', $classNode->shortName());
    }

    public function testCollectsDependencyForCurrentNamespace(): void
    {
        $code      = <<<'PHP'
<?php

namespace App\SomeSub;

class Foo
{
    public function bar(): void
    {
        echo Bar::class;
    }
}
PHP;
        $classNode = $this->collect($code);

        $this->assertContains('App\SomeSub\Bar', $classNode->dependencies);
    }

    public function testDoesNotCollectFullyQualifiedTrueFalseNullAsDependencies(): void
    {
        $classNode = $this->collect(
            <<<'PHP'
            <?php
            class Foo {
                public function bar(): void {
                    $a = \true;
                    $b = \false;
                    $c = \null;
                    new \DateTimeImmutable();
                }
            }
            PHP
        );

        $this->assertNotContains('true', $classNode->dependencies);
        $this->assertNotContains('false', $classNode->dependencies);
        $this->assertNotContains('null', $classNode->dependencies);
        $this->assertContains('DateTimeImmutable', $classNode->dependencies);
    }

    public function testIgnoresClassMethodNodesOutsideTrackedClassLike(): void
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver);
        $classMethod           = new ClassMethod('orphan');

        $analysisNodeCollector->setCurrentFile('/fake/path/Foo.php');

        $analysisNodeCollector->enterNode($classMethod);
        $analysisNodeCollector->leaveNode($classMethod);

        $this->assertSame([], $analysisNodeCollector->getClassNodes());
    }

    public function testIgnoresMemberNodesOutsideTrackedClassLike(): void
    {
        $pathLayerResolver     = new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH);
        $analysisNodeCollector = new AnalysisNodeCollector($pathLayerResolver, withSignatures: true);
        $property              = new Property(Modifiers::PUBLIC, [new PropertyItem('orphan')]);
        $enumCase              = new EnumCase('Orphan');

        $analysisNodeCollector->setCurrentFile('/fake/path/Foo.php');

        $analysisNodeCollector->enterNode($property);
        $analysisNodeCollector->leaveNode($property);
        $analysisNodeCollector->enterNode(new ClassConst([new Const_('ORPHAN', new Int_(1))]));
        $analysisNodeCollector->enterNode(new TraitUse([new Name('OrphanTrait')]));
        $analysisNodeCollector->enterNode($enumCase);
        $analysisNodeCollector->leaveNode($enumCase);

        $this->assertSame([], $analysisNodeCollector->getClassNodes());
        $this->assertSame([], $analysisNodeCollector->getAnonymousClassNodes());
    }
}
