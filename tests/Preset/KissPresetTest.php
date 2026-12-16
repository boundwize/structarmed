<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Preset;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\KissPreset;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxCyclomaticComplexityRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodLengthRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodNestingDepthRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodParameterCountRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_keys;
use function array_map;

#[CoversClass(Preset::class)]
#[CoversClass(KissPreset::class)]
final class KissPresetTest extends TestCase
{
    public function testRegistersTheSourceLayerAndItsFourRulesInOrder(): void
    {
        $architecture = Architecture::define();

        $kissPreset = Preset::KISS(sourcePaths: ['src/']);
        $kissPreset->apply($architecture);

        $this->assertInstanceOf(KissPreset::class, $kissPreset);
        $this->assertSame(['Source' => ['src/']], $architecture->getLayers());
        $this->assertSame(
            [
                'kiss.method.max_cyclomatic_complexity' => MaxCyclomaticComplexityRule::class,
                'kiss.method.max_length'                => MaxMethodLengthRule::class,
                'kiss.method.max_parameter_count'       => MaxMethodParameterCountRule::class,
                'kiss.method.max_nesting_depth'         => MaxMethodNestingDepthRule::class,
            ],
            array_map(static fn (object $rule): string => $rule::class, $architecture->getRules())
        );
        $this->assertSame(
            [
                KissPreset::METHOD_MAX_CYCLOMATIC_COMPLEXITY,
                KissPreset::METHOD_MAX_LENGTH,
                KissPreset::METHOD_MAX_PARAMETER_COUNT,
                KissPreset::METHOD_MAX_NESTING_DEPTH,
            ],
            array_keys($architecture->getRules())
        );
    }

    public function testAppliesDefaultAndCustomThresholds(): void
    {
        // [preset, complexity, length, parameter count, nesting depth] at each limit
        foreach (
            [
                [Preset::KISS(), 10, 50, 5, 3],
                [new KissPreset(), 10, 50, 5, 3],
                [
                    Preset::KISS(
                        maxCyclomaticComplexity: 4,
                        maxMethodLength: 12,
                        maxParameterCount: 2,
                        maxNestingDepth: 1,
                    ),
                    4,
                    12,
                    2,
                    1,
                ],
                [
                    new KissPreset(
                        maxCyclomaticComplexity: 1,
                        maxMethodLength: 0,
                        maxParameterCount: 0,
                        maxNestingDepth: 0,
                    ),
                    1,
                    0,
                    0,
                    0,
                ],
            ] as [$kissPreset, $complexity, $length, $parameterCount, $nestingDepth]
        ) {
            $architecture = Architecture::define();
            $kissPreset->apply($architecture);

            // A null source path list defers to Composer-discovered PSR-4 paths.
            $this->assertSame(['Source' => []], $architecture->getLayers());

            $rules   = $architecture->getRules();
            $atLimit = $this->makeNode('Source', $complexity, $length, $parameterCount, $nestingDepth);

            foreach (
                [
                    KissPreset::METHOD_MAX_CYCLOMATIC_COMPLEXITY => $this->makeNode(
                        'Source',
                        $complexity + 1,
                        $length,
                        $parameterCount,
                        $nestingDepth
                    ),
                    KissPreset::METHOD_MAX_LENGTH                => $this->makeNode(
                        'Source',
                        $complexity,
                        $length + 1,
                        $parameterCount,
                        $nestingDepth
                    ),
                    KissPreset::METHOD_MAX_PARAMETER_COUNT       => $this->makeNode(
                        'Source',
                        $complexity,
                        $length,
                        $parameterCount + 1,
                        $nestingDepth
                    ),
                    KissPreset::METHOD_MAX_NESTING_DEPTH         => $this->makeNode(
                        'Source',
                        $complexity,
                        $length,
                        $parameterCount,
                        $nestingDepth + 1
                    ),
                ] as $ruleKey => $over
            ) {
                // Only the rule of the metric that is over its limit reports
                foreach ($rules as $key => $rule) {
                    $this->assertInstanceOf(RuleInterface::class, $rule);
                    $this->assertTrue($rule->appliesTo($over), $key);
                    $this->assertNotInstanceOf(RuleViolation::class, $rule->evaluate($atLimit), $key);

                    if ($key === $ruleKey) {
                        $this->assertInstanceOf(RuleViolation::class, $rule->evaluate($over), $key);
                    } else {
                        $this->assertNotInstanceOf(RuleViolation::class, $rule->evaluate($over), $key);
                    }
                }
            }
        }
    }

    public function testTargetsItsOwnSourceLayerBesideOtherPresets(): void
    {
        $architecture = Architecture::define()
            ->layer('Domain', 'src/Domain/')
            ->rule('domain.final', new MustBeFinalRule('Domain'))
            ->withPresets(
                Preset::PER(sourcePaths: ['src/']),
                Preset::YAGNI(sourcePaths: ['src/']),
                Preset::CODEQUALITY(sourcePaths: ['src/']),
                Preset::SOLID(sourcePaths: ['src/']),
                Preset::MVC(),
                Preset::DDD(),
                Preset::KISS(sourcePaths: ['lib/']),
            );
        $before       = Architecture::define()
            ->layer('Domain', 'src/Domain/')
            ->rule('domain.final', new MustBeFinalRule('Domain'))
            ->withPresets(
                Preset::PER(sourcePaths: ['src/']),
                Preset::YAGNI(sourcePaths: ['src/']),
                Preset::CODEQUALITY(sourcePaths: ['src/']),
                Preset::SOLID(sourcePaths: ['src/']),
                Preset::MVC(),
                Preset::DDD(),
            );

        // Nothing another preset or the user registered is replaced: MVC and
        // DDD keep their own complexity and length limits under their own keys
        $this->assertSame(
            $before->getLayers() + ['Source[lib/]' => ['lib/']],
            $architecture->getLayers()
        );
        $this->assertSame(
            [
                ...array_keys($before->getRules()),
                ...array_keys(Architecture::define()->withPreset(Preset::KISS())->getRules()),
            ],
            array_keys($architecture->getRules())
        );

        foreach (array_keys(Architecture::define()->withPreset(Preset::KISS())->getRules()) as $ruleKey) {
            $rule = $architecture->getRules()[$ruleKey];

            $this->assertInstanceOf(RuleInterface::class, $rule);
            $this->assertTrue($rule->appliesTo($this->makeNode('Source[lib/]', 1, 1, 1, 1)), $ruleKey);
            $this->assertFalse($rule->appliesTo($this->makeNode('Source', 1, 1, 1, 1)), $ruleKey);
        }
    }

    public function testSharesTheSourceLayerOfAPresetWithTheSameSourcePaths(): void
    {
        $architecture = Architecture::define()->withPresets(
            Preset::SOLID(sourcePaths: ['src/']),
            Preset::KISS(sourcePaths: ['src/']),
        );

        $this->assertSame(['Source' => ['src/']], $architecture->getLayers());
    }

    public function testRulesCanBeReplacedAndSkippedIndividually(): void
    {
        $architecture = Architecture::define()
            ->withPreset(Preset::KISS())
            ->replaceRule(
                KissPreset::METHOD_MAX_NESTING_DEPTH,
                new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 5),
            )
            ->skipRule(KissPreset::METHOD_MAX_LENGTH)
            ->skipRules([KissPreset::METHOD_MAX_PARAMETER_COUNT]);

        $rule = $architecture->getRules()[KissPreset::METHOD_MAX_NESTING_DEPTH];
        $this->assertInstanceOf(MaxMethodNestingDepthRule::class, $rule);
        $this->assertNotInstanceOf(RuleViolation::class, $rule->evaluate($this->makeNode('Source', 1, 1, 1, 5)));
        $this->assertInstanceOf(RuleViolation::class, $rule->evaluate($this->makeNode('Source', 1, 1, 1, 6)));
        $this->assertCount(4, $architecture->getRules());
        $this->assertSame(
            [KissPreset::METHOD_MAX_LENGTH, KissPreset::METHOD_MAX_PARAMETER_COUNT],
            $architecture->getSkippedRuleKeys()
        );
    }

    public function testHasNoFixableRule(): void
    {
        $architecture = Architecture::define()->withPreset(Preset::KISS());

        $this->assertSame(
            [],
            array_filter(
                $architecture->getRules(),
                static fn (object $rule): bool => $rule instanceof FixableInterface
            )
        );
    }

    private function makeNode(
        string $layer,
        int $complexity,
        int $length,
        int $parameterCount,
        int $nestingDepth,
    ): ClassNode {
        return new ClassNode(
            className:   'App\Subject',
            file:        '/fake.php',
            line:        1,
            layer:       $layer,
            extends:     null,
            isAbstract:  false,
            isFinal:     true,
            isInterface: false,
            isReadonly:  false,
            methods:     [
                new MethodNode(
                    name:                 'run',
                    visibility:           'public',
                    hasReturnType:        true,
                    isStatic:             false,
                    paramCount:           $parameterCount,
                    cyclomaticComplexity: $complexity,
                    lineCount:            $length,
                    line:                 5,
                    nestingDepth:         $nestingDepth,
                ),
            ],
        );
    }
}
