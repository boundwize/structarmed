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
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\Matchers\AncestorMatcher;
use Boundwize\StructArmed\LayerMatcher\Matchers\AttributeMatcher;
use Boundwize\StructArmed\LayerResolver\MatcherLayerResolver;
use Boundwize\StructArmed\Rule\AnonymousClassRuleInterface;
use Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface;
use Boundwize\StructArmed\Rule\FunctionRuleInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\Rules\Layer\MayNotDependOnRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_replace;
use function dirname;
use function file_put_contents;
use function implode;
use function is_dir;
use function ksort;
use function mkdir;
use function sort;
use function str_ends_with;

#[CoversClass(Analyser::class)]
#[CoversClass(MatcherLayerResolver::class)]
#[CoversClass(Architecture::class)]
#[CoversClass(ClassNode::class)]
#[CoversClass(AncestorMatcher::class)]
#[CoversClass(AttributeMatcher::class)]
final class AnalyserLayerExcludeMatcherTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const LAYERS_RULE = 'layers';

    private const EXPORTED = 'Acme\Support\Exported';

    private const EXPECTED_COURSE_LAYERS = [
        'Acme\Modules\Billing\BillingApi'       => 'Exports|Exports,Billing',
        'Acme\Modules\Billing\Checkout'         => 'Billing|Billing',
        'Acme\Modules\Course\Course'            => 'Course|Course',
        'Acme\Modules\Course\CourseApi'         => 'Exports|Exports',
        'Acme\Modules\Course\InternalCourseApi' => 'Course|Course',
        'Acme\Modules\Course\Lesson'            => 'Course|Course',
    ];

    public function testAttributeExclusionIsTheSameInSequentialParallelColdAndHotRuns(): void
    {
        $basePath            = $this->makeCourseProject();
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');
        $architecture        = $this->courseArchitecture(new AttributeMatcher(self::EXPORTED));

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            $this->assertSame(
                self::EXPECTED_COURSE_LAYERS,
                $this->layersByName($architecture, new Analyser($basePath), $analyserOptions)
            );

            // cold, then served from the node cache
            foreach ([1, 2] as $run) {
                $this->assertSame(
                    self::EXPECTED_COURSE_LAYERS,
                    $this->layersByName(
                        $architecture,
                        new Analyser($basePath, $analysisResultCache, 'config'),
                        $analyserOptions
                    ),
                    'run ' . $run
                );
            }

            $analysisResultCache->clear();
        }
    }

    public function testLayersAreUnchangedWithoutAnExcludeMatcher(): void
    {
        $this->assertSame(
            array_replace(self::EXPECTED_COURSE_LAYERS, [
                'Acme\Modules\Course\CourseApi' => 'Exports|Exports,Course',
            ]),
            $this->layersByName(
                $this->courseArchitecture(null),
                new Analyser($this->makeCourseProject()),
                AnalyserOptions::sequential()
            )
        );
    }

    public function testNodeMatchedByAnyOfSeveralExcludeMatchersLeavesTheLayer(): void
    {
        $basePath        = $this->makeCourseProject();
        $excludeMatchers = [
            // matches nothing, so the next matcher is still asked
            new AttributeMatcher('Acme\Support\Other'),
            new AttributeMatcher(self::EXPORTED),
            $this->makeNameSuffixMatcher('\Lesson'),
        ];

        $this->assertSame(
            array_replace(self::EXPECTED_COURSE_LAYERS, ['Acme\Modules\Course\Lesson' => '|']),
            $this->layersByName(
                Architecture::define()
                    ->layerMatcher('Exports', new AttributeMatcher(self::EXPORTED))
                    ->layer('Course', 'app/Modules/Course/', excludeMatcher: $excludeMatchers)
                    ->layer('Billing', 'app/Modules/Billing/')
                    ->rule(self::LAYERS_RULE, $this->makeLayersRule()),
                new Analyser($basePath),
                AnalyserOptions::sequential()
            )
        );

        $this->assertSame(
            array_replace(self::EXPECTED_COURSE_LAYERS, [
                'Acme\Modules\Course\Course'            => 'Named|Named',
                'Acme\Modules\Course\CourseApi'         => 'Exports|Exports,Course',
                'Acme\Modules\Course\InternalCourseApi' => 'Named|Named,Course',
                'Acme\Modules\Course\Lesson'            => 'Course|Course',
            ]),
            $this->layersByName(
                Architecture::define()
                    ->layerMatcher('Exports', new AttributeMatcher(self::EXPORTED))
                    ->layer('Course', 'app/Modules/Course/', excludeMatcher: [$this->makeNameSuffixMatcher('\Course')])
                    ->layer('Billing', 'app/Modules/Billing/')
                    ->layerPattern('Named', '/^Acme\\\\Modules\\\\Course\\\\/', excludeMatcher: $excludeMatchers)
                    ->rule(self::LAYERS_RULE, $this->makeLayersRule()),
                new Analyser($basePath),
                AnalyserOptions::sequential()
            )
        );
    }

    public function testExcludedMembershipIsNotVisibleToTheRulesetAndLayerAwareRules(): void
    {
        $basePath = $this->makeCourseProject();
        // Course itself now depends on the exported class of its own module
        $this->writeFiles($basePath, [
            'app/Modules/Course/Course.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Course
                {
                    public function __construct(public CourseApi $courseApi)
                    {
                    }
                }

                PHP,
        ]);

        $messages = function (
            ?AttributeMatcher $attributeMatcher,
            AnalyserOptions $analyserOptions
        ) use (
            $basePath
        ): array {
            $architecture = $this->courseArchitecture($attributeMatcher, withLayersRule: false)
                ->rule('billing.no_course', new MayNotDependOnRule(from: 'Billing', to: 'Course'))
                ->rule('course.no_course', new MayNotDependOnRule(from: 'Course', to: 'Course'))
                ->ruleset([
                    'Course'  => [],
                    'Billing' => ['Exports'],
                ]);
            $messages     = [];

            foreach ((new Analyser($basePath))->analyse($architecture, [], null, $analyserOptions) as $violation) {
                $messages[] = $violation->ruleKey . ': ' . $violation->className . ' → ' . $violation->message;
            }

            return $messages;
        };

        // CourseApi is still a Course class: Course may use it, Billing may not
        $this->assertSame(
            [
                'billing.no_course: Acme\Modules\Billing\Checkout → Class [Acme\Modules\Billing\Checkout] in layer '
                . '[Billing] must not depend on [Acme\Modules\Course\Course] which belongs to layer [Course]',
                'billing.no_course: Acme\Modules\Billing\Checkout → Class [Acme\Modules\Billing\Checkout] in layer '
                . '[Billing] must not depend on [Acme\Modules\Course\CourseApi] which belongs to layer [Course]',
                'course.no_course: Acme\Modules\Course\Course → Class [Acme\Modules\Course\Course] in layer '
                . '[Course] must not depend on [Acme\Modules\Course\CourseApi] which belongs to layer [Course]',
                'course.no_course: Acme\Modules\Course\InternalCourseApi → Class '
                . '[Acme\Modules\Course\InternalCourseApi] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Course]',
                'ruleset.Billing: Acme\Modules\Billing\Checkout → Class [Acme\Modules\Billing\Checkout] in layer '
                . '[Billing] must not depend on [Acme\Modules\Course\Course] which belongs to layer [Course]',
            ],
            $messages(null, AnalyserOptions::sequential())
        );

        // excluded, CourseApi is an Exports class only
        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            $this->assertSame(
                [
                    'billing.no_course: Acme\Modules\Billing\Checkout → Class [Acme\Modules\Billing\Checkout] in '
                    . 'layer [Billing] must not depend on [Acme\Modules\Course\Course] which belongs to layer '
                    . '[Course]',
                    'ruleset.Billing: Acme\Modules\Billing\Checkout → Class [Acme\Modules\Billing\Checkout] in '
                    . 'layer [Billing] must not depend on [Acme\Modules\Course\Course] which belongs to layer '
                    . '[Course]',
                    'ruleset.Course: Acme\Modules\Course\Course → Class [Acme\Modules\Course\Course] in layer '
                    . '[Course] must not depend on [Acme\Modules\Course\CourseApi] which belongs to layer [Exports]',
                    'ruleset.Course: Acme\Modules\Course\InternalCourseApi → Class '
                    . '[Acme\Modules\Course\InternalCourseApi] in layer [Course] must not depend on '
                    . '[Acme\Modules\Course\CourseApi] which belongs to layer [Exports]',
                ],
                $messages(new AttributeMatcher(self::EXPORTED), $analyserOptions)
            );
        }
    }

    public function testClassExcludedFromAPatternLayerIsNotResolvedBackToItByTheRuleset(): void
    {
        $basePath = $this->makeCourseProject();
        $this->writeFiles($basePath, [
            'app/Modules/Course/Course.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Course
                {
                    // a class-like name is case-insensitive
                    public function __construct(public CourseAPI $courseApi, public ?CourseApi $other)
                    {
                    }
                }

                PHP,
            // checked on either side of Course, whatever the order of the classes
            'app/Modules/Course/Assignment.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Assignment
                {
                    public int $limit = \Acme\Modules\Course\CourseApi;
                }

                PHP,
            'app/Modules/Course/Lesson.php'     => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Lesson
                {
                    // constants, not the class of the same name, however they are spelled
                    public int $limit = \Acme\Modules\Course\COURSEAPI;

                    public int $other = \Acme\Modules\Course\CourseApi;
                }

                PHP,
        ]);

        // CourseApi is scanned, yet only the pattern puts it in a layer
        $messages = static function (?AttributeMatcher $attributeMatcher) use ($basePath): array {
            $architecture = Architecture::define()
                ->layer('Course', 'app/Modules/Course/', excludePath: 'app/Modules/Course/CourseApi.php')
                ->layerPattern('Api', '/CourseApi$/i', excludeMatcher: $attributeMatcher)
                ->ruleset(['Course' => []]);
            $messages     = [];

            foreach ((new Analyser($basePath))->analyse($architecture) as $violation) {
                $messages[] = $violation->message;
            }

            return $messages;
        };

        $this->assertSame(
            [
                'Class [Acme\Modules\Course\Assignment] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Course] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseAPI] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Course] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Lesson] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\COURSEAPI] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Lesson] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
            ],
            $messages(null)
        );
        // the constants are not the excluded class, and the class allowed in Course is not memoised for them
        $this->assertSame(
            [
                'Class [Acme\Modules\Course\Assignment] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Lesson] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\COURSEAPI] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Lesson] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
            ],
            $messages(new AttributeMatcher(self::EXPORTED))
        );
    }

    public function testClassExcludedFromAPatternLayerIsNotResolvedBackToItForANamedFunction(): void
    {
        $basePath = $this->makeCourseProject();
        $this->writeFiles($basePath, [
            'app/Modules/Course/functions.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                function accept(CourseApi $courseApi): void
                {
                }

                // a function, not the class of the same name
                function call(): void
                {
                    \Acme\Modules\Course\CourseApi();
                }

                PHP,
        ]);

        $messages = static function (?AttributeMatcher $attributeMatcher) use ($basePath): array {
            $architecture = Architecture::define()
                ->layer('Course', 'app/Modules/Course/', excludePath: 'app/Modules/Course/CourseApi.php')
                ->layerPattern('Api', '/CourseApi$/i', excludeMatcher: $attributeMatcher)
                ->ruleset(['Course' => []]);
            $messages     = [];

            foreach ((new Analyser($basePath))->analyse($architecture) as $violation) {
                $messages[] = $violation->message;
            }

            return $messages;
        };

        $call = 'Function [Acme\Modules\Course\call()] in layer [Course] must not depend on '
            . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]';

        $this->assertSame(
            [
                'Function [Acme\Modules\Course\accept()] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
                $call,
            ],
            $messages(null)
        );
        $this->assertSame([$call], $messages(new AttributeMatcher(self::EXPORTED)));
    }

    public function testInheritedConstantNamedLikeAnExcludedClassKeepsItsPatternLayer(): void
    {
        $basePath = $this->makeCourseProject();
        $this->writeFiles($basePath, [
            'app/Modules/Course/Marker.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                interface Marker
                {
                }

                PHP,
            'app/Modules/Course/Limits.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                abstract class Limits implements Marker
                {
                    // a constant, not the class of the same name
                    public int $limit = \Acme\Modules\Course\CourseApi;
                }

                PHP,
            // inherits the constant, through two paths to Marker
            'app/Modules/Course/Quota.php'      => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                class Quota extends Limits implements Marker
                {
                }

                PHP,
            'app/Modules/Course/DailyQuota.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class DailyQuota extends Quota
                {
                }

                PHP,
            // inherits the constant, and uses the class itself
            'app/Modules/Course/Usage.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Usage extends Limits
                {
                    public function __construct(public CourseApi $courseApi)
                    {
                    }
                }

                PHP,
        ]);

        $architecture = Architecture::define()
            ->layer('Course', 'app/Modules/Course/', excludePath: 'app/Modules/Course/CourseApi.php')
            ->layerPattern('Api', '/CourseApi$/', excludeMatcher: new AttributeMatcher(self::EXPORTED))
            ->ruleset(['Course' => []]);
        $messages     = [];

        foreach ((new Analyser($basePath))->analyse($architecture) as $violation) {
            $messages[] = $violation->message;
        }

        $this->assertSame(
            [
                'Class [Acme\Modules\Course\DailyQuota] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Limits] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
                'Class [Acme\Modules\Course\Quota] in layer [Course] must not depend on '
                . '[Acme\Modules\Course\CourseApi] which belongs to layer [Api]',
            ],
            $messages
        );
    }

    public function testAttributeAddedAndRemovedBetweenCachedRuns(): void
    {
        $basePath = $this->makeCourseProject();
        // a new file hash provider per run, as each run reads the files again
        $layersByName = fn (): array => $this->layersByName(
            $this->courseArchitecture(new AttributeMatcher(self::EXPORTED)),
            new Analyser($basePath, new AnalysisResultCache($basePath, new FileHashProvider(), 'cache'), 'config'),
            AnalyserOptions::sequential()
        );

        $this->assertSame(self::EXPECTED_COURSE_LAYERS, $layersByName());

        $this->writeFiles($basePath, [
            'app/Modules/Course/Course.php'    => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                use Acme\Support\Exported;

                #[Exported]
                final class Course
                {
                }

                PHP,
            'app/Modules/Course/CourseApi.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                class CourseApi
                {
                }

                PHP,
        ]);

        $this->assertSame(
            array_replace(self::EXPECTED_COURSE_LAYERS, [
                'Acme\Modules\Course\Course'    => 'Exports|Exports',
                'Acme\Modules\Course\CourseApi' => 'Course|Course',
            ]),
            $layersByName()
        );
    }

    public function testAncestorChangeReturnsCachedDescendantsToTheLayer(): void
    {
        $basePath     = $this->makeCourseProject();
        $layersByName = fn (): array => $this->layersByName(
            // no Exports layer: an excluded class is left without any layer
            Architecture::define()
                ->layer('Course', 'app/Modules/Course/', excludeMatcher: new AncestorMatcher('Acme\Contracts\Api'))
                ->rule(self::LAYERS_RULE, $this->makeLayersRule()),
            new Analyser($basePath, new AnalysisResultCache($basePath, new FileHashProvider(), 'cache'), 'config'),
            AnalyserOptions::sequential()
        );

        $this->assertSame(
            [
                'Acme\Modules\Course\Course'            => 'Course|Course',
                'Acme\Modules\Course\CourseApi'         => '|',
                'Acme\Modules\Course\InternalCourseApi' => '|',
                'Acme\Modules\Course\Lesson'            => 'Course|Course',
            ],
            $layersByName()
        );

        // only the ancestor changes: InternalCourseApi stays cached
        $this->writeFiles($basePath, [
            'app/Modules/Course/CourseApi.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                class CourseApi
                {
                }

                PHP,
        ]);

        $this->assertSame(
            [
                'Acme\Modules\Course\Course'            => 'Course|Course',
                'Acme\Modules\Course\CourseApi'         => 'Course|Course',
                'Acme\Modules\Course\InternalCourseApi' => 'Course|Course',
                'Acme\Modules\Course\Lesson'            => 'Course|Course',
            ],
            $layersByName()
        );
    }

    public function testExclusionConfigurationChangeIsNotServedFromTheNodeCache(): void
    {
        $basePath            = $this->makeCourseProject();
        $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');
        $analyser            = new Analyser($basePath, $analysisResultCache, 'config');

        $excludeMatchers = [
            ['Exports|Exports,Course', null],
            ['Exports|Exports', new AttributeMatcher(self::EXPORTED)],
            // back again: an exclusion is not written to the cached nodes
            ['Exports|Exports,Course', new AttributeMatcher('Acme\Support\Other')],
        ];

        foreach ($excludeMatchers as [$expected, $excludeMatcher]) {
            $layersByName = $this->layersByName(
                $this->courseArchitecture($excludeMatcher),
                $analyser,
                AnalyserOptions::sequential()
            );

            $this->assertSame($expected, $layersByName['Acme\Modules\Course\CourseApi']);
            $this->assertSame('Course|Course', $layersByName['Acme\Modules\Course\Course']);
        }
    }

    public function testExclusionAmongOverlappingPathPatternAndMatcherLayers(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-exclude-matcher');
        $this->writeFiles($basePath, [
            'app/Modules/Course/Course.php'                => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Course
                {
                }

                PHP,
            'app/Modules/Course/Admin/Panel.php'           => <<<'PHP'
                <?php

                namespace Acme\Modules\Course\Admin;

                final class Panel
                {
                }

                PHP,
            'app/Modules/Course/Admin/Legacy/OldPanel.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course\Admin\Legacy;

                final class OldPanel
                {
                }

                PHP,
        ]);

        $course   = 'app/Modules/Course/';
        $admin    = 'app/Modules/Course/Admin/';
        $panels   = $this->makeNameSuffixMatcher('Panel');
        $oldPanel = $this->makeNameSuffixMatcher('OldPanel');

        $cases = [
            'no exclusion'                       => [
                Architecture::define()->layer('Source', 'app/')->layer('Course', $course)->layer('Admin', $admin),
                ['Course|Source,Course', 'Admin|Source,Course,Admin', 'Admin|Source,Course,Admin'],
            ],
            'the primary layer'                  => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course)
                    ->layer('Admin', $admin, excludeMatcher: $panels),
                ['Course|Source,Course', 'Course|Source,Course', 'Course|Source,Course'],
            ],
            'a secondary layer'                  => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course, excludeMatcher: $panels)
                    ->layer('Admin', $admin),
                ['Course|Source,Course', 'Admin|Source,Admin', 'Admin|Source,Admin'],
            ],
            'every specific layer'               => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course, excludeMatcher: $panels)
                    ->layer('Admin', $admin, excludeMatcher: $panels),
                ['Course|Source,Course', 'Source|Source', 'Source|Source'],
            ],
            'the only layers'                    => [
                Architecture::define()
                    ->layer('Course', $course, excludeMatcher: $panels)
                    ->layer('Admin', $admin, excludeMatcher: $oldPanel),
                ['Course|Course', 'Admin|Admin', '|'],
            ],
            'a pattern layer stays primary'      => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course)
                    ->layer('Admin', $admin, excludeMatcher: $panels)
                    ->layerPattern('Panels', '/Panel$/'),
                ['Course|Source,Course', 'Panels|Panels,Source,Course', 'Panels|Panels,Source,Course'],
            ],
            'a pattern layer of the same name'   => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course)
                    ->layer('Admin', $admin, excludeMatcher: $panels)
                    ->layerPattern('Admin', '/OldPanel$/'),
                ['Course|Source,Course', 'Course|Source,Course', 'Admin|Admin,Source,Course'],
            ],
            'a matcher layer of the same name'   => [
                Architecture::define()
                    ->layerMatcher('Admin', $oldPanel)
                    ->layer('Source', 'app/')
                    ->layer('Course', $course)
                    ->layer('Admin', $admin, excludeMatcher: $panels),
                ['Course|Source,Course', 'Course|Source,Course', 'Admin|Admin,Source,Course'],
            ],
            'an unrelated matcher layer'         => [
                Architecture::define()
                    ->layerMatcher('Panels', $panels)
                    ->layerMatcher('Old', $oldPanel)
                    ->layer('Source', 'app/')
                    ->layer('Course', $course, excludeMatcher: $oldPanel)
                    ->layer('Admin', $admin),
                ['Course|Source,Course', 'Panels|Panels,Source,Course,Admin', 'Panels|Panels,Old,Source,Admin'],
            ],
            'a pattern layer'                    => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course)
                    ->layer('Admin', $admin)
                    ->layerPattern('Panels', '/Panel$/', excludeMatcher: $oldPanel),
                ['Course|Source,Course', 'Panels|Panels,Source,Course,Admin', 'Admin|Source,Course,Admin'],
            ],
            'a pattern layer, not its path twin' => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer('Course', $course)
                    ->layer('Admin', $admin, excludeMatcher: $oldPanel)
                    ->layerPattern('Admin', '/Panel$/', excludeMatcher: $panels),
                ['Course|Source,Course', 'Admin|Source,Course,Admin', 'Course|Source,Course'],
            ],
            'Source yields on an equal path'     => [
                Architecture::define()
                    ->layer('Source', $admin)
                    ->layer('Course', $course)
                    ->layer('Admin', $admin, excludeMatcher: $oldPanel),
                ['Course|Course', 'Admin|Source,Course,Admin', 'Source|Source,Course'],
            ],
            'excludePath and excludeMatcher'     => [
                Architecture::define()
                    ->layer('Source', 'app/')
                    ->layer(
                        'Course',
                        $course,
                        excludePath: 'app/Modules/Course/Admin/Legacy/',
                        excludeMatcher: $this->makeNameSuffixMatcher('\Panel')
                    )
                    ->layer('Admin', $admin),
                ['Course|Source,Course', 'Admin|Source,Admin', 'Admin|Source,Admin'],
            ],
        ];

        foreach ($cases as $description => [$architecture, $expected]) {
            $layersByName = $this->layersByName(
                $architecture->rule(self::LAYERS_RULE, $this->makeLayersRule()),
                new Analyser($basePath),
                AnalyserOptions::sequential()
            );

            $this->assertSame(
                [
                    'Acme\Modules\Course\Admin\Legacy\OldPanel' => $expected[2],
                    'Acme\Modules\Course\Admin\Panel'           => $expected[1],
                    'Acme\Modules\Course\Course'                => $expected[0],
                ],
                $layersByName,
                $description
            );
        }
    }

    public function testExcludeMatcherOnlySeesNodesOfItsPathBasedLayer(): void
    {
        $basePath = $this->makeCourseProject();
        $matcher  = new class implements LayerMatcherInterface {
            /** @var list<string> */
            public array $seen = [];

            public function matches(ClassNode $classNode): bool
            {
                $this->seen[] = $classNode->className;

                return false;
            }
        };

        $architecture = Architecture::define()
            ->layer('Source', 'app/')
            ->layer(
                'Course',
                'app/Modules/Course/',
                excludePath: 'app/Modules/Course/Lesson.php',
                excludeMatcher: $matcher
            )
            ->layer('Billing', 'app/Modules/Billing/');

        (new Analyser($basePath))->analyse($architecture, [], null, AnalyserOptions::sequential());

        sort($matcher->seen);

        // neither the Billing classes nor the class excludePath took out of Course
        $this->assertSame(
            [
                'Acme\Modules\Course\Course',
                'Acme\Modules\Course\CourseApi',
                'Acme\Modules\Course\InternalCourseApi',
            ],
            $matcher->seen
        );
    }

    public function testExclusionSupportsEveryNodeKindItsMatcherSupports(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-exclude-matcher');
        $this->writeFiles($basePath, [
            'app/empty.php'  => '<?php // A second file exercises parallel extraction.',
            'app/scopes.php' => <<<'PHP'
                <?php
                namespace Acme;
                use Vendor\Exported as Api;

                #[Api]
                class Base {}
                class Child extends Base {}
                #[Api]
                function exported() {}
                function plain() {}
                $closure = #[Api] function () {};
                $arrow = #[Api] fn () => 1;
                $plain = function () {};
                $instance = new #[Api] class extends Child {};
                $unmarked = new class extends Child {};
                PHP,
        ]);

        $rule = new class implements
            RuleInterface,
            FunctionRuleInterface,
            AnonymousClassRuleInterface,
            AnonymousFunctionRuleInterface
        {
            public function appliesTo(ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode $node): bool
            {
                return true;
            }

            public function evaluate(
                ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode $node
            ): RuleViolation {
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
                return true;
            }
        };

        $in  = 'Scopes|Source,Scopes';
        $out = 'Source|Source';
        // by the line each node is declared on
        $cases = [
            'every node kind'  => [
                new AttributeMatcher('Vendor\Exported'),
                [5 => $out, 7 => $in, 8 => $out, 10 => $in, 11 => $out, 12 => $out, 13 => $in, 14 => $out, 15 => $in],
            ],
            'class-likes only' => [
                new AncestorMatcher('Acme\Base'),
                [5 => $in, 7 => $out, 8 => $in, 10 => $in, 11 => $in, 12 => $in, 13 => $in, 14 => $out, 15 => $out],
            ],
            'functions only'   => [
                $functionMatcher,
                [5 => $in, 7 => $in, 8 => $out, 10 => $out, 11 => $in, 12 => $in, 13 => $in, 14 => $in, 15 => $in],
            ],
        ];

        $cache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache');

        foreach ($cases as $description => [$excludeMatcher, $expected]) {
            $architecture = Architecture::define()
                ->layer('Source', 'app/')
                ->layer('Scopes', 'app/scopes.php', excludeMatcher: $excludeMatcher)
                ->rule('scopes', $rule);

            foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $options) {
                // cold, then served from the node cache
                foreach ([1, 2] as $run) {
                    $messages   = [];
                    $violations = (new Analyser($basePath, $cache, 'config'))
                        ->analyse($architecture, [], null, $options);

                    foreach ($violations as $violation) {
                        $messages[$violation->line] = $violation->message;
                    }

                    ksort($messages);
                    $this->assertSame($expected, $messages, $description . ', run ' . $run);
                }

                $cache->clear();
            }
        }

        // a pattern layer is resolved by name: the named scopes only
        $architecture = Architecture::define()
            ->layer('Source', 'app/')
            ->layerPattern('Named', '/^Acme\\\\/', excludeMatcher: new AttributeMatcher('Vendor\Exported'))
            ->rule('scopes', $rule);
        $messages     = [];

        foreach ((new Analyser($basePath))->analyse($architecture) as $violation) {
            $messages[$violation->line] = $violation->message;
        }

        ksort($messages);
        $this->assertSame(
            [
                5  => 'Source|Source',
                7  => 'Named|Named,Source',
                8  => 'Source|Source',
                10 => 'Named|Named,Source',
                11 => 'Source|Source',
                12 => 'Source|Source',
                13 => 'Source|Source',
                14 => 'Source|Source',
                15 => 'Source|Source',
            ],
            $messages
        );
    }

    private function courseArchitecture(
        LayerMatcherInterface|null $excludeMatcher,
        bool $withLayersRule = true,
    ): Architecture {
        $architecture = Architecture::define()
            ->layerMatcher('Exports', new AttributeMatcher(self::EXPORTED))
            ->layer('Course', 'app/Modules/Course/', excludeMatcher: $excludeMatcher)
            ->layer('Billing', 'app/Modules/Billing/');

        return $withLayersRule
            ? $architecture->rule(self::LAYERS_RULE, $this->makeLayersRule())
            : $architecture;
    }

    private function makeNameSuffixMatcher(string $suffix): LayerMatcherInterface
    {
        return new class ($suffix) implements LayerMatcherInterface {
            public function __construct(private readonly string $suffix)
            {
            }

            public function matches(ClassNode $classNode): bool
            {
                return str_ends_with($classNode->className, $this->suffix);
            }
        };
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
    private function layersByName(
        Architecture $architecture,
        Analyser $analyser,
        AnalyserOptions $analyserOptions,
    ): array {
        $layersByName = [];
        $violations   = $analyser->analyse($architecture, [], null, $analyserOptions)->forRule(self::LAYERS_RULE);

        foreach ($violations as $violation) {
            $layersByName[(string) $violation->className] = $violation->message;
        }

        ksort($layersByName);

        return $layersByName;
    }

    private function makeCourseProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-layer-exclude-matcher');

        $this->writeFiles($basePath, [
            'app/Modules/Course/Course.php'    => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class Course
                {
                }

                PHP,
            'app/Modules/Course/CourseApi.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                use Acme\Contracts\Api;
                use Acme\Support\Exported;

                #[Exported]
                class CourseApi implements Api
                {
                }

                PHP,
            // an attribute is not inherited
            'app/Modules/Course/InternalCourseApi.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                final class InternalCourseApi extends CourseApi
                {
                }

                PHP,
            // an attribute on a method does not count
            'app/Modules/Course/Lesson.php'      => <<<'PHP'
                <?php

                namespace Acme\Modules\Course;

                use Acme\Support\Exported;

                final class Lesson
                {
                    #[Exported]
                    public function run(): void
                    {
                    }
                }

                PHP,
            'app/Modules/Billing/BillingApi.php' => <<<'PHP'
                <?php

                namespace Acme\Modules\Billing;

                use Acme\Support\Exported;

                #[Exported]
                final class BillingApi
                {
                }

                PHP,
            'app/Modules/Billing/Checkout.php'   => <<<'PHP'
                <?php

                namespace Acme\Modules\Billing;

                use Acme\Modules\Course\Course;
                use Acme\Modules\Course\CourseApi;

                final class Checkout
                {
                    public function __construct(public Course $course, public CourseApi $courseApi)
                    {
                    }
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
