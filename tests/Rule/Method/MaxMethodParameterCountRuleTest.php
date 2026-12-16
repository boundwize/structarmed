<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Method;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodParameterCountRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;

#[CoversClass(MaxMethodParameterCountRule::class)]
final class MaxMethodParameterCountRuleTest extends TestCase
{
    /** @param array<string, array{int, int}> $methods [parameter count, line] by method name */
    private function makeNode(array $methods, string $layer = 'Source'): ClassNode
    {
        $methodNodes = [];

        foreach ($methods as $name => [$paramCount, $line]) {
            $methodNodes[] = new MethodNode(
                name:                 $name,
                visibility:           'public',
                hasReturnType:        true,
                isStatic:             false,
                paramCount:           $paramCount,
                cyclomaticComplexity: 1,
                lineCount:            3,
                line:                 $line,
            );
        }

        return new ClassNode(
            className:   'App\\OrderService',
            file:        '/fake.php',
            line:        7,
            layer:       $layer,
            extends:     null,
            isAbstract:  false,
            isFinal:     true,
            isInterface: false,
            isReadonly:  false,
            methods:     $methodNodes,
        );
    }

    public function testPassesBelowAndAtTheLimit(): void
    {
        $maxMethodParameterCountRule = new MaxMethodParameterCountRule(layer: 'Source', maxCount: 5);
        $classNode                   = $this->makeNode(['none' => [0, 10], 'below' => [4, 20], 'atLimit' => [5, 30]]);

        $this->assertTrue($maxMethodParameterCountRule->appliesTo($classNode));
        $this->assertNotInstanceOf(RuleViolation::class, $maxMethodParameterCountRule->evaluate($classNode));
        $this->assertSame([], $maxMethodParameterCountRule->evaluateAll($classNode));
    }

    public function testReportsEveryMethodAboveTheLimitAtItsDeclaration(): void
    {
        $maxMethodParameterCountRule = new MaxMethodParameterCountRule(layer: 'Source', maxCount: 5);
        $classNode                   = $this->makeNode([
            '__construct' => [6, 10],
            'atLimit'     => [5, 20],
            'place'       => [8, 30],
        ]);

        $violations = $maxMethodParameterCountRule->evaluateAll($classNode);

        $this->assertSame(
            [
                [10, 'Method [App\OrderService::__construct()] has 6 parameters, maximum allowed is 5'],
                [30, 'Method [App\OrderService::place()] has 8 parameters, maximum allowed is 5'],
            ],
            array_map(
                static fn (RuleViolation $ruleViolation): array => [$ruleViolation->line, $ruleViolation->message],
                $violations
            )
        );
        $this->assertSame('/fake.php', $violations[0]->file);
        $this->assertSame('App\\OrderService', $violations[0]->className);
        $this->assertSame('Source', $violations[0]->layer);
        $this->assertEquals($violations[0], $maxMethodParameterCountRule->evaluate($classNode));
    }

    public function testHonoursACustomLimit(): void
    {
        $classNode = $this->makeNode(['place' => [2, 10]]);

        $this->assertSame([], (new MaxMethodParameterCountRule('Source', 2))->evaluateAll($classNode));
        $this->assertCount(1, (new MaxMethodParameterCountRule('Source', 1))->evaluateAll($classNode));
        $this->assertCount(1, (new MaxMethodParameterCountRule('Source', 0))->evaluateAll($classNode));
    }

    public function testFallsBackToTheClassLineForAMethodWithoutOne(): void
    {
        $maxMethodParameterCountRule = new MaxMethodParameterCountRule(layer: 'Source', maxCount: 1);
        $violation                   = $maxMethodParameterCountRule->evaluate($this->makeNode(['place' => [2, 0]]));

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame(7, $violation->line);
    }

    public function testDoesNotApplyToAnotherLayer(): void
    {
        $maxMethodParameterCountRule = new MaxMethodParameterCountRule(layer: 'Source', maxCount: 5);

        $this->assertFalse($maxMethodParameterCountRule->appliesTo($this->makeNode(['place' => [9, 10]], 'Domain')));
    }
}
