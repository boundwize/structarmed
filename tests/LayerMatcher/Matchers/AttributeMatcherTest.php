<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\LayerMatcher\Matchers;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\LayerMatcher\Matchers\AttributeMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AttributeMatcher::class)]
#[CoversClass(ClassNode::class)]
final class AttributeMatcherTest extends TestCase
{
    /**
     * @param list<string> $matcherAttributes
     * @param list<string> $classAttributes
     */
    #[DataProvider('provideAttributes')]
    public function testMatchesAttribute(bool $expected, array $matcherAttributes, array $classAttributes): void
    {
        $classNode = new ClassNode(
            className:     'Acme\Subject',
            file:          '/src/Subject.php',
            line:          1,
            layer:         null,
            extends:       'Acme\Exported',
            isAbstract:    false,
            isFinal:       false,
            isInterface:   false,
            isReadonly:    false,
            dependencies:  ['Acme\Exported', 'Acme\Marker'],
            implements:    ['Acme\Exported'],
            parentClasses: ['Acme\Exported'],
            attributes:    $classAttributes,
        );

        $nodes = [
            $classNode,
            new FunctionNode('Acme\subject', '/src/Subject.php', 1, null, attributes: $classAttributes),
            new AnonymousClassNode('/src/Subject.php', 1, 'Acme\Exported', attributes: $classAttributes),
            new AnonymousFunctionNode('/src/Subject.php', 1, null, attributes: $classAttributes),
            new AnonymousFunctionNode('/src/Subject.php', 1, null, isArrowFunction: true, attributes: $classAttributes),
        ];

        foreach ($nodes as $node) {
            $this->assertSame($expected, (new AttributeMatcher(...$matcherAttributes))->matches($node));
        }
    }

    /**
     * @return iterable<string, array{expected: bool, matcherAttributes: list<string>, classAttributes: list<string>}>
     */
    public static function provideAttributes(): iterable
    {
        yield 'the only attribute' => [
            'expected'          => true,
            'matcherAttributes' => ['Acme\Exported'],
            'classAttributes'   => ['Acme\Exported'],
        ];
        yield 'one of several attributes on the class' => [
            'expected'          => true,
            'matcherAttributes' => ['Acme\Exported'],
            'classAttributes'   => ['Acme\Marker', 'Acme\Exported'],
        ];
        yield 'last of several given attributes' => [
            'expected'          => true,
            'matcherAttributes' => ['Acme\PublicApi', 'Acme\Exported'],
            'classAttributes'   => ['Acme\Exported'],
        ];
        yield 'leading backslash and other case' => [
            'expected'          => true,
            'matcherAttributes' => ['\acme\EXPORTED'],
            'classAttributes'   => ['Acme\Exported'],
        ];
        yield 'another attribute' => [
            'expected'          => false,
            'matcherAttributes' => ['Acme\Exported'],
            'classAttributes'   => ['Acme\Marker'],
        ];
        yield 'same name only as parent, interface and dependency' => [
            'expected'          => false,
            'matcherAttributes' => ['Acme\Exported'],
            'classAttributes'   => [],
        ];
        yield 'no attributes given' => [
            'expected'          => false,
            'matcherAttributes' => [],
            'classAttributes'   => ['Acme\Exported'],
        ];
    }
}
