<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ConstantNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\PropertyNode;
use Boundwize\StructArmed\Rule\Rules\Class_\MaxInterfaceMethodCountRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;

#[CoversClass(MaxInterfaceMethodCountRule::class)]
final class MaxInterfaceMethodCountRuleTest extends TestCase
{
    public function testPassesForEmptyInterface(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 0);
        $classNode                   = $this->makeNode([]);

        $this->assertTrue($maxInterfaceMethodCountRule->appliesTo($classNode));
        $this->assertNotInstanceOf(RuleViolation::class, $maxInterfaceMethodCountRule->evaluate($classNode));
    }

    public function testPassesBelowAndAtTheMaximum(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 2);

        $this->assertNotInstanceOf(
            RuleViolation::class,
            $maxInterfaceMethodCountRule->evaluate($this->makeNode(['find']))
        );
        $this->assertNotInstanceOf(
            RuleViolation::class,
            $maxInterfaceMethodCountRule->evaluate($this->makeNode(['find', 'save']))
        );
    }

    public function testViolatesAboveTheMaximumAtTheInterfaceDeclaration(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 2);

        $violation = $maxInterfaceMethodCountRule->evaluate($this->makeNode(['find', 'save', 'remove']));

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame(
            'Interface [App\Repository\UserRepositoryInterface] has 3 methods, maximum allowed is 2',
            $violation->message
        );
        $this->assertSame(5, $violation->line);
        $this->assertSame('/fake.php', $violation->file);
        $this->assertSame('App\Repository\UserRepositoryInterface', $violation->className);
        $this->assertSame('Source', $violation->layer);
    }

    public function testDoesNotCountMethodsOfExtendedInterfaces(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 1);

        // An aggregate of one or several interfaces only carries the methods it declares itself
        foreach ([['App\Reader'], ['App\Reader', 'App\Writer']] as $interfaceExtends) {
            $this->assertNotInstanceOf(
                RuleViolation::class,
                $maxInterfaceMethodCountRule->evaluate($this->makeNode(['find'], interfaceExtends: $interfaceExtends))
            );
        }
    }

    public function testDoesNotCountConstantsOrProperties(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 1);
        $classNode                   = $this->makeNode(
            ['find'],
            constants: [new ConstantNode('LIMIT', 'public', true, 6), new ConstantNode('OFFSET', 'public', true, 7)],
            properties: [new PropertyNode('name', 'public', true, 8), new PropertyNode('id', 'public', true, 9)],
        );

        $this->assertNotInstanceOf(RuleViolation::class, $maxInterfaceMethodCountRule->evaluate($classNode));
    }

    public function testSkipsNonInterfaceDeclarations(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 0);

        $this->assertFalse($maxInterfaceMethodCountRule->appliesTo($this->makeNode(['find'], isInterface: false)));
        $this->assertFalse(
            $maxInterfaceMethodCountRule->appliesTo($this->makeNode(['find'], isInterface: false, isTrait: true))
        );
        $this->assertFalse(
            $maxInterfaceMethodCountRule->appliesTo($this->makeNode(['find'], isInterface: false, isEnum: true))
        );
    }

    public function testSkipsInterfaceOutsideTheConfiguredLayer(): void
    {
        $maxInterfaceMethodCountRule = new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 0);

        $this->assertFalse($maxInterfaceMethodCountRule->appliesTo($this->makeNode(['find'], layer: 'Other')));
        $this->assertFalse($maxInterfaceMethodCountRule->appliesTo($this->makeNode(['find'], layer: null)));
    }

    /**
     * @param list<string>       $methodNames
     * @param list<string>       $interfaceExtends
     * @param list<ConstantNode> $constants
     * @param list<PropertyNode> $properties
     */
    private function makeNode(
        array $methodNames,
        ?string $layer = 'Source',
        bool $isInterface = true,
        bool $isTrait = false,
        bool $isEnum = false,
        array $interfaceExtends = [],
        array $constants = [],
        array $properties = [],
    ): ClassNode {
        return new ClassNode(
            className:        'App\Repository\UserRepositoryInterface',
            file:             '/fake.php',
            line:             5,
            layer:            $layer,
            extends:          null,
            isAbstract:       false,
            isFinal:          false,
            isInterface:      $isInterface,
            isReadonly:       false,
            isTrait:          $isTrait,
            methods:          array_map(
                static fn (string $name): MethodNode => new MethodNode($name, 'public', true, false, 0, 1, 1),
                $methodNames
            ),
            constants:        $constants,
            properties:       $properties,
            isEnum:           $isEnum,
            interfaceExtends: $interfaceExtends,
            parentInterfaces: $interfaceExtends,
        );
    }
}
