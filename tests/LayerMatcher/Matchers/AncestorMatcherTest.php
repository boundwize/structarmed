<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\LayerMatcher\Matchers;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\LayerMatcher\Matchers\AncestorMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AncestorMatcher::class)]
final class AncestorMatcherTest extends TestCase
{
    /**
     * @param list<string> $implements
     * @param list<string> $interfaceExtends
     * @param list<string> $parentClasses
     * @param list<string> $parentInterfaces
     */
    #[DataProvider('provideClassNodes')]
    public function testMatchesAncestor(
        bool $expected,
        string $ancestor,
        string $className = 'Acme\Subject',
        ?string $extends = null,
        array $implements = [],
        array $interfaceExtends = [],
        array $parentClasses = [],
        array $parentInterfaces = [],
        bool $isEnum = false,
    ): void {
        $classNode = new ClassNode(
            className:        $className,
            file:             '/src/Subject.php',
            line:             1,
            layer:            null,
            extends:          $extends,
            isAbstract:       false,
            isFinal:          false,
            isInterface:      $interfaceExtends !== [],
            isReadonly:       false,
            implements:       $implements,
            isEnum:           $isEnum,
            interfaceExtends: $interfaceExtends,
            parentClasses:    $parentClasses,
            parentInterfaces: $parentInterfaces,
        );

        $this->assertSame($expected, (new AncestorMatcher($ancestor))->matches($classNode));
    }

    /**
     * @param list<string> $ancestors
     */
    #[DataProvider('provideAncestorLists')]
    public function testMatchesAnyOfMultipleAncestors(bool $expected, array $ancestors): void
    {
        $classNode = new ClassNode(
            className:   'Acme\Subject',
            file:        '/src/Subject.php',
            line:        1,
            layer:       null,
            extends:     'Acme\Pivot',
            isAbstract:  false,
            isFinal:     false,
            isInterface: false,
            isReadonly:  false,
            implements:  ['Acme\Repository'],
        );

        $this->assertSame($expected, (new AncestorMatcher(...$ancestors))->matches($classNode));
        $anonymousClassNode = new AnonymousClassNode(
            '/src/Subject.php',
            1,
            'Acme\Pivot',
            implements: ['Acme\Repository'],
        );
        $this->assertSame($expected, (new AncestorMatcher(...$ancestors))->matches($anonymousClassNode));
    }

    /**
     * @return iterable<string, array{expected: bool, ancestors: list<string>}>
     */
    public static function provideAncestorLists(): iterable
    {
        yield 'first ancestor matches' => [
            'expected'  => true,
            'ancestors' => ['Acme\Pivot', 'Acme\Model'],
        ];
        yield 'last ancestor matches' => [
            'expected'  => true,
            'ancestors' => ['Acme\Model', 'Acme\Command', 'Acme\Pivot'],
        ];
        yield 'class and interface ancestors mixed' => [
            'expected'  => true,
            'ancestors' => ['Acme\Model', 'Acme\Repository'],
        ];
        yield 'no ancestor matches' => [
            'expected'  => false,
            'ancestors' => ['Acme\Model', 'Acme\Command'],
        ];
        yield 'no ancestors given' => [
            'expected'  => false,
            'ancestors' => [],
        ];
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function provideClassNodes(): iterable
    {
        yield 'direct parent class' => [
            'expected' => true,
            'ancestor' => 'Acme\Model',
            'extends'  => 'Acme\Model',
        ];
        yield 'transitive parent class' => [
            'expected'      => true,
            'ancestor'      => 'Acme\Model',
            'extends'       => 'Acme\User',
            'parentClasses' => ['Acme\User', 'Acme\Model'],
        ];
        yield 'directly implemented interface' => [
            'expected'   => true,
            'ancestor'   => 'Acme\Repository',
            'implements' => ['Acme\Repository'],
        ];
        yield 'interface implemented by a parent class' => [
            'expected'         => true,
            'ancestor'         => 'Acme\Repository',
            'extends'          => 'Acme\BaseRepository',
            'parentClasses'    => ['Acme\BaseRepository'],
            'parentInterfaces' => ['Acme\Repository'],
        ];
        yield 'interface extending the interface' => [
            'expected'         => true,
            'ancestor'         => 'Acme\Repository',
            'interfaceExtends' => ['Acme\Repository'],
        ];
        yield 'interface extending it through another interface' => [
            'expected'         => true,
            'ancestor'         => 'Acme\Repository',
            'interfaceExtends' => ['Acme\CachedRepository'],
            'parentInterfaces' => ['Acme\CachedRepository', 'Acme\Repository'],
        ];
        yield 'implicit enum interface' => [
            'expected' => true,
            'ancestor' => 'UnitEnum',
            'isEnum'   => true,
        ];
        yield 'leading backslash and other case' => [
            'expected' => true,
            'ancestor' => '\acme\MODEL',
            'extends'  => 'Acme\Model',
        ];
        yield 'the ancestor itself' => [
            'expected'  => false,
            'ancestor'  => 'Acme\Model',
            'className' => 'Acme\Model',
        ];
        yield 'unrelated class' => [
            'expected'   => false,
            'ancestor'   => 'Acme\Model',
            'extends'    => 'Acme\Other',
            'implements' => ['Acme\Repository'],
        ];
    }
}
