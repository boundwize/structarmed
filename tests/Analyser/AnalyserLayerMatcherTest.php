<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser;

use Boundwize\StructArmed\Analyser\Analyser;
use Boundwize\StructArmed\Analyser\AnalyserOptions;
use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\LayerMatcher\AnonymousClassLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\Matchers\AncestorMatcher;
use Boundwize\StructArmed\LayerMatcher\Matchers\AttributeMatcher;
use Boundwize\StructArmed\LayerResolver\MatcherLayerResolver;
use Boundwize\StructArmed\Preset\PresetInterface;
use Boundwize\StructArmed\Rule\AnonymousClassRuleInterface;
use Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface;
use Boundwize\StructArmed\Rule\FunctionRuleInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\Rules\Layer\MayNotDependOnRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_diff_assoc;
use function array_reverse;
use function dirname;
use function file_put_contents;
use function implode;
use function is_dir;
use function ksort;
use function mkdir;

#[CoversClass(Analyser::class)]
#[CoversClass(MatcherLayerResolver::class)]
#[CoversClass(Architecture::class)]
#[CoversClass(ClassNode::class)]
#[CoversClass(AncestorMatcher::class)]
#[CoversClass(AttributeMatcher::class)]
final class AnalyserLayerMatcherTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const LAYERS_RULE = 'layers';

    private const EXPECTED_LAYERS = [
        'App\Billing\ArchivedInvoiceRepository' => 'Repository|Repository,Source,Billing',
        'App\Billing\CachedInvoiceRepository'   => 'Repository|Repository,Source,Billing',
        'App\Billing\Invoice'                   => 'Model|Model,Serializable,Source,Billing',
        'App\Billing\InvoiceRepository'         => 'Repository|Repository,Source,Billing',
        'App\Billing\Plain'                     => 'Billing|Source,Billing',
        'App\Contracts\CachedRepository'        => 'Repository|Repository,Source',
        'App\Contracts\Repository'              => 'Source|Source',
        'App\Models\Admin'                      => 'Model|Model,Source',
        'App\Models\User'                       => 'Model|Model,Source',
    ];

    public function testMatchedLayersAreTheSameInSequentialParallelAndCachedRuns(): void
    {
        $basePath            = $this->makeProject();
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            $this->assertSame(
                self::EXPECTED_LAYERS,
                $this->layersByClass($this->architecture(), new Analyser($basePath), $analyserOptions)
            );

            // cold, then served from the node cache
            foreach ([1, 2] as $run) {
                $this->assertSame(
                    self::EXPECTED_LAYERS,
                    $this->layersByClass(
                        $this->architecture(),
                        new Analyser($basePath, $analysisResultCache, 'config'),
                        $analyserOptions
                    ),
                    'run ' . $run
                );
            }

            $analysisResultCache->clear();
        }
    }

    public function testAncestorChangeMovesCachedDescendantsToAnotherLayer(): void
    {
        $basePath = $this->makeProject();
        // a new file hash provider per run, as each run reads the files again
        $layersByClass = fn (): array => $this->layersByClass(
            $this->architecture(),
            new Analyser($basePath, new AnalysisResultCache($basePath, new FileHashProvider(), 'cache'), 'config'),
            AnalyserOptions::sequential()
        );

        $this->assertSame(self::EXPECTED_LAYERS, $layersByClass());

        // only the ancestors change: Admin and ArchivedInvoiceRepository stay cached
        $this->writeFiles($basePath, [
            'src/Models/User.php'               => <<<'PHP'
                <?php

                namespace App\Models;

                class User implements \JsonSerializable
                {
                }

                PHP,
            'src/Billing/InvoiceRepository.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                class InvoiceRepository
                {
                }

                PHP,
        ]);

        $this->assertSame(
            [
                'App\Billing\ArchivedInvoiceRepository' => 'Billing|Source,Billing',
                'App\Billing\InvoiceRepository'         => 'Billing|Source,Billing',
                'App\Models\Admin'                      => 'Serializable|Serializable,Source',
                'App\Models\User'                       => 'Serializable|Serializable,Source',
            ],
            array_diff_assoc($layersByClass(), self::EXPECTED_LAYERS)
        );
    }

    public function testCustomMatchersReceiveSharedTransitiveParentsWithoutNodeRules(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');
        $this->writeFiles($basePath, [
            'src/Leaf.php'    => '<?php namespace App; class Leaf extends Middle implements Right {}',
            'src/Sibling.php' => '<?php namespace App; class Sibling extends Middle {}',
            'src/Middle.php'  => '<?php namespace App; class Middle extends Base implements Left {}',
            'src/Base.php'    => '<?php namespace App; class Base implements Root {}',
            'src/Root.php'    => '<?php namespace App; interface Root extends \\Vendor\\Contract {}',
            'src/Left.php'    => '<?php namespace App; interface Left extends Root {}',
            'src/Right.php'   => '<?php namespace App; interface Right extends Root {}',
            'src/factory.php' => '<?php namespace App; return new class extends Leaf {};',
        ]);
        $matcher      = new class implements LayerMatcherInterface, AnonymousClassLayerMatcherInterface {
            /** @var array<string, array{list<string>, list<string>}> */
            public array $parents = [];

            public function matches(ClassNode|AnonymousClassNode $node): bool
            {
                $name                 = $node instanceof ClassNode ? $node->className : 'anonymous';
                $this->parents[$name] = [$node->parentClasses, $node->parentInterfaces];

                return $node->implementsInterface('Vendor\Contract');
            }
        };
        $architecture = Architecture::define()
            ->layer('Source', 'src/')
            ->layerMatcher('Contract', $matcher);
        $cache        = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');
        $analyser     = new Analyser($basePath, $cache, 'config');
        $files        = $analyser->filesForAnalysis($architecture);

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $options) {
            // Resolve parents both before and after their descendants, cold and cached.
            foreach ([$files, array_reverse($files)] as $orderedFiles) {
                $matcher->parents = [];
                $analyser->analyse($architecture, [], null, $options, $orderedFiles);
                ksort($matcher->parents);

                $this->assertSame([
                    'App\Base'    => [[], ['App\Root', 'Vendor\Contract']],
                    'App\Leaf'    => [
                        ['App\Middle', 'App\Base'],
                        ['App\Root', 'Vendor\Contract', 'App\Left', 'App\Right'],
                    ],
                    'App\Left'    => [[], ['App\Root', 'Vendor\Contract']],
                    'App\Middle'  => [['App\Base'], ['App\Root', 'Vendor\Contract', 'App\Left']],
                    'App\Right'   => [[], ['App\Root', 'Vendor\Contract']],
                    'App\Root'    => [[], ['Vendor\Contract']],
                    'App\Sibling' => [
                        ['App\Middle', 'App\Base'],
                        ['App\Root', 'Vendor\Contract', 'App\Left'],
                    ],
                    'anonymous'   => [
                        ['App\Leaf', 'App\Middle', 'App\Base'],
                        ['App\Root', 'Vendor\Contract', 'App\Left', 'App\Right'],
                    ],
                ], $matcher->parents);
            }

            $cache->clear();
        }
    }

    public function testMatcherConfigurationChangeIsNotServedFromTheNodeCache(): void
    {
        $basePath            = $this->makeProject();
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');
        $analyser            = new Analyser($basePath, $analysisResultCache, 'config');

        $this->layersByClass($this->architecture(), $analyser, AnalyserOptions::sequential());

        $architecture = Architecture::define()
            ->layer('Source', 'src/')
            ->layer('Billing', 'src/Billing/')
            ->layerMatcher('Entity', new AncestorMatcher('Illuminate\Database\Eloquent\Model'))
            ->rule(self::LAYERS_RULE, $this->makeLayersRule());

        // same node cache: only the path-based layers are stored in it
        $layersByClass = $this->layersByClass($architecture, $analyser, AnalyserOptions::sequential());

        $this->assertSame('Entity|Entity,Source', $layersByClass['App\Models\Admin']);
        $this->assertSame('Billing|Source,Billing', $layersByClass['App\Billing\InvoiceRepository']);
    }

    public function testCustomMatcherRegisteredThroughAPresetWinsByRegistrationOrder(): void
    {
        $basePath = $this->makeProject();
        $preset   = new class implements PresetInterface {
            public function apply(Architecture $architecture): void
            {
                $architecture
                    ->layerMatcher('7', new class implements LayerMatcherInterface {
                        public function matches(ClassNode $classNode): bool
                        {
                            return $classNode->isInterface;
                        }
                    })
                    ->layerMatcher('Repository', new AncestorMatcher('App\Contracts\Repository'));
            }
        };

        $architecture = Architecture::define()
            ->layer('Source', 'src/')
            ->layer('Repository', 'src/Contracts/')
            ->withPreset($preset)
            ->rule(self::LAYERS_RULE, $this->makeLayersRule());

        $layersByClass = $this->layersByClass($architecture, new Analyser($basePath), AnalyserOptions::sequential());

        // a numeric layer name is still a string in the node
        $this->assertSame('7|7,Repository,Source', $layersByClass['App\Contracts\CachedRepository']);
        // matched by the path and by the matcher: listed once
        $this->assertSame('7|7,Source,Repository', $layersByClass['App\Contracts\Repository']);
        $this->assertSame('Repository|Repository,Source', $layersByClass['App\Billing\InvoiceRepository']);
        $this->assertSame('Source|Source', $layersByClass['App\Models\User']);
    }

    public function testRulesetAndLayerRulesEnforceMatchedLayers(): void
    {
        $basePath = $this->makeProject();
        $this->writeFiles($basePath, [
            'src/Models/User.php'   => <<<'PHP'
                <?php

                namespace App\Models;

                use App\Billing\InvoiceRepository;
                use Illuminate\Database\Eloquent\Model;

                class User extends Model
                {
                    public function invoices(InvoiceRepository $invoiceRepository): array
                    {
                        return [];
                    }
                }

                PHP,
            'src/Billing/Plain.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                use App\Models\Admin;

                final class Plain
                {
                    public function __construct(public Admin $admin)
                    {
                    }
                }

                PHP,
        ]);

        // Without a node rule, the matchers alone need the parent chain. The
        // ancestor is not matched itself, so a pattern puts it in the layer.
        $ruleset = $this->architecture(withLayersRule: false)
            ->layerPattern('Repository', '/^App\\\\Contracts\\\\Repository$/')
            ->ruleset([
                'Model'      => [],
                'Repository' => ['Model'],
                'Billing'    => ['Repository'],
            ]);

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            $ruleViolationCollection = (new Analyser($basePath))->analyse($ruleset, [], null, $analyserOptions);
            $messages                = [];

            foreach ($ruleViolationCollection as $ruleViolation) {
                $messages[] = $ruleViolation->ruleKey . ': ' . $ruleViolation->message;
            }

            $this->assertSame(
                [
                    'ruleset.Billing: Class [App\Billing\Plain] in layer [Billing] must not depend on '
                    . '[App\Models\Admin] which belongs to layer [Model]',
                    // Admin inherits the dependency of User
                    'ruleset.Model: Class [App\Models\Admin] in layer [Model] must not depend on '
                    . '[App\Billing\InvoiceRepository] which belongs to layer [Repository]',
                    'ruleset.Model: Class [App\Models\User] in layer [Model] must not depend on '
                    . '[App\Billing\InvoiceRepository] which belongs to layer [Repository]',
                ],
                $messages
            );
        }

        $layerRule = $this->architecture(withLayersRule: false)
            ->rule('model.no_repository', new MayNotDependOnRule(from: 'Model', to: 'Repository'));

        $violations = (new Analyser($basePath))
            ->analyse($layerRule, [], null, AnalyserOptions::sequential())
            ->forRule('model.no_repository');

        $this->assertCount(1, $violations);
        $this->assertSame('App\Models\User', $violations[0]->className);
    }

    public function testRulesetEnforcesMatchedLayerRegardlessOfClassNameCase(): void
    {
        $basePath = $this->makeProject();
        $this->writeFiles($basePath, [
            'src/Billing/Plain.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                final class Plain
                {
                    public function __construct(public \App\Models\USER $user)
                    {
                    }
                }

                PHP,
            'src/Billing/Base.php'  => <<<'PHP'
                <?php

                namespace App\Billing;

                class Base
                {
                    public function admin(): \App\Models\ADMIN
                    {
                        return new \App\Models\ADMIN();
                    }
                }

                PHP,
            'src/Billing/Child.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                final class Child extends Base
                {
                }

                PHP,
            // same layer, and a constant that is not the class of that name
            'src/Billing/SameLayer.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                final class SameLayer
                {
                    public function plain(\App\Billing\PLAIN $plain): string
                    {
                        return \App\Models\USER . \App\Models\user();
                    }
                }

                PHP,
        ]);

        $architecture        = $this->architecture(withLayersRule: false)->ruleset(['Billing' => []]);
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');
        $expected            = [
            'Class [App\Billing\Base] in layer [Billing] must not depend on '
            . '[App\Models\ADMIN] which belongs to layer [Model]',
            'Class [App\Billing\Child] in layer [Billing] must not depend on '
            . '[App\Models\ADMIN] which belongs to layer [Model]',
            'Class [App\Billing\Plain] in layer [Billing] must not depend on '
            . '[App\Models\USER] which belongs to layer [Model]',
        ];

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            // cold, then served from the node cache
            foreach ([1, 2] as $run) {
                $messages = [];
                $analyser = new Analyser($basePath, $analysisResultCache, 'config');

                foreach ($analyser->analyse($architecture, [], null, $analyserOptions) as $ruleViolation) {
                    $messages[] = $ruleViolation->message;
                }

                $this->assertSame($expected, $messages, 'run ' . $run);
            }

            $analysisResultCache->clear();
        }
    }

    public function testRulesetTellsAMatchedClassFromAFunctionOrConstantOfTheSameName(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');
        $this->writeFiles($basePath, [
            'src/Lib/Base.php' => <<<'PHP'
                <?php

                namespace Lib;

                class Base
                {
                }

                PHP,
            'src/Lib/Run.php'  => <<<'PHP'
                <?php

                namespace Lib;

                class Run extends Base
                {
                }

                function Run(): void
                {
                }

                const Run = 1;

                PHP,
            // the class itself, checked before and after the same-name symbols
            'src/App/Argument.php'      => <<<'PHP'
                <?php

                namespace App;

                final class Argument
                {
                    public function __construct(public \Lib\Run $run)
                    {
                    }
                }

                PHP,
            'src/App/ConstantFetch.php' => <<<'PHP'
                <?php

                namespace App;

                final class ConstantFetch
                {
                    public int $run = \Lib\Run;
                }

                PHP,
            'src/App/FunctionCall.php'  => <<<'PHP'
                <?php

                namespace App;

                class FunctionCall
                {
                    public function run(): void
                    {
                        \Lib\Run();
                    }
                }

                PHP,
            'src/App/InheritedCall.php' => <<<'PHP'
                <?php

                namespace App;

                final class InheritedCall extends FunctionCall
                {
                }

                PHP,
            'src/App/Instantiation.php' => <<<'PHP'
                <?php

                namespace App;

                final class Instantiation
                {
                    public function run(): object
                    {
                        return new \Lib\Run();
                    }
                }

                PHP,
        ]);

        $restricted = Architecture::define()
            ->layerPattern('Consumer', '/^App/')
            ->layerMatcher('Restricted', new AncestorMatcher('Lib\Base'))
            ->ruleset(['Consumer' => []]);

        // The class is in a permitted layer; the name alone is in a forbidden one.
        $permitted = Architecture::define()
            ->layerPattern('Consumer', '/^App/')
            ->layerMatcher('Permitted', new AncestorMatcher('Lib\Base'))
            ->layerPattern('Forbidden', '/^Lib\\\\Run$/')
            ->ruleset(['Consumer' => ['Permitted']]);

        $expectations = [
            [
                $restricted,
                [
                    'Class [App\Argument] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Restricted]',
                    'Class [App\Instantiation] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Restricted]',
                ],
            ],
            [
                $permitted,
                [
                    'Class [App\ConstantFetch] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Forbidden]',
                    'Class [App\FunctionCall] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Forbidden]',
                    'Class [App\InheritedCall] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Forbidden]',
                ],
            ],
        ];

        foreach ($expectations as [$architecture, $expected]) {
            foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
                $messages   = [];
                $violations = (new Analyser($basePath))
                    ->analyse($architecture, [$basePath . '/src'], null, $analyserOptions);

                foreach ($violations as $violation) {
                    $messages[] = $violation->message;
                }

                $this->assertSame($expected, $messages);
            }
        }
    }

    public function testRulesetTellsAMatchedClassFromAFunctionOfTheSameNameInANamedFunction(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');
        $this->writeFiles($basePath, [
            'src/Lib/Base.php'      => <<<'PHP'
                <?php

                namespace Lib;

                class Base
                {
                }

                PHP,
            'src/Lib/Run.php'       => <<<'PHP'
                <?php

                namespace Lib;

                class Run extends Base
                {
                }

                function Run(): void
                {
                }

                PHP,
            'src/App/functions.php' => <<<'PHP'
                <?php

                namespace App;

                function call(): void
                {
                    \Lib\Run();
                }

                function instantiate(): object
                {
                    return new \Lib\RUN();
                }

                // Both usages in one function: the name is the class.
                function both(): object
                {
                    \Lib\Run();

                    return new \Lib\Run();
                }

                PHP,
        ]);

        $restricted = Architecture::define()
            ->layerPattern('Consumer', '/^App/')
            ->layerMatcher('Restricted', new AncestorMatcher('Lib\Base'))
            ->ruleset(['Consumer' => []]);

        // The class is in a permitted layer; the name alone is in a forbidden one.
        $permitted = Architecture::define()
            ->layerPattern('Consumer', '/^App/')
            ->layerMatcher('Permitted', new AncestorMatcher('Lib\Base'))
            ->layerPattern('Forbidden', '/^Lib\\\\Run$/')
            ->ruleset(['Consumer' => ['Permitted']]);

        $expectations = [
            [
                $restricted,
                [
                    'Function [App\instantiate()] in layer [Consumer] must not depend on '
                    . '[Lib\RUN] which belongs to layer [Restricted]',
                    'Function [App\both()] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Restricted]',
                ],
            ],
            [
                $permitted,
                [
                    'Function [App\call()] in layer [Consumer] must not depend on '
                    . '[Lib\Run] which belongs to layer [Forbidden]',
                ],
            ],
        ];

        foreach ($expectations as [$architecture, $expected]) {
            $messages   = [];
            $violations = (new Analyser($basePath))
                ->analyse($architecture, [$basePath . '/src'], null, AnalyserOptions::sequential());

            foreach ($violations as $violation) {
                $messages[] = $violation->message;
            }

            $this->assertSame($expected, $messages);
        }
    }

    public function testMatcherLayerSharingItsNameWithAnEmptyPathLayerIsNotAScanScope(): void
    {
        $basePath = $this->makeProject();
        $this->writeFiles($basePath, [
            'src/Billing/Plain.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                use App\Models\Admin;

                final class Plain
                {
                    public function __construct(public Admin $admin)
                    {
                    }
                }

                PHP,
        ]);

        // an empty path-based layer alone is a scan scope, whose classes a
        // ruleset treats as external
        $architecture = Architecture::define()
            ->layer('Source', 'src/')
            ->layer('Billing', 'src/Billing/')
            ->layer('Model', [])
            ->layerMatcher('Model', new AncestorMatcher('Illuminate\Database\Eloquent\Model'))
            ->ruleset(['Billing' => []]);

        $messages   = [];
        $violations = (new Analyser($basePath))->analyse($architecture, [], null, AnalyserOptions::sequential());

        foreach ($violations as $violation) {
            $messages[] = $violation->message;
        }

        $this->assertContains(
            'Class [App\Billing\Plain] in layer [Billing] must not depend on [App\Models\Admin] '
            . 'which belongs to layer [Model]',
            $messages
        );
    }

    public function testAttributeMovesAClassToASharedLayerEveryModuleMayDependOn(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');

        $this->writeFiles($basePath, [
            'src/Support/Exported.php'         => <<<'PHP'
                <?php

                namespace App\Support;

                use Attribute;

                #[Attribute(Attribute::TARGET_CLASS)]
                final class Exported
                {
                }

                PHP,
            'src/Course/CourseApi.php'         => <<<'PHP'
                <?php

                namespace App\Course;

                use App\Support\Exported;

                #[\Deprecated, Exported]
                class CourseApi
                {
                }

                PHP,
            'src/Course/InternalCourseApi.php' => <<<'PHP'
                <?php

                namespace App\Course;

                use App\Support\Exported;

                final class InternalCourseApi extends CourseApi
                {
                    #[Exported]
                    public function run(): void
                    {
                    }
                }

                PHP,
            'src/Billing/Checkout.php'         => <<<'PHP'
                <?php

                namespace App\Billing;

                use App\Course\CourseApi;
                use App\Course\InternalCourseApi;

                final class Checkout
                {
                    public function __construct(public CourseApi $courseApi, public ?InternalCourseApi $internal)
                    {
                    }
                }

                PHP,
        ]);

        $architecture = Architecture::define()
            ->layer('Course', 'src/Course/')
            ->layer('Billing', 'src/Billing/')
            ->layerMatcher('Exports', new AttributeMatcher('App\Support\Exported'))
            ->rule(self::LAYERS_RULE, $this->makeLayersRule())
            ->ruleset([
                'Exports' => ['Course'],
                'Course'  => ['Exports'],
                'Billing' => ['Exports'],
            ]);

        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            // cold, then served from the node cache
            foreach ([1, 2] as $run) {
                $ruleViolationCollection = (new Analyser($basePath, $analysisResultCache, 'config'))
                    ->analyse($architecture, [], null, $analyserOptions);
                $layersByClass           = [];
                $messages                = [];

                foreach ($ruleViolationCollection as $ruleViolation) {
                    if ($ruleViolation->ruleKey === self::LAYERS_RULE) {
                        $layersByClass[$ruleViolation->className] = $ruleViolation->message;

                        continue;
                    }

                    $messages[] = $ruleViolation->message;
                }

                ksort($layersByClass);

                // an attribute is not inherited, and one on a method does not count
                $this->assertSame(
                    [
                        'App\Billing\Checkout'         => 'Billing|Billing',
                        'App\Course\CourseApi'         => 'Exports|Exports,Course',
                        'App\Course\InternalCourseApi' => 'Course|Course',
                    ],
                    $layersByClass,
                    'run ' . $run
                );
                $this->assertSame(
                    [
                        'Class [App\Billing\Checkout] in layer [Billing] must not depend on '
                        . '[App\Course\InternalCourseApi] which belongs to layer [Course]',
                    ],
                    $messages,
                    'run ' . $run
                );
            }

            $analysisResultCache->clear();
        }
    }

    public function testMatchersSupportOtherScopesOnColdWarmAndParallelRuns(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');
        $this->writeFiles($basePath, [
            'src/empty.php'  => '<?php // A second file exercises parallel extraction.',
            'src/scopes.php' => <<<'PHP'
                <?php
                namespace App;
                use Vendor\Exported as Api;

                #[Api]
                class Base {}
                class Child extends Base {}
                #[Api]
                function exported() {}
                function plain(#[Api] $parameter) {}
                $closure = #[Api] function () {};
                $arrow = #[Api] fn () => 1;
                $plain = function () {};
                $instance = new #[Api] class extends Child {};
                $unmarked = new class extends Child {};
                PHP,
        ]);

        $rule            = new class implements
            FunctionRuleInterface,
            AnonymousClassRuleInterface,
            AnonymousFunctionRuleInterface
        {
            public function appliesTo(FunctionNode|AnonymousClassNode|AnonymousFunctionNode $node): bool
            {
                return true;
            }

            public function evaluate(FunctionNode|AnonymousClassNode|AnonymousFunctionNode $node): RuleViolation
            {
                return new RuleViolation(
                    message: $node->layer . '|' . implode(',', $node->layers),
                    file: $node->file,
                    line: $node->line,
                    className: '',
                    layer: $node->layer,
                );
            }
        };
        $functionMatcher = new class implements FunctionLayerMatcherInterface {
            public function matches(FunctionNode $node): bool
            {
                return $node->nameStartsWith('export');
            }
        };
        $architecture    = Architecture::define()
            ->layer('Source', 'src/')
            ->layerMatcher('Exports', new AttributeMatcher('\\vendor\\EXPORTED'))
            ->layerMatcher('Descendants', new AncestorMatcher('App\Base'))
            ->layerMatcher('Functions', $functionMatcher)
            ->rule('scopes', $rule);
        $cache           = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $options) {
            foreach ([1, 2] as $run) {
                $messages   = [];
                $violations = (new Analyser($basePath, $cache, 'config'))->analyse($architecture, [], null, $options);
                foreach ($violations as $violation) {
                    $messages[$violation->line] = $violation->message;
                }
                ksort($messages);
                $this->assertSame([
                    8  => 'Exports|Exports,Functions,Source',
                    10 => 'Source|Source',
                    11 => 'Exports|Exports,Source',
                    12 => 'Exports|Exports,Source',
                    13 => 'Source|Source',
                    14 => 'Exports|Exports,Descendants,Source',
                    15 => 'Descendants|Descendants,Source',
                ], $messages, 'run ' . $run);
            }

            // Matcher configuration is evaluated again even for unchanged cached nodes.
            $architecture->layerMatcher('Exports', new AttributeMatcher('Vendor\Other'));
            $messages   = [];
            $violations = (new Analyser($basePath, $cache, 'config'))->analyse($architecture, [], null, $options);
            foreach ($violations as $violation) {
                $messages[$violation->line] = $violation->message;
            }
            $this->assertSame('Functions|Functions,Source', $messages[8]);
            $this->assertSame('Source|Source', $messages[11]);
            $this->assertSame('Descendants|Descendants,Source', $messages[14]);
            $architecture->layerMatcher('Exports', new AttributeMatcher('Vendor\Exported'));
            $cache->clear();
        }
    }

    public function testUnmarkedClosuresDoNotInheritMatcherLayersFromTheirEnclosingClass(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');
        $this->writeFiles($basePath, [
            'src/empty.php' => '<?php',
            'src/Api.php'   => <<<'PHP'
                <?php
                namespace App;

                #[Exported]
                class Api
                {
                    public function callbacks(): array
                    {
                        return [
                            function () {},
                            fn () => 1,
                            #[Exported] function () {},
                        ];
                    }
                }
                PHP,
        ]);
        $closureRule  = new class implements AnonymousFunctionRuleInterface {
            public function appliesTo(AnonymousFunctionNode $node): bool
            {
                return true;
            }

            public function evaluate(AnonymousFunctionNode $node): RuleViolation
            {
                return new RuleViolation(
                    message: $node->layer . '|' . implode(',', $node->layers),
                    file: $node->file,
                    line: $node->line,
                    className: $node->enclosingClassName ?? '',
                    layer: $node->layer,
                );
            }
        };
        $architecture = Architecture::define()
            ->layer('Source', 'src/')
            ->layerMatcher('Exports', new AttributeMatcher('App\Exported'))
            ->rule(self::LAYERS_RULE, $this->makeLayersRule())
            ->rule('closures', $closureRule);
        $cache        = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $options) {
            foreach ([1, 2] as $run) {
                $analyser        = new Analyser($basePath, $cache, 'config');
                $violations      = $analyser->analyse($architecture, [], null, $options);
                $classViolations = $violations->forRule(self::LAYERS_RULE);
                $this->assertCount(1, $classViolations);
                $this->assertSame('Exports|Exports,Source', $classViolations[0]->message);
                $messages = [];
                foreach ($violations->forRule('closures') as $violation) {
                    $messages[] = $violation->message;
                }
                $this->assertSame([
                    'Source|Source',
                    'Source|Source',
                    'Exports|Exports,Source',
                ], $messages, 'run ' . $run);
            }
            $cache->clear();
        }
    }

    public function testAncestorChangeRemovesCachedAnonymousClassFromMatchedLayer(): void
    {
        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $options) {
            $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');
            $this->writeFiles($basePath, [
                'src/Base.php'    => '<?php namespace App; class Base extends \\Vendor\\Model {}',
                'src/Child.php'   => '<?php namespace App; class Child extends Base {}',
                'src/factory.php' => '<?php namespace App; return new class extends Child {};',
            ]);
            $rule         = new class implements AnonymousClassRuleInterface {
                public function appliesTo(AnonymousClassNode $node): bool
                {
                    return true;
                }

                public function evaluate(AnonymousClassNode $node): RuleViolation
                {
                    return new RuleViolation(
                        message: $node->layer . '|' . implode(',', $node->layers),
                        file: $node->file,
                        line: $node->line,
                        className: '',
                        layer: $node->layer,
                    );
                }
            };
            $architecture = Architecture::define()
                ->layer('Source', 'src/')
                ->layerMatcher('Model', new AncestorMatcher('Vendor\Model'))
                ->rule('anonymous.layers', $rule);
            // Each analysis gets fresh file hashes, while sharing the node cache.
            $analyse = static fn (): array => (new Analyser(
                $basePath,
                new AnalysisResultCache($basePath, new FileHashProvider(), 'cache'),
                'config',
            ))->analyse($architecture, [], null, $options)->forRule('anonymous.layers');

            $violations = $analyse();
            $this->assertCount(1, $violations);
            $this->assertSame('Model|Model,Source', $violations[0]->message);

            // Neither Child nor the anonymous class's file changes.
            $this->writeFiles($basePath, ['src/Base.php' => '<?php namespace App; class Base {}']);

            foreach ([1, 2] as $run) {
                $violations = $analyse();
                $this->assertCount(1, $violations);
                $this->assertSame('Source|Source', $violations[0]->message, 'run ' . $run);
            }
        }
    }

    private function architecture(bool $withLayersRule = true): Architecture
    {
        $architecture = Architecture::define()
            ->layer('Source', 'src/')
            ->layer('Billing', 'src/Billing/')
            ->layerMatcher('Model', new AncestorMatcher('Illuminate\Database\Eloquent\Model'))
            ->layerMatcher('Repository', new AncestorMatcher('App\Contracts\Repository'))
            ->layerMatcher('Serializable', new AncestorMatcher('JsonSerializable'));

        return $withLayersRule
            ? $architecture->rule(self::LAYERS_RULE, $this->makeLayersRule())
            : $architecture;
    }

    /**
     * Reports every class as "primary layer|all layers".
     */
    private function makeLayersRule(): RuleInterface
    {
        return new class implements RuleInterface {
            public function appliesTo(ClassNode $classNode): bool
            {
                return true;
            }

            public function evaluate(ClassNode $classNode): RuleViolation
            {
                return new RuleViolation(
                    message:   $classNode->layer . '|' . implode(',', $classNode->layers),
                    file:      $classNode->file,
                    line:      $classNode->line,
                    className: $classNode->className,
                    layer:     $classNode->layer,
                );
            }
        };
    }

    /**
     * @return array<string, string>
     */
    private function layersByClass(
        Architecture $architecture,
        Analyser $analyser,
        AnalyserOptions $analyserOptions,
    ): array {
        $layersByClass = [];
        $violations    = $analyser->analyse($architecture, [], null, $analyserOptions)->forRule(self::LAYERS_RULE);

        foreach ($violations as $violation) {
            $layersByClass[(string) $violation->className] = $violation->message;
        }

        ksort($layersByClass);

        return $layersByClass;
    }

    private function makeProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-matcher');

        $this->writeFiles($basePath, [
            'src/Models/User.php'                       => <<<'PHP'
                <?php

                namespace App\Models;

                use Illuminate\Database\Eloquent\Model;

                class User extends Model
                {
                }

                PHP,
            'src/Models/Admin.php'                      => <<<'PHP'
                <?php

                namespace App\Models;

                final class Admin extends User
                {
                }

                PHP,
            'src/Billing/Invoice.php'                   => <<<'PHP'
                <?php

                namespace App\Billing;

                use Illuminate\Database\Eloquent\Model;

                final class Invoice extends Model implements \JsonSerializable
                {
                    public function jsonSerialize(): array
                    {
                        return [];
                    }
                }

                PHP,
            'src/Contracts/Repository.php'              => <<<'PHP'
                <?php

                namespace App\Contracts;

                interface Repository
                {
                }

                PHP,
            'src/Contracts/CachedRepository.php'        => <<<'PHP'
                <?php

                namespace App\Contracts;

                interface CachedRepository extends Repository
                {
                }

                PHP,
            'src/Billing/InvoiceRepository.php'         => <<<'PHP'
                <?php

                namespace App\Billing;

                use App\Contracts\Repository;

                class InvoiceRepository implements Repository
                {
                }

                PHP,
            'src/Billing/ArchivedInvoiceRepository.php' => <<<'PHP'
                <?php

                namespace App\Billing;

                final class ArchivedInvoiceRepository extends InvoiceRepository
                {
                }

                PHP,
            'src/Billing/CachedInvoiceRepository.php'   => <<<'PHP'
                <?php

                namespace App\Billing;

                use App\Contracts\CachedRepository;

                final class CachedInvoiceRepository implements CachedRepository
                {
                }

                PHP,
            'src/Billing/Plain.php'                     => <<<'PHP'
                <?php

                namespace App\Billing;

                final class Plain
                {
                }

                PHP,
        ]);

        return $basePath;
    }

    /**
     * @param array<string, string> $files
     */
    private function writeFiles(string $basePath, array $files): void
    {
        foreach ($files as $file => $contents) {
            $path = $basePath . '/' . $file;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }

            file_put_contents($path, $contents);
        }
    }
}
