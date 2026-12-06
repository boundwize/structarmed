<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Rule\Rules\Class_\MaxExposedMethodCountRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;

#[CoversClass(MaxExposedMethodCountRule::class)]
final class MaxExposedMethodCountRuleTest extends TestCase
{
    public function testPassesForEmptyClass(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 0);
        $classNode                 = $this->makeNode([]);

        $this->assertTrue($maxExposedMethodCountRule->appliesTo($classNode));
        $this->assertNotInstanceOf(RuleViolation::class, $maxExposedMethodCountRule->evaluate($classNode));
    }

    public function testPassesBelowAndAtTheMaximum(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 3);

        $this->assertNotInstanceOf(
            RuleViolation::class,
            $maxExposedMethodCountRule->evaluate($this->makeNode(['one', 'two']))
        );
        $this->assertNotInstanceOf(
            RuleViolation::class,
            $maxExposedMethodCountRule->evaluate($this->makeNode(['one', 'two', 'three']))
        );
    }

    public function testViolatesAboveTheMaximumAtTheClassDeclaration(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 3);

        $violation = $maxExposedMethodCountRule->evaluate($this->makeNode(['one', 'two', 'three', 'four']));

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame(
            'Class [App\Service\UserService] has 4 public and protected methods, maximum allowed is 3',
            $violation->message
        );
        $this->assertSame(7, $violation->line);
        $this->assertSame('/fake.php', $violation->file);
        $this->assertSame('App\Service\UserService', $violation->className);
        $this->assertSame('Source', $violation->layer);
    }

    public function testCountsPublicAndProtectedConstructorMagicAndStaticMethods(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 4);
        $classNode                 = $this->makeNode([], methods: [
            new MethodNode('__construct', 'public', false, false, 0, 1, 3, isMagic: true),
            new MethodNode('__toString', 'public', true, false, 0, 1, 3, isMagic: true),
            new MethodNode('create', 'public', true, true, 0, 1, 3),
            new MethodNode('handle', 'public', true, false, 0, 1, 3),
            new MethodNode('guard', 'protected', true, false, 0, 1, 3),
            new MethodNode('normalise', 'private', true, false, 0, 1, 3),
        ]);

        $violation = $maxExposedMethodCountRule->evaluate($classNode);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame(
            'Class [App\Service\UserService] has 5 public and protected methods, maximum allowed is 4',
            $violation->message
        );
    }

    public function testDoesNotCountPrivateMethods(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 1);
        $classNode                 = $this->makeNode([], methods: [
            new MethodNode('handle', 'public', true, false, 0, 1, 3),
            new MethodNode('__construct', 'private', false, false, 0, 1, 3, isMagic: true),
            new MethodNode('normalise', 'private', true, false, 0, 1, 3),
            new MethodNode('build', 'private', true, true, 0, 1, 3),
        ]);

        $this->assertNotInstanceOf(RuleViolation::class, $maxExposedMethodCountRule->evaluate($classNode));
    }

    public function testAppliesToAbstractAndFinalClasses(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 1);

        foreach ([[true, false], [false, true]] as [$isAbstract, $isFinal]) {
            $classNode = $this->makeNode(['one', 'two'], isAbstract: $isAbstract, isFinal: $isFinal);

            $this->assertTrue($maxExposedMethodCountRule->appliesTo($classNode));
            $this->assertInstanceOf(RuleViolation::class, $maxExposedMethodCountRule->evaluate($classNode));
        }
    }

    public function testDoesNotCountInheritedOrTraitMethods(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 1);

        // Only the declared method is on the node: the parent's and the trait's are not
        $classNode = $this->makeNode(['one'], extends: 'App\Service\BaseService', traits: ['App\Service\Helpers']);

        $this->assertNotInstanceOf(RuleViolation::class, $maxExposedMethodCountRule->evaluate($classNode));
    }

    public function testSkipsInterfacesTraitsAndEnums(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 0);

        $this->assertFalse($maxExposedMethodCountRule->appliesTo($this->makeNode(['one'], isInterface: true)));
        $this->assertFalse($maxExposedMethodCountRule->appliesTo($this->makeNode(['one'], isTrait: true)));
        $this->assertFalse($maxExposedMethodCountRule->appliesTo($this->makeNode(['one'], isEnum: true)));
    }

    public function testSkipsClassOutsideTheConfiguredLayer(): void
    {
        $maxExposedMethodCountRule = new MaxExposedMethodCountRule(layer: 'Source', maxCount: 0);

        $this->assertFalse($maxExposedMethodCountRule->appliesTo($this->makeNode(['one'], layer: 'Other')));
        $this->assertFalse($maxExposedMethodCountRule->appliesTo($this->makeNode(['one'], layer: null)));
    }

    /**
     * @param list<string>          $methodNames
     * @param list<MethodNode>|null $methods
     * @param list<string>          $traits
     */
    private function makeNode(
        array $methodNames,
        ?string $layer = 'Source',
        ?array $methods = null,
        bool $isAbstract = false,
        bool $isFinal = false,
        bool $isInterface = false,
        bool $isTrait = false,
        bool $isEnum = false,
        ?string $extends = null,
        array $traits = [],
    ): ClassNode {
        return new ClassNode(
            className:   'App\Service\UserService',
            file:        '/fake.php',
            line:        7,
            layer:       $layer,
            extends:     $extends,
            isAbstract:  $isAbstract,
            isFinal:     $isFinal,
            isInterface: $isInterface,
            isReadonly:  false,
            isTrait:     $isTrait,
            traits:      $traits,
            methods:     $methods ?? array_map(
                static fn (string $name): MethodNode => new MethodNode($name, 'public', true, false, 0, 1, 3),
                $methodNames
            ),
            isEnum:      $isEnum,
        );
    }
}
