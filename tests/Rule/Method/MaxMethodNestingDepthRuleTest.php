<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Method;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodNestingDepthRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;

#[CoversClass(MaxMethodNestingDepthRule::class)]
final class MaxMethodNestingDepthRuleTest extends TestCase
{
    /** @param array<string, array{int, int}> $methods [nesting depth, line] by method name */
    private function makeNode(array $methods, string $layer = 'Source'): ClassNode
    {
        $methodNodes = [];

        foreach ($methods as $name => [$nestingDepth, $line]) {
            $methodNodes[] = new MethodNode(
                name:                 $name,
                visibility:           'public',
                hasReturnType:        true,
                isStatic:             false,
                paramCount:           0,
                cyclomaticComplexity: 1,
                lineCount:            3,
                line:                 $line,
                nestingDepth:         $nestingDepth,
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
        $maxMethodNestingDepthRule = new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 3);
        $classNode                 = $this->makeNode(['flat' => [0, 10], 'below' => [2, 20], 'atLimit' => [3, 30]]);

        $this->assertTrue($maxMethodNestingDepthRule->appliesTo($classNode));
        $this->assertNotInstanceOf(RuleViolation::class, $maxMethodNestingDepthRule->evaluate($classNode));
        $this->assertSame([], $maxMethodNestingDepthRule->evaluateAll($classNode));
    }

    public function testReportsEveryMethodAboveTheLimitAtItsDeclaration(): void
    {
        $maxMethodNestingDepthRule = new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 3);
        $classNode                 = $this->makeNode([
            'import'  => [4, 10],
            'atLimit' => [3, 20],
            'export'  => [6, 30],
        ]);

        $violations = $maxMethodNestingDepthRule->evaluateAll($classNode);

        $this->assertSame(
            [
                [10, 'Method [App\OrderService::import()] has nesting depth of 4, maximum allowed is 3'],
                [30, 'Method [App\OrderService::export()] has nesting depth of 6, maximum allowed is 3'],
            ],
            array_map(
                static fn (RuleViolation $ruleViolation): array => [$ruleViolation->line, $ruleViolation->message],
                $violations
            )
        );
        $this->assertSame('/fake.php', $violations[0]->file);
        $this->assertSame('App\\OrderService', $violations[0]->className);
        $this->assertSame('Source', $violations[0]->layer);
        $this->assertEquals($violations[0], $maxMethodNestingDepthRule->evaluate($classNode));
    }

    public function testHonoursACustomLimit(): void
    {
        $classNode = $this->makeNode(['import' => [2, 10]]);

        $this->assertSame([], (new MaxMethodNestingDepthRule('Source', 2))->evaluateAll($classNode));
        $this->assertCount(1, (new MaxMethodNestingDepthRule('Source', 1))->evaluateAll($classNode));
        $this->assertCount(1, (new MaxMethodNestingDepthRule('Source', 0))->evaluateAll($classNode));
    }

    public function testFallsBackToTheClassLineForAMethodWithoutOne(): void
    {
        $maxMethodNestingDepthRule = new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 1);
        $violation                 = $maxMethodNestingDepthRule->evaluate($this->makeNode(['import' => [2, 0]]));

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame(7, $violation->line);
    }

    public function testDoesNotApplyToAnotherLayer(): void
    {
        $maxMethodNestingDepthRule = new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 3);

        $this->assertFalse($maxMethodNestingDepthRule->appliesTo($this->makeNode(['import' => [9, 10]], 'Domain')));
    }
}
