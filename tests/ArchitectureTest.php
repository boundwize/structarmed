<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests;

use App\Foo;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Exception\RuleNotFoundException;
use Boundwize\StructArmed\LayerMatcher\Matchers\AncestorMatcher;
use Boundwize\StructArmed\LayerMatcher\Matchers\AttributeMatcher;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\DddPreset;
use Boundwize\StructArmed\Preset\Presets\Psr1Preset;
use Boundwize\StructArmed\Preset\Presets\Psr4Preset;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4SourcePathsRule;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function chdir;
use function file_put_contents;
use function get_include_path;
use function getcwd;
use function realpath;
use function set_include_path;
use function sprintf;

use const PATH_SEPARATOR;

#[CoversClass(Architecture::class)]
final class ArchitectureTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testDefineReturnsNewInstance(): void
    {
        $this->assertInstanceOf(Architecture::class, Architecture::define());
    }

    public function testLayerRegistration(): void
    {
        $architecture = Architecture::define()
            ->layer('Domain', 'src/Domain/')
            ->layer('Application', 'src/Application/');

        $this->assertSame(
            ['Domain' => 'src/Domain/', 'Application' => 'src/Application/'],
            $architecture->getLayers()
        );
    }

    public function testLayerRegistrationAcceptsMultiplePaths(): void
    {
        $architecture = Architecture::define()
            ->layer('Source', ['src/', 'tests/']);

        $this->assertSame(['Source' => ['src/', 'tests/']], $architecture->getLayers());
    }

    public function testLayerRegistrationAcceptsExcludePath(): void
    {
        $architecture = Architecture::define()
            ->layer('Logger', 'src/Logger/', excludePath: 'src/Logger/Factory/')
            ->layer('Storage', 'src/Storage/', excludePath: ['src/Storage/Cache/', 'src/Storage/Lock/'])
            ->layer('Factory', 'src/Logger/Factory/');

        $this->assertSame(
            [
                'Logger'  => ['src/Logger/Factory/'],
                'Storage' => ['src/Storage/Cache/', 'src/Storage/Lock/'],
                'Factory' => [],
            ],
            $architecture->getLayerExcludePaths()
        );
        $this->assertSame('src/Logger/', $architecture->getLayers()['Logger']);
    }

    public function testRedefiningLayerWithoutExcludePathClearsIt(): void
    {
        $architecture = Architecture::define()
            ->layer('Logger', 'src/Logger/', excludePath: 'src/Logger/Factory/')
            ->layer('Logger', 'src/Logger/');

        $this->assertSame(['Logger' => []], $architecture->getLayerExcludePaths());
    }

    #[DataProvider('provideReservedSourceLayerNames')]
    public function testSourceLayerRejectsExcludePath(string $name): void
    {
        $architecture = Architecture::define();

        try {
            $architecture->layer($name, 'src/', excludePath: 'src/Foo/');
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertSame(
                sprintf(
                    'Layer "%s" does not support excludePath. Use ->skip() to exclude specific paths.',
                    $name
                ),
                $invalidArgumentException->getMessage()
            );
        }

        $this->assertSame([], $architecture->getLayers());
        $this->assertSame([], $architecture->getLayerExcludePaths());
    }

    public function testLayerRegistrationAcceptsExcludeMatcher(): void
    {
        $attributeMatcher = new AttributeMatcher('Acme\Exported');
        $architecture     = Architecture::define()
            ->layer('Logger', 'src/Logger/')
            ->layer('Course', 'src/Course/', excludePath: 'src/Course/Legacy/', excludeMatcher: $attributeMatcher)
            ->layer('Billing', 'src/Billing/', excludeMatcher: $attributeMatcher);

        $this->assertSame(
            ['Course' => [$attributeMatcher], 'Billing' => [$attributeMatcher]],
            $architecture->getLayerExcludeMatchers()
        );
        $this->assertSame(['src/Course/Legacy/'], $architecture->getLayerExcludePaths()['Course']);
        $this->assertSame([], $architecture->getLayerMatchers());

        // redefining the layer without one clears it
        $architecture->layer('Course', 'src/Course/');

        $this->assertSame(['Billing' => [$attributeMatcher]], $architecture->getLayerExcludeMatchers());
        $this->assertSame([], $architecture->getLayerPatternExcludeMatchers());
    }

    public function testLayerAndLayerPatternRegistrationAcceptMultipleExcludeMatchers(): void
    {
        $attributeMatcher = new AttributeMatcher('Acme\Exported');
        $ancestorMatcher  = new AncestorMatcher('Acme\Contracts\Api');
        $architecture     = Architecture::define()
            ->layer('Course', 'src/Course/', excludeMatcher: ['a' => $attributeMatcher, 'b' => $ancestorMatcher])
            ->layer('Billing', 'src/Billing/', excludeMatcher: [])
            ->layerPattern('Api', '/Api$/', excludeMatcher: [$ancestorMatcher, $attributeMatcher])
            ->layerPattern('Dto', '/Dto$/', excludeMatcher: []);

        $this->assertSame(
            ['Course' => [$attributeMatcher, $ancestorMatcher]],
            $architecture->getLayerExcludeMatchers()
        );
        $this->assertSame(
            ['Api' => [$ancestorMatcher, $attributeMatcher]],
            $architecture->getLayerPatternExcludeMatchers()
        );

        // an empty list is the same as no matcher, also for the Source layer
        $architecture->layer('Source', 'src/', excludeMatcher: []);

        $this->assertSame('src/', $architecture->getLayers()['Source']);
    }

    public function testLayerPatternRegistrationAcceptsExcludeMatcher(): void
    {
        $attributeMatcher = new AttributeMatcher('Acme\Exported');
        $architecture     = Architecture::define()
            ->layerPattern('Api', '/Api$/', excludeMatcher: $attributeMatcher)
            ->layerPattern('Dto', '/Dto$/', '/Legacy/', $attributeMatcher);

        $this->assertSame(
            ['Api' => [$attributeMatcher], 'Dto' => [$attributeMatcher]],
            $architecture->getLayerPatternExcludeMatchers()
        );
        $this->assertSame('/Legacy/', $architecture->getLayerPatterns()['Dto']['excludePattern']);
        $this->assertSame([], $architecture->getLayerExcludeMatchers());

        // redefining the layer without one clears it
        $architecture->layerPattern('Api', '/Api$/');

        $this->assertSame(['Dto' => [$attributeMatcher]], $architecture->getLayerPatternExcludeMatchers());
    }

    #[DataProvider('provideReservedSourceLayerNames')]
    public function testSourceLayerRejectsExcludeMatcher(string $name): void
    {
        $architecture = Architecture::define();

        try {
            $architecture->layer($name, 'src/', excludeMatcher: new AttributeMatcher('Acme\Exported'));
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertSame(
                sprintf('Layer "%s" does not support excludeMatcher.', $name),
                $invalidArgumentException->getMessage()
            );
        }

        $this->assertSame([], $architecture->getLayers());
        $this->assertSame([], $architecture->getLayerExcludeMatchers());
    }

    public function testSkipPathsAreRegistered(): void
    {
        $architecture = Architecture::define()
            ->skip([
                'tests/Fixtures/',
                'var/cache/*',
                'my.custom.rule' => ['storage/framework/'],
            ]);

        $this->assertSame(
            ['tests/Fixtures/', 'var/cache/*'],
            $architecture->getSkipPaths()
        );
        $this->assertSame(
            ['my.custom.rule' => ['storage/framework/']],
            $architecture->getRuleSkipPaths()
        );
    }

    public function testSkipPathAliasesUseUnifiedSkipConfiguration(): void
    {
        $architecture = Architecture::define()
            ->skipPath('tests/Fixtures/')
            ->skipPaths(['var/cache/', 'storage/framework/']);

        $this->assertSame(
            ['tests/Fixtures/', 'var/cache/', 'storage/framework/'],
            $architecture->getSkipPaths()
        );
        $this->assertSame([], $architecture->getRuleSkipPaths());
    }

    public function testSkipCanRegisterRuleBeforePresetAddsIt(): void
    {
        $architecture = Architecture::define()
            ->skip(['tests/Fixtures/'])
            ->skipRule(Psr1Preset::METHODS_MUST_BE_CAMEL_CASE)
            ->withPreset(Preset::PSR1(sourcePaths: ['src/']));

        $this->assertSame(['tests/Fixtures/'], $architecture->getSkipPaths());
        $this->assertSame([Psr1Preset::METHODS_MUST_BE_CAMEL_CASE], $architecture->getSkippedRuleKeys());
    }

    public function testSkipCanRegisterRuleAfterRuleExists(): void
    {
        $architecture = Architecture::define()
            ->rule('source.must_be_final', new MustBeFinalRule('Source'))
            ->skipRules(['source.must_be_final']);

        $this->assertSame([], $architecture->getSkipPaths());
        $this->assertSame(['source.must_be_final'], $architecture->getSkippedRuleKeys());
    }

    public function testUnkeyedSkipEntryIsTreatedAsRuleSkipWhenRuleAlreadyExists(): void
    {
        $architecture = Architecture::define()
            ->rule('source.must_be_final', new MustBeFinalRule('Source'))
            ->skip(['source.must_be_final', 'tests/Fixtures/']);

        $this->assertSame(['tests/Fixtures/'], $architecture->getSkipPaths());
        $this->assertSame(['source.must_be_final'], $architecture->getSkippedRuleKeys());
    }

    public function testUnkeyedSkipEntryIsResolvedToRuleSkipWhenRuleIsAddedLater(): void
    {
        $architecture = Architecture::define()
            ->skip(['source.must_be_final', 'tests/Fixtures/'])
            ->rule('source.must_be_final', new MustBeFinalRule('Source'));

        $this->assertSame(['tests/Fixtures/'], $architecture->getSkipPaths());
        $this->assertSame(['source.must_be_final'], $architecture->getSkippedRuleKeys());
    }

    public function testSkipRuleDoesNotBecomeSkipPathWhenRuleIsNotRegistered(): void
    {
        $architecture = Architecture::define()
            ->skipRule('nonexistent.rule');

        $this->assertSame([], $architecture->getSkipPaths());
        $this->assertSame(['nonexistent.rule'], $architecture->getSkippedRuleKeys());
    }

    public function testCacheDirectoryIsRegistered(): void
    {
        $architecture = Architecture::define()
            ->cacheDirectory('var/cache/structarmed');

        $this->assertSame('var/cache/structarmed', $architecture->getCacheDirectory());
    }

    public function testCacheDirectoryCanBeNull(): void
    {
        $architecture = Architecture::define()
            ->cacheDirectory(null);

        $this->assertNull($architecture->getCacheDirectory());
    }

    public function testBaselineIsRegistered(): void
    {
        $architecture = Architecture::define()
            ->baseline('structarmed-baseline.php');

        $this->assertSame('structarmed-baseline.php', $architecture->getBaseline());
    }

    public function testBaselineCanBeNull(): void
    {
        $architecture = Architecture::define()
            ->baseline(null);

        $this->assertNull($architecture->getBaseline());
    }

    public function testRuleIsAdded(): void
    {
        $mustBeFinalRule = new MustBeFinalRule(layer: 'Domain');
        $architecture    = Architecture::define()
            ->rule('my.custom.rule', $mustBeFinalRule);

        $this->assertArrayHasKey('my.custom.rule', $architecture->getRules());
    }

    public function testProjectRuleIsAdded(): void
    {
        $psr4SourcePathsRule = new Psr4SourcePathsRule(['src/']);
        $architecture        = Architecture::define()
            ->rule('my.project.rule', $psr4SourcePathsRule);

        $this->assertSame(['my.project.rule' => $psr4SourcePathsRule], $architecture->getRules());
    }

    public function testWithPresetAddsRules(): void
    {
        $architecture = Architecture::define()
            ->layer('Domain', 'src/Domain/')
            ->layer('Application', 'src/Application/')
            ->layer('Infrastructure', 'src/Infrastructure/')
            ->withPreset(Preset::DDD());

        $this->assertArrayHasKey(DddPreset::ENTITY_MUST_BE_FINAL, $architecture->getRules());
        $this->assertArrayHasKey(DddPreset::DOMAIN_NO_DATETIME, $architecture->getRules());
    }

    public function testWithPresetsAddsAllRules(): void
    {
        $architecture = Architecture::define()
            ->layer('Domain', 'src/Domain/')
            ->layer('Application', 'src/Application/')
            ->layer('Infrastructure', 'src/Infrastructure/')
            ->withPresets(Preset::DDD(), Preset::MVC());

        $this->assertArrayHasKey(DddPreset::ENTITY_MUST_BE_FINAL, $architecture->getRules());
    }

    public function testRegisterPresetSourcePathsMergesAndDeduplicatesPaths(): void
    {
        $architecture = Architecture::define();

        $this->assertSame(
            ['src/'],
            $architecture
                ->registerPresetSourcePaths(Psr1Preset::class, ['src/'])
        );

        $this->assertSame(
            ['src/', 'tests/'],
            $architecture->registerPresetSourcePaths(Psr1Preset::class, ['tests/', 'src/'])
        );
    }

    public function testRegisterPresetSourcePathsKeepsPresetScopesIndependent(): void
    {
        $architecture = Architecture::define();

        $architecture->registerPresetSourcePaths(Psr1Preset::class, ['src/']);

        $this->assertSame(
            ['tests/'],
            $architecture->registerPresetSourcePaths(Psr4Preset::class, ['tests/'])
        );
    }

    public function testRegisterPresetSourcePathsNullScopeOverridesExplicitPaths(): void
    {
        $architecture = Architecture::define();

        $architecture->registerPresetSourcePaths(Psr1Preset::class, ['src/']);

        $this->assertNull($architecture->registerPresetSourcePaths(Psr1Preset::class, null));
        $this->assertNull($architecture->registerPresetSourcePaths(Psr1Preset::class, ['tests/']));
    }

    public function testReplaceRuleReplacesExistingRule(): void
    {
        $mustBeFinalRule = new MustBeFinalRule(layer: 'Domain', classNamePattern: '/Entity$/');

        $architecture = Architecture::define()
            ->layer('Domain', 'src/Domain/')
            ->layer('Application', 'src/Application/')
            ->layer('Infrastructure', 'src/Infrastructure/')
            ->withPreset(Preset::DDD())
            ->replaceRule(DddPreset::ENTITY_MUST_BE_FINAL, $mustBeFinalRule);

        $rules = $architecture->getRules();
        $this->assertSame($mustBeFinalRule, $rules[DddPreset::ENTITY_MUST_BE_FINAL]);
    }

    public function testReplaceRuleThrowsIfKeyNotFound(): void
    {
        $this->expectException(RuleNotFoundException::class);

        Architecture::define()
            ->replaceRule('nonexistent.key', new MustBeFinalRule(layer: 'Domain'));
    }

    public function testLayerPatternIsRegistered(): void
    {
        $architecture = Architecture::define()
            ->layerPattern('HTTP', '/^App\\\\HTTP\\\\.*$/');

        $patterns = $architecture->getLayerPatterns();

        $this->assertArrayHasKey('HTTP', $patterns);
        $this->assertSame('/^App\\\\HTTP\\\\.*$/', $patterns['HTTP']['pattern']);
        $this->assertNull($patterns['HTTP']['excludePattern']);
    }

    public function testLayerPatternAcceptsMultiplePatterns(): void
    {
        $architecture = Architecture::define()
            ->layerPattern('Service', [
                '/^App\\\\Service\\\\.*$/',
                '/^App\\\\Application\\\\.*Service$/',
            ]);

        $patterns = $architecture->getLayerPatterns();

        $this->assertSame([
            '/^App\\\\Service\\\\.*$/',
            '/^App\\\\Application\\\\.*Service$/',
        ], $patterns['Service']['pattern']);
        $this->assertNull($patterns['Service']['excludePattern']);
    }

    public function testLayerPatternWithExcludePatternIsRegistered(): void
    {
        $architecture = Architecture::define()
            ->layerPattern('HTTP', '/^App\\\\HTTP\\\\.*$/', '/(Exception|URI)/');

        $patterns = $architecture->getLayerPatterns();

        $this->assertSame('/^App\\\\HTTP\\\\.*$/', $patterns['HTTP']['pattern']);
        $this->assertSame('/(Exception|URI)/', $patterns['HTTP']['excludePattern']);
    }

    public function testLayerPatternAcceptsMultipleExcludePatterns(): void
    {
        $architecture = Architecture::define()
            ->layerPattern('HTTP', '/^App\\\\HTTP\\\\.*$/', [
                '/Exception$/',
                '/^App\\\\HTTP\\\\URI$/',
            ]);

        $patterns = $architecture->getLayerPatterns();

        $this->assertSame('/^App\\\\HTTP\\\\.*$/', $patterns['HTTP']['pattern']);
        $this->assertSame([
            '/Exception$/',
            '/^App\\\\HTTP\\\\URI$/',
        ], $patterns['HTTP']['excludePattern']);
    }

    #[DataProvider('provideReservedSourceLayerNames')]
    public function testLayerPatternRejectsReservedSourceLayerName(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            sprintf(
                'Layer name "%s" is reserved for the path-based Source layer registered via ->layer().',
                $name
            )
        );

        Architecture::define()->layerPattern($name, '/^App\\\\.*$/');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideReservedSourceLayerNames(): iterable
    {
        yield 'bare' => ['Source'];
        yield 'empty brackets' => ['Source[]'];
        yield 'single path' => ['Source[lib/]'];
        yield 'multiple paths' => ['Source[lib/,src/]'];
        yield 'Windows absolute path' => ['Source[C:/project/src/]'];
        yield 'path with spaces' => ['Source[my project/src/]'];
    }

    #[DataProvider('provideNonReservedLayerNames')]
    public function testLayerPatternAcceptsNonReservedLayerName(string $name): void
    {
        $architecture = Architecture::define()->layerPattern($name, '/^App\\\\.*$/');

        $this->assertArrayHasKey($name, $architecture->getLayerPatterns());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNonReservedLayerNames(): iterable
    {
        yield 'prefix' => ['SourceCode'];
        yield 'lowercase' => ['source'];
        yield 'unclosed bracket' => ['Source[lib/'];
        yield 'other name' => ['HTTP'];
    }

    public function testLayerMatcherIsRegisteredInOrderAndReplacedByName(): void
    {
        $modelMatcher     = new AncestorMatcher('Acme\Model');
        $commandMatcher   = new AncestorMatcher('Acme\Command');
        $baseModelMatcher = new AncestorMatcher('Acme\BaseModel');

        $architecture = Architecture::define()
            ->layerMatcher('Model', $modelMatcher)
            ->layerMatcher('Command', $commandMatcher)
            ->layerMatcher('Model', $baseModelMatcher);

        $this->assertSame(
            ['Model' => $baseModelMatcher, 'Command' => $commandMatcher],
            $architecture->getLayerMatchers()
        );
        $this->assertSame([], Architecture::define()->getLayerMatchers());
    }

    #[DataProvider('provideReservedSourceLayerNames')]
    public function testLayerMatcherRejectsReservedSourceLayerName(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            sprintf(
                'Layer name "%s" is reserved for the path-based Source layer registered via ->layer(). '
                . 'Use ->layer() to define source paths, or choose a different name for your layerMatcher().',
                $name
            )
        );

        Architecture::define()->layerMatcher($name, new AncestorMatcher('Acme\Model'));
    }

    public function testRulesetIsRegistered(): void
    {
        $ruleset = [
            'Domain'         => ['Application'],
            'Application'    => ['Domain', 'Infrastructure'],
            'Infrastructure' => [],
        ];

        $architecture = Architecture::define()->ruleset($ruleset);

        $this->assertSame($ruleset, $architecture->getRuleset());
    }

    public function testSkipClassViolationIsSingleDependency(): void
    {
        $architecture = Architecture::define()
            ->skipClassViolation(Foo::class, 'App\\Bar');

        $this->assertSame(
            [Foo::class => ['App\\Bar']],
            $architecture->getClassViolationSkips()
        );
    }

    public function testSkipClassViolationIsMultipleDependencies(): void
    {
        $architecture = Architecture::define()
            ->skipClassViolation(Foo::class, ['App\\Bar', 'App\\Baz']);

        $this->assertSame(
            [Foo::class => ['App\\Bar', 'App\\Baz']],
            $architecture->getClassViolationSkips()
        );
    }

    public function testSkipClassViolationAccumulatesAcrossCalls(): void
    {
        $architecture = Architecture::define()
            ->skipClassViolation(Foo::class, 'App\\Bar')
            ->skipClassViolation(Foo::class, 'App\\Baz')
            ->skipClassViolation('App\\Qux', 'App\\Bar');

        $skips = $architecture->getClassViolationSkips();

        $this->assertSame(['App\\Bar', 'App\\Baz'], $skips[Foo::class]);
        $this->assertSame(['App\\Bar'], $skips['App\\Qux']);
    }

    public function testSkipFunctionViolationAccumulatesAcrossCalls(): void
    {
        $architecture = Architecture::define()
            ->skipFunctionViolation('App\\helper', 'App\\Bar')
            ->skipFunctionViolation('App\\helper', ['App\\Baz', 'App\\qux'])
            ->skipFunctionViolation('App\\bar', 'App\\Bar');

        $this->assertSame(
            ['App\\helper' => ['App\\Bar', 'App\\Baz', 'App\\qux'], 'App\\bar' => ['App\\Bar']],
            $architecture->getFunctionViolationSkips()
        );
    }

    public function testSkipPathsForRulesetAcceptsStringAndArray(): void
    {
        $architecture = Architecture::define()
            ->skipPathsForRuleset('tests/')
            ->skipPathsForRuleset(['fixtures/', 'stubs/']);

        $this->assertSame(['tests/', 'fixtures/', 'stubs/'], $architecture->getRulesetSkipPaths());
    }

    public function testImportAppliesReturnedCallableAndTracksNestedFiles(): void
    {
        $directory = $this->makeTemporaryDirectory('structarmed-import');
        file_put_contents($directory . '/bar.php', <<<'PHP'
            <?php

            use Boundwize\StructArmed\Architecture;

            return static function (Architecture $architecture): void {
                $architecture->layer('Bar', 'module/Bar/src/');
            };

            PHP);
        file_put_contents($directory . '/foo.php', <<<'PHP'
            <?php

            use Boundwize\StructArmed\Architecture;

            return static function (Architecture $architecture): void {
                $architecture
                    ->layer('Foo', 'module/Foo/src/')
                    ->import(__DIR__ . '/bar.php');
            };

            PHP);

        // bar.php again after foo.php imported it: a repeated import is not a cycle
        $architecture = Architecture::define()
            ->layer('App', 'src/')
            ->import($directory . '/foo.php')
            ->import($directory . '/bar.php');

        $this->assertSame(
            ['App' => 'src/', 'Foo' => 'module/Foo/src/', 'Bar' => 'module/Bar/src/'],
            $architecture->getLayers()
        );
        $this->assertSame(
            [realpath($directory . '/bar.php'), realpath($directory . '/foo.php'), realpath($directory . '/bar.php')],
            $architecture->getImportedFiles()
        );
    }

    public function testDocblockDependenciesAreOptInAndTheLastCallWins(): void
    {
        $architecture = Architecture::define();

        $this->assertFalse($architecture->hasDocblockDependencies());
        $this->assertSame($architecture, $architecture->withDocblockDependencies());
        $this->assertTrue($architecture->hasDocblockDependencies());
        $this->assertFalse($architecture->withDocblockDependencies(false)->hasDocblockDependencies());
        $this->assertTrue(
            $architecture->withDocblockDependencies(false)->withDocblockDependencies(true)->hasDocblockDependencies()
        );
    }

    public function testForbidCircularDependenciesKeepsPairsWithNulByteApart(): void
    {
        $architecture = Architecture::define()->forbidCircularDependencies(except: [
            'A'     => "B\0C",
            "A\0B" => 'C',
        ]);

        $this->assertSame(
            [['A', "B\0C"], ["A\0B", 'C']],
            $architecture->getAllowedCircularDependencyPairs()
        );
    }

    public function testCircularDependenciesAreOptInAndTheLastCallWins(): void
    {
        $architecture = Architecture::define();

        $this->assertFalse($architecture->isForbidCircularDependencies());
        $this->assertSame([], $architecture->getAllowedCircularDependencyPairs());
        $this->assertSame($architecture, $architecture->forbidCircularDependencies());
        $this->assertTrue($architecture->isForbidCircularDependencies());
        $this->assertSame([], $architecture->getAllowedCircularDependencyPairs());

        // Either layer of a pair can be the key, and a pair given twice is one pair.
        $architecture->forbidCircularDependencies(except: [
            'Rule'     => ['Core', 'Analyser'],
            'Analyser' => 'Rule',
            'Cache'    => 'Analyser',
        ]);

        $this->assertSame(
            [['Analyser', 'Cache'], ['Analyser', 'Rule'], ['Core', 'Rule']],
            $architecture->getAllowedCircularDependencyPairs()
        );

        // A numeric layer name is an integer as an array key.
        $architecture->forbidCircularDependencies(except: ['1' => '2', 'Core' => ['10']]);

        $this->assertSame([['1', '2'], ['10', 'Core']], $architecture->getAllowedCircularDependencyPairs());

        // A layer named '0' is given as the other layer, as the violation message suggests.
        $architecture->forbidCircularDependencies(except: ['1' => '0']);

        $this->assertSame([['0', '1']], $architecture->getAllowedCircularDependencyPairs());

        // The last call wins.
        $architecture->forbidCircularDependencies(['Core' => 'Preset']);

        $this->assertSame([['Core', 'Preset']], $architecture->getAllowedCircularDependencyPairs());
        $this->assertSame([], $architecture->forbidCircularDependencies()->getAllowedCircularDependencyPairs());
        $this->assertTrue($architecture->isForbidCircularDependencies());

        // The check is turned off again, together with its allowed pairs.
        $architecture->forbidCircularDependencies(['Core' => 'Preset']);

        $this->assertSame($architecture, $architecture->allowCircularDependencies());
        $this->assertFalse($architecture->isForbidCircularDependencies());
        $this->assertSame([], $architecture->getAllowedCircularDependencyPairs());
        $this->assertTrue(
            $architecture->allowCircularDependencies()->forbidCircularDependencies()->isForbidCircularDependencies()
        );
    }

    /**
     * @param array<mixed> $except
     */
    #[DataProvider('provideInvalidCircularDependencyExcept')]
    public function testForbidCircularDependenciesRejectsInvalidExcept(array $except): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'forbidCircularDependencies() expects $except to map a layer name to one or more other layer names,'
            . " such as ['Analyser' => ['Cache', 'Rule']]."
        );

        Architecture::define()->forbidCircularDependencies(except: $except);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function provideInvalidCircularDependencyExcept(): iterable
    {
        yield 'list of pairs' => [[['Analyser', 'Cache']]];
        yield 'list of names' => [['Analyser', 'Cache']];
        yield 'layer named 0 as the only key' => [['0' => '1']];
        yield 'empty layer name' => [['' => 'Cache']];
        yield 'empty other layer name' => [['Analyser' => '']];
        yield 'empty name among the other layers' => [['Analyser' => ['Cache', '']]];
        yield 'layer paired with itself' => [['Analyser' => ['Cache', 'Analyser']]];
        yield 'other layer is not a name' => [['Analyser' => [['Cache']]]];
        yield 'other layer is null' => [['Analyser' => null]];
        yield 'no other layers' => [['Analyser' => []]];
        yield 'no other layers after a valid entry' => [['Analyser' => 'Cache', 'Core' => []]];
        yield 'empty layer name without other layers' => [['' => []]];
    }

    public function testImportedConfigurationSetsDocblockDependencies(): void
    {
        $directory = $this->makeTemporaryDirectory('structarmed-import');
        file_put_contents($directory . '/docblock.php', <<<'PHP'
            <?php

            use Boundwize\StructArmed\Architecture;

            return static function (Architecture $architecture): void {
                $architecture->withDocblockDependencies();
            };

            PHP);

        $architecture = Architecture::define()->import($directory . '/docblock.php');

        $this->assertTrue($architecture->hasDocblockDependencies());
        $this->assertFalse($architecture->withDocblockDependencies(false)->hasDocblockDependencies());
    }

    public function testImportAppliesRelativeFileOfWorkingDirectoryNotOfIncludePath(): void
    {
        $workingDirectory = (string) realpath($this->makeTemporaryDirectory('structarmed-import'));
        $includeDirectory = $this->makeTemporaryDirectory('structarmed-import');

        foreach ([[$workingDirectory, 'Working'], [$includeDirectory, 'Included']] as [$directory, $layer]) {
            file_put_contents($directory . '/module.php', sprintf(<<<'PHP'
                <?php

                use Boundwize\StructArmed\Architecture;

                return static function (Architecture $architecture): void {
                    $architecture->layer('%s', 'src/');
                };

                PHP, $layer));
        }

        $previousWorkingDirectory = (string) getcwd();
        $previousIncludePath      = (string) get_include_path();

        chdir($workingDirectory);
        set_include_path($includeDirectory . PATH_SEPARATOR . $previousIncludePath);

        try {
            $architecture = Architecture::define()->import('module.php');
        } finally {
            set_include_path($previousIncludePath);
            chdir($previousWorkingDirectory);
        }

        // the applied file is the one recorded for the config cache key
        $this->assertSame(['Working' => 'src/'], $architecture->getLayers());
        $this->assertSame([realpath($workingDirectory . '/module.php')], $architecture->getImportedFiles());
    }

    public function testImportThrowsWhenFileDoesNotReturnCallable(): void
    {
        $path = $this->makeTemporaryFile('structarmed-import');
        file_put_contents($path, "<?php\n\nreturn [];\n");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Imported configuration [%s] must return a callable.', $path));

        Architecture::define()->import($path);
    }

    public function testImportThrowsOnCircularImport(): void
    {
        $directory = $this->makeTemporaryDirectory('structarmed-import');
        file_put_contents($directory . '/foo.php', <<<'PHP'
            <?php

            use Boundwize\StructArmed\Architecture;

            return static function (Architecture $architecture): void {
                $architecture->import(__DIR__ . '/bar.php');
            };

            PHP);
        file_put_contents($directory . '/bar.php', <<<'PHP'
            <?php

            use Boundwize\StructArmed\Architecture;

            return static function (Architecture $architecture): void {
                $architecture->import(__DIR__ . '/foo.php');
            };

            PHP);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#^Circular import of configuration \[.+/foo\.php\]\.$#');

        Architecture::define()->import($directory . '/foo.php');
    }

    public function testImportThrowsWhenFileDoesNotExistOrIsNotAFile(): void
    {
        $directory = $this->makeTemporaryDirectory('structarmed-import');

        foreach ([$directory . '/missing.php', $directory] as $path) {
            try {
                Architecture::define()->import($path);
                $this->fail('Expected an InvalidArgumentException for ' . $path);
            } catch (InvalidArgumentException $invalidArgumentException) {
                $this->assertSame(InvalidArgumentException::class, $invalidArgumentException::class);
                $this->assertSame(
                    sprintf('Imported configuration file [%s] does not exist.', $path),
                    $invalidArgumentException->getMessage()
                );
            }
        }
    }

    public function testImportThrowsWhenNestedImportedFileDoesNotExist(): void
    {
        // __DIR__ in the imported file is symlink-resolved
        $directory = (string) realpath($this->makeTemporaryDirectory('structarmed-import'));
        file_put_contents($directory . '/foo.php', <<<'PHP'
            <?php

            use Boundwize\StructArmed\Architecture;

            return static function (Architecture $architecture): void {
                $architecture->import(__DIR__ . '/missing.php');
            };

            PHP);

        $architecture = Architecture::define();

        try {
            $architecture->import($directory . '/foo.php');
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertSame(
                sprintf('Imported configuration file [%s] does not exist.', $directory . '/missing.php'),
                $invalidArgumentException->getMessage()
            );
        }

        // the failed import is no longer in progress, so a retry is not reported as circular
        file_put_contents($directory . '/missing.php', "<?php\n\nreturn static function (): void {\n};\n");

        $this->assertSame(
            [realpath($directory . '/missing.php'), realpath($directory . '/foo.php')],
            $architecture->import($directory . '/foo.php')->getImportedFiles()
        );
    }
}
