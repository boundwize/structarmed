<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\NodeConcern;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ClassSignature;
use Boundwize\StructArmed\Analyser\ConstantNode;
use Boundwize\StructArmed\Analyser\EnumCaseNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\NodeConcern\PropertyUnserializeTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;
use Boundwize\StructArmed\Analyser\PropertyNode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_values;
use function serialize;
use function unserialize;

#[CoversClass(SharedStrings::class)]
#[CoversTrait(PropertyUnserializeTrait::class)]
final class PropertyUnserializeTraitTest extends TestCase
{
    /**
     * The worker payload carries every node kind, nested members included, so
     * each one must survive serialize() and come back equal property by property.
     */
    #[DataProvider('nodes')]
    public function testNodeSurvivesSerializeRoundTrip(object $node): void
    {
        $copy = unserialize(serialize($node));

        $this->assertInstanceOf($node::class, $copy);
        $this->assertEquals($node, $copy);
    }

    #[DataProvider('nodes')]
    public function testNodeSurvivesSerializeRoundTripWhileStringsAreShared(object $node): void
    {
        SharedStrings::start();

        try {
            $copy = unserialize(serialize([$node, $node, clone $node]));
        } finally {
            SharedStrings::stop();
        }

        $this->assertEquals([$node, $node, $node], $copy);
    }

    public function testSharedStringsAreKeptOnceAcrossNodes(): void
    {
        $data = serialize(new FunctionNode(
            functionName: 'App\format',
            file: '/src/functions.php',
            line: 3,
            layer: 'Support',
            dependencies: ['App\Money', 'App\LIMIT'],
        ));

        SharedStrings::start();

        try {
            unserialize($data);
            $strings = SharedStrings::$strings;
            unserialize($data);

            $this->assertEqualsCanonicalizing(
                ['App\format', '/src/functions.php', 'Support', 'App\Money', 'App\LIMIT'],
                array_values($strings ?? [])
            );
            $this->assertSame($strings, SharedStrings::$strings);
        } finally {
            SharedStrings::stop();
        }

        unserialize($data);

        $this->assertNull(SharedStrings::$strings);
    }

    public function testStringListsAreSharedAcrossWorkerResults(): void
    {
        $node           = new FunctionNode(
            functionName: 'App\format',
            file: '/src/functions.php',
            line: 3,
            layer: null,
            dependencies: ['id', 'lock'],
            functionCalls: ["id\0lock"],
        );
        $nullPairFirst  = new FunctionNode(
            functionName: 'App\first',
            file: '/src/functions.php',
            line: 4,
            layer: null,
            dependencies: ["a\0b", 'c'],
        );
        $nullPairSecond = new FunctionNode(
            functionName: 'App\second',
            file: '/src/functions.php',
            line: 5,
            layer: null,
            dependencies: ['a', "b\0c"],
        );
        $longListNode   = new FunctionNode(
            functionName: 'App\long',
            file: '/src/functions.php',
            line: 6,
            layer: null,
            dependencies: ['one', 'two', 'three'],
            functionCalls: ['one', 'two', 'three'],
        );
        $data           = serialize($node);
        $nullFirstData  = serialize($nullPairFirst);
        $nullSecondData = serialize($nullPairSecond);
        $longData       = serialize($longListNode);

        SharedStrings::start();

        try {
            /** @var FunctionNode $first */
            $first = unserialize($data);
            /** @var FunctionNode $second */
            $second = unserialize($data);
            /** @var FunctionNode $firstNull */
            $firstNull = unserialize($nullFirstData);
            /** @var FunctionNode $secondNull */
            $secondNull = unserialize($nullSecondData);
            /** @var FunctionNode $longCopy */
            $longCopy = unserialize($longData);

            $this->assertEquals($node, $first);
            $this->assertSame(["id\0lock" => ["id\0lock"]], SharedStrings::$singleLists);
            $this->assertSame(
                [
                    "id\0lock" => ['id', 'lock'],
                    "a\0b\0c"  => ['a', "b\0c"],
                ],
                SharedStrings::$pairLists
            );
            $this->assertEquals($node, $second);
            $this->assertEquals($nullPairFirst, $firstNull);
            $this->assertEquals($nullPairSecond, $secondNull);
            $this->assertEquals($longListNode, $longCopy);

            $first->functionCalls[]    = 'trim';
            $longCopy->functionCalls[] = 'trim';
            $this->assertEquals($node, $second);
            $this->assertSame(['one', 'two', 'three'], $longCopy->dependencies);
        } finally {
            SharedStrings::stop();
        }

        $this->assertSame([], SharedStrings::$singleLists);
        $this->assertSame([], SharedStrings::$pairLists);
        $this->assertEquals($node, unserialize($data));
        $this->assertSame([], SharedStrings::$singleLists);
        $this->assertSame([], SharedStrings::$pairLists);
    }

    public function testMethodNodeSharesParameterListsWithoutNullByteCollisions(): void
    {
        $single     = new MethodNode('set', 'public', true, false, 1, 1, 3, true, 1, false, ['id']);
        $pairFirst  = new MethodNode('setA', 'public', true, false, 2, 1, 3, true, 2, false, ["a\0b", 'c']);
        $pairSecond = new MethodNode('setB', 'public', true, false, 2, 1, 3, true, 3, false, ['a', "b\0c"]);
        $long       = new MethodNode('setAll', 'public', true, false, 3, 1, 3, true, 4, false, ['a', 'b', 'c']);

        $singleData = serialize($single);
        $firstData  = serialize($pairFirst);
        $secondData = serialize($pairSecond);
        $longData   = serialize($long);

        SharedStrings::start();

        try {
            $this->assertEquals($single, unserialize($singleData));
            $this->assertEquals($pairFirst, unserialize($firstData));
            $this->assertEquals($pairSecond, unserialize($secondData));
            $this->assertEquals($long, unserialize($longData));
            $this->assertSame(['id' => ['id']], SharedStrings::$singleLists);
            $this->assertSame(["a\0b\0c" => ['a', "b\0c"]], SharedStrings::$pairLists);
        } finally {
            SharedStrings::stop();
        }

        $this->assertSame([], SharedStrings::$singleLists);
        $this->assertSame([], SharedStrings::$pairLists);
        $this->assertEquals($single, unserialize($singleData));
        $this->assertEquals($pairFirst, unserialize($firstData));
        $this->assertEquals($long, unserialize($longData));
    }

    /** @return iterable<string, array{object}> */
    public static function nodes(): iterable
    {
        yield 'method' => [
            new MethodNode('handle', 'protected', true, true, 2, 3, 12, true, 7, false, ['id', 'lock']),
        ];
        yield 'property' => [new PropertyNode('name', 'private', true, 4)];
        yield 'constant' => [new ConstantNode('LIMIT', 'public', true, 3)];
        yield 'class signature' => [
            new ClassSignature('App\Domain\Money', 'value', ClassSignature::PROPERTY, 'private', 3),
        ];
        yield 'enum case' => [new EnumCaseNode('Active', 5, 'active')];
        yield 'class' => [
            new ClassNode(
                className: 'App\Domain\Order',
                file: '/src/Domain/Order.php',
                line: 5,
                layer: 'Domain',
                extends: 'App\Domain\AggregateRoot',
                isAbstract: false,
                isFinal: true,
                isInterface: false,
                isReadonly: false,
                dependencies: ['App\Domain\Money', 'App\Domain\OrderLine'],
                implements: ['JsonSerializable'],
                traits: ['App\Domain\HasEvents'],
                methods: [new MethodNode('total', 'public', true, false, 0, 2, 6, true, 12)],
                constants: [new ConstantNode('STATUS_NEW', 'public', true, 7)],
                properties: [new PropertyNode('lines', 'private', true, 9)],
                functionCalls: ['array_sum'],
                superglobals: ['$_SERVER'],
                languageConstructs: ['exit'],
                layers: ['Domain', 'Core'],
                enumCases: [new EnumCaseNode('Draft', 8, 'draft')],
                nonClassDependencies: ['App\Domain\helper'],
                constantFetches: ['PHP_EOL'],
                signatures: [
                    new ClassSignature('App\Domain\Money', 'run', ClassSignature::METHOD, 'public', 12),
                ],
            ),
        ];
        yield 'function' => [
            new FunctionNode(
                functionName: 'App\Support\format',
                file: '/src/Support/functions.php',
                line: 3,
                layer: 'Support',
                hasReturnType: true,
                paramCount: 1,
                cyclomaticComplexity: 2,
                lineCount: 8,
                dependencies: ['App\Support\Formatter'],
                functionCalls: ['sprintf'],
                layers: ['Support'],
                isReferenced: true,
            ),
        ];
        yield 'anonymous class' => [
            new AnonymousClassNode(
                file: '/src/Infrastructure/Clock.php',
                line: 14,
                extends: null,
                implements: ['App\Domain\Clock'],
                layer: 'Infrastructure',
                enclosingClassName: 'App\Infrastructure\ClockFactory',
                layers: ['Infrastructure'],
                dependencies: ['DateTimeImmutable'],
                methods: [new MethodNode('now', 'public', true, false, 0, 1, 3, true, 16)],
            ),
        ];
        yield 'anonymous function' => [
            new AnonymousFunctionNode(
                file: '/src/Infrastructure/ClockFactory.php',
                line: 20,
                layer: 'Infrastructure',
                isArrowFunction: true,
                isStatic: true,
                enclosingClassName: 'App\Infrastructure\ClockFactory',
                enclosingFunctionName: 'create',
                paramCount: 1,
                dependencies: ['DateTimeImmutable'],
                layers: ['Infrastructure'],
            ),
        ];
    }
}
