<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Analyser\Analyser;
use Boundwize\StructArmed\Analyser\AnalyserOptions;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\Dependency\CircularDependencyDetector;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Cache\AnalysisCacheMetadataFactory;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Cli\AnalyseCommand;
use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Exception\ViolationsFoundException;
use Boundwize\StructArmed\PHPUnit\StructArmedExtension;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use ReflectionClass;

use function array_map;
use function chdir;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function getenv;
use function is_dir;
use function iterator_to_array;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function preg_match;
use function preg_match_all;
use function putenv;
use function sort;
use function sprintf;
use function touch;
use function unlink;

/**
 * Architecture::forbidCircularDependencies() from the config down to the
 * reported violations, in every runner and cache state.
 */
#[CoversClass(AnalyseCommand::class)]
#[CoversClass(Analyser::class)]
#[CoversClass(AnalysisCacheMetadataFactory::class)]
#[CoversClass(Architecture::class)]
#[CoversClass(CircularDependencyDetector::class)]
#[CoversClass(StructArmedExtension::class)]
final class CircularDependenciesTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const CORE_PRODUCT_MESSAGE = 'Layers [Core] and [Storefront] depend on each other:'
        . " [App\Core\Product] uses [App\Storefront\Cart]. Allow with except: ['Core' => 'Storefront']";

    private const CORE_PRODUCT = 'circular.Core: ' . self::CORE_PRODUCT_MESSAGE;

    private const CORE_REGISTRY = 'circular.Core: Layers [Core] and [Other] depend on each other:'
        . " [App\Core\Registry] uses [App\Other\Helper]. Allow with except: ['Core' => 'Other']";

    private const OTHER_HELPER = 'circular.Other: Layers [Other] and [Core] depend on each other:'
        . " [App\Other\Helper] uses [App\Core\Registry]. Allow with except: ['Core' => 'Other']";

    private const STOREFRONT_CART = 'circular.Storefront: Layers [Storefront] and [Core] depend on each other:'
        . " [App\Storefront\Cart] uses [App\Core\Product]. Allow with except: ['Core' => 'Storefront']";

    private const STOREFRONT_CHECKOUT = 'circular.Storefront: Layers [Storefront] and [Core] depend on each other:'
        . " [App\Storefront\Checkout] uses [App\Core\Product]. Allow with except: ['Core' => 'Storefront']";

    // Inherited from Checkout.
    private const STOREFRONT_EXPRESS = 'circular.Storefront: Layers [Storefront] and [Core] depend on each other:'
        . " [App\Storefront\ExpressCheckout] uses [App\Core\Product]."
        . " Allow with except: ['Core' => 'Storefront']";

    private const LOOP_MESSAGE = 'Layers form a circular dependency'
        . ' [Billing → Shipping → Warehouse → Billing]: [App\Billing\Invoice] uses [App\Shipping\Parcel].'
        . " Allow with except: ['Billing' => 'Shipping']";

    private const LOOP = 'circular.Billing: ' . self::LOOP_MESSAGE;

    private const CLASS_TEMPLATE = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\%s;

%s
PHP;

    private const IMPORTED_CONFIG = <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return static function (Architecture $architecture): void {
    %s
};

PHP;

    private const CONDITIONAL_OPTION = <<<'PHP'
if (! is_file(__DIR__ . '/enabled')) {
        $architecture->allowCircularDependencies();
    } elseif (is_file(__DIR__ . '/allowed')) {
        $architecture->forbidCircularDependencies(['Storefront' => 'Core']);
    }
PHP;

    public function testOffByDefaultAndReportedOnTheWeakerSideInEveryRunner(): void
    {
        $basePath = $this->makeProject();
        $runners  = [
            'sequential'     => [AnalyserOptions::sequential(), []],
            'forked workers' => [AnalyserOptions::parallel(2), []],
            "exec'd workers" => [AnalyserOptions::parallel(2), ['pcntl_fork']],
        ];

        foreach ($runners as $runner => [$analyserOptions, $missingFunctions]) {
            $GLOBALS['mock_missing_functions'] = $missingFunctions;

            try {
                $this->assertSame([], $this->violations($basePath, $this->architecture(), $analyserOptions), $runner);
                $this->assertSame(
                    [],
                    $this->violations(
                        $basePath,
                        $this->architecture()->forbidCircularDependencies()->allowCircularDependencies(),
                        $analyserOptions
                    ),
                    $runner
                );
                // One reference from Core, three from Storefront.
                $this->assertSame(
                    [self::CORE_PRODUCT],
                    $this->violations(
                        $basePath,
                        $this->architecture()->forbidCircularDependencies(),
                        $analyserOptions
                    ),
                    $runner
                );
            } finally {
                $GLOBALS['mock_missing_functions'] = [];
            }
        }
    }

    public function testLoopsOneWayDependenciesAndAllowedPairs(): void
    {
        $basePath = $this->makeProject();
        $loop     = $this->architecture()
            ->layer('Billing', 'src/Billing/')
            ->layer('Shipping', 'src/Shipping/')
            ->layer('Warehouse', 'src/Warehouse/');

        // Billing → Shipping → Warehouse → Billing, and Warehouse → Core one way.
        $this->assertSame(
            [self::LOOP, self::CORE_PRODUCT],
            $this->violations($basePath, $loop->forbidCircularDependencies())
        );
        $this->assertSame(
            [self::LOOP],
            $this->violations($basePath, $loop->forbidCircularDependencies(except: ['Core' => 'Storefront']))
        );
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations($basePath, $loop->forbidCircularDependencies(except: ['Warehouse' => ['Shipping']]))
        );
        $this->assertSame(
            [],
            $this->violations($basePath, $loop->forbidCircularDependencies(except: [
                'Storefront' => 'Core',
                'Billing'    => ['Warehouse'],
            ]))
        );

        // With Core → Billing, the loop is in one group of connected layers
        // with the Core ↔ Storefront pair. It is reported next to the pair, so
        // that a baseline holding the pair does not let a loop added later pass.
        file_put_contents($basePath . '/src/Core/Ledger.php', $this->classSource('Core', <<<'PHP'
use App\Billing\Invoice;

final class Ledger
{
    public function __construct(public ?Invoice $invoice = null)
    {
    }
}

PHP));

        $this->assertSame(
            [self::LOOP, self::CORE_PRODUCT],
            $this->violations($basePath, $loop->forbidCircularDependencies())
        );
        $this->assertSame(
            [self::LOOP],
            $this->violations($basePath, $loop->forbidCircularDependencies(except: ['Core' => 'Storefront']))
        );

        unlink($basePath . '/src/Core/Ledger.php');

        // A pair the ruleset allows in both directions is still a circle.
        $allowed = $this->architecture();

        $this->assertSame([], $this->violations($basePath, $allowed));
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations($basePath, $allowed->forbidCircularDependencies())
        );

        // The check needs a ruleset: without one, or with an empty one, nothing is reported.
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                Architecture::define()
                    ->layer('Core', 'src/Core/')
                    ->layer('Storefront', 'src/Storefront/')
                    ->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [],
            $this->violations($basePath, $this->architecture()->ruleset([])->forbidCircularDependencies())
        );

        // A ruleset violation of one direction stays ahead of the circular one.
        $this->assertSame(
            [
                'ruleset.Core: Class [App\Core\Product] in layer [Core] must not depend on'
                    . ' [App\Storefront\Cart] which belongs to layer [Storefront]',
                self::CORE_PRODUCT,
            ],
            $this->violations(
                $basePath,
                $this->architecture()->ruleset(['Core' => []])->forbidCircularDependencies(),
                sorted: false
            )
        );
    }

    public function testSuggestedExceptEntryIsAccepted(): void
    {
        foreach ([['Storefront', 'Core'], ['2', '1'], ['10', 'Core']] as [$layer, $dependencyLayer]) {
            $circularDependencyDetector = new CircularDependencyDetector();

            foreach ([[$layer, $dependencyLayer], [$dependencyLayer, $layer]] as [$from, $to]) {
                $circularDependencyDetector->addReference(
                    new ClassNode('App\\' . $from . '\\Foo', '/src/Foo.php', 1, $from, null, false, true, false, false),
                    'App\\' . $to . '\\Foo',
                    $to
                );
            }

            foreach ($circularDependencyDetector->violations() as $violation) {
                $this->assertSame(
                    1,
                    preg_match("/ Allow with except: \\['(.+)' => '(.+)'\\]$/", $violation->message, $matches)
                );

                // The suggestion is PHP code: as an array literal, a numeric
                // layer name becomes an integer key.
                $allowedPairs = Architecture::define()
                    ->forbidCircularDependencies(except: [$matches[1] ?? '' => $matches[2] ?? ''])
                    ->getAllowedCircularDependencyPairs();

                $this->assertCount(1, $allowedPairs);
                $this->assertEqualsCanonicalizing([$layer, $dependencyLayer], $allowedPairs[0]);
            }
        }
    }

    public function testNumericLayerNamesWorkInEveryRunnerAndCacheState(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-circular-numeric-layers');
        $uses     = <<<'PHP'
final class %s
{
    public function __construct(public ?\App\%s $dependency = null)
    {
    }
}

PHP;

        $this->writeSources($basePath, [
            'src/Core/Product.php' => ['Core', sprintf($uses, 'Product', 'Store\Cart')],
            'src/Store/Cart.php'   => ['Store', sprintf($uses, 'Cart', 'Core\Product')],
            'src/Ten/Thing.php'    => ['Ten', sprintf($uses, 'Thing', 'Core\Product')],
        ]);
        // A numeric layer name is an integer as an array key, in the layers,
        // the ruleset and the allowed pairs alike.
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

$architecture = Architecture::define();

is_file(__DIR__ . '/pattern')
    ? $architecture
        ->layerPattern('0', '/^App\\\\Core\\\\/')
        ->layerPattern('1', '/^App\\\\Store\\\\/')
        ->layerPattern('10', '/^App\\\\Ten\\\\/')
    : $architecture
        ->layer('0', 'src/Core/')
        ->layer('1', 'src/Store/')
        ->layer('10', 'src/Ten/');

return $architecture
    ->ruleset(['0' => ['1'], '1' => ['0'], '10' => ['1']])
    ->forbidCircularDependencies(except: is_file(__DIR__ . '/allowed') ? ['1' => '0'] : []);

PHP);

        $ruleset  = 'ruleset.10: Class [App\Ten\Thing] in layer [10] must not depend on'
            . ' [App\Core\Product] which belongs to layer [0]';
        $circular = [
            'Layers [0] and [1] depend on each other: [App\Core\Product] uses [App\Store\Cart].'
                . " Allow with except: ['1' => '0']",
            'Layers [1] and [0] depend on each other: [App\Store\Cart] uses [App\Core\Product].'
                . " Allow with except: ['1' => '0']",
        ];
        $reported = ['circular.0: ' . $circular[0], 'circular.1: ' . $circular[1], $ruleset];
        $uncached = ['--no-cache', '--disable-parallel'];

        foreach (['path', 'pattern'] as $kind) {
            if ($kind === 'pattern') {
                touch($basePath . '/pattern');
            }

            foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
                $this->assertSame(
                    $reported,
                    $this->violations($basePath, $this->configuredArchitecture($basePath), $analyserOptions),
                    $kind
                );
            }

            // The second run reads the layers of every node from the cache.
            $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache-' . $kind);

            foreach (['cold', 'hot'] as $cacheState) {
                $this->assertSame(
                    $reported,
                    $this->violations(
                        $basePath,
                        $this->configuredArchitecture($basePath),
                        analysisResultCache: $analysisResultCache
                    ),
                    $kind . ', ' . $cacheState . ' cache'
                );
            }

            $this->assertSame($circular, $this->analyse($basePath, $uncached), $kind);
            $this->assertSame($circular, $this->analyse($basePath), $kind);
            $this->assertSame($circular, $this->analyse($basePath), $kind);

            // The suggested except entry, read back from the message.
            $this->assertSame(1, preg_match("/ Allow with except: \\['(.+)' => '(.+)'\\]$/", $circular[0], $matches));
            $this->assertSame(
                [$ruleset],
                $this->violations(
                    $basePath,
                    $this->configuredArchitecture($basePath)
                        ->forbidCircularDependencies(except: [$matches[1] ?? '' => $matches[2] ?? ''])
                ),
                $kind
            );

            // The same entry, as the config file holds it.
            touch($basePath . '/allowed');

            $this->assertSame(
                [$ruleset],
                $this->violations($basePath, $this->configuredArchitecture($basePath)),
                $kind
            );
            $this->assertSame([], $this->analyse($basePath), $kind);
            $this->assertSame([], $this->analyse($basePath, $uncached), $kind);

            unlink($basePath . '/allowed');
        }
    }

    public function testSkipsNameTheDeclaredClassWhateverTheLetterCaseOfTheReference(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-circular-skip-letter-case');
        $uses     = <<<'PHP'
final class %s
{
    public function __construct(public ?\App\%s $first = null, public ?\App\%s $second = null)
    {
    }
}

PHP;

        // Every reference from Core spells the class Cart as CART.
        $this->writeSources($basePath, [
            'src/Core/Product.php'   => ['Core', sprintf($uses, 'Product', 'Store\CART', 'Store\CART')],
            'src/Core/Catalog.php'   => ['Core', sprintf($uses, 'Catalog', 'Store\CART', 'Store\CART')],
            'src/Core/functions.php' => [
                'Core',
                <<<'PHP'
function make(): object
{
    return new \App\Store\CART();
}

function build(): object
{
    return new \App\Store\CART();
}

PHP,
            ],
            'src/Store/Cart.php'     => ['Store', sprintf($uses, 'Cart', 'Core\Product', 'Core\Catalog')],
        ]);

        $ruleset  = static fn (string $node): string => 'ruleset.Core: ' . $node
            . ' in layer [Core] must not depend on [App\Store\CART] which belongs to layer [Store]';
        $circular = static fn (string $layer, string $other, string $node, string $dependency): string => sprintf(
            'circular.%s: Layers [%s] and [%s] depend on each other: [%s] uses [%s].'
                . " Allow with except: ['Core' => 'Store']",
            $layer,
            $layer,
            $other,
            $node,
            $dependency
        );

        $architecture = static fn (): Architecture => Architecture::define()
            ->layer('Core', 'src/Core/')
            ->layer('Store', 'src/Store/')
            ->ruleset(['Core' => [], 'Store' => ['Core']])
            ->forbidCircularDependencies();

        $storeUsesCatalog = $circular('Store', 'Core', 'App\Store\Cart', 'App\Core\Catalog');
        $storeUsesProduct = $circular('Store', 'Core', 'App\Store\Cart', 'App\Core\Product');

        $states = [
            // Four references from Core, two from Store.
            'no skip' => [
                $architecture(),
                [
                    $storeUsesCatalog,
                    $storeUsesProduct,
                    $ruleset('Class [App\Core\Catalog]'),
                    $ruleset('Class [App\Core\Product]'),
                    $ruleset('Function [App\Core\build()]'),
                    $ruleset('Function [App\Core\make()]'),
                ],
            ],
            // The skips name the class as declared. Catalog and build() are
            // of the same layer and still reported: two references each way.
            'skipped by class name' => [
                $architecture()
                    ->skipClassViolation('App\Core\Product', 'App\Store\Cart')
                    ->skipFunctionViolation('App\Core\make', 'App\Store\Cart'),
                [
                    $circular('Core', 'Store', 'App\Core\Catalog', 'App\Store\Cart'),
                    $circular('Core', 'Store', 'App\Core\build()', 'App\Store\Cart'),
                    $storeUsesCatalog,
                    $storeUsesProduct,
                    $ruleset('Class [App\Core\Catalog]'),
                    $ruleset('Function [App\Core\build()]'),
                ],
            ],
            // A skip that spells the name as the reference does was honoured before.
            'skipped as referenced' => [
                $architecture()
                    ->skipClassViolation('App\Core\Product', 'App\Store\CART')
                    ->skipClassViolation('App\Core\Catalog', 'App\Store\Cart')
                    ->skipFunctionViolation('App\Core\make', 'App\Store\CART')
                    ->skipFunctionViolation('App\Core\build', 'App\Store\Cart'),
                [],
            ],
        ];

        foreach ($states as $state => [$stateArchitecture, $expected]) {
            foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
                $this->assertSame(
                    $expected,
                    $this->violations($basePath, $stateArchitecture, $analyserOptions),
                    $state
                );
            }

            $analysisResultCache = new AnalysisResultCache($basePath, new FileHashProvider(), 'cache-' . $state);

            foreach (['cold', 'hot'] as $cacheState) {
                $this->assertSame(
                    $expected,
                    $this->violations($basePath, $stateArchitecture, analysisResultCache: $analysisResultCache),
                    $state . ', ' . $cacheState . ' cache'
                );
            }
        }

        // A constant or a function named like the class, in any letter case,
        // is not the class: a skip of the class leaves it reported, and the
        // name of a constant is case-sensitive.
        $this->writeSources($basePath, [
            'src/Store/functions.php'      => [
                'Store',
                <<<'PHP'
const CART = 1;

function cart(): int
{
    return 1;
}

PHP,
            ],
            'src/Core/Quota.php'           => [
                'Core',
                <<<'PHP'
final class Quota
{
    public function limit(): int
    {
        return \App\Store\CART + \App\Store\CART();
    }
}

PHP,
            ],
            'src/Core/quota_functions.php' => [
                'Core',
                <<<'PHP'
function limit(): int
{
    return \App\Store\CART;
}

function call(): int
{
    return \App\Store\CART();
}

PHP,
            ],
        ]);

        $patterns = static fn (): Architecture => Architecture::define()
            ->layerPattern('Core', '/^App\\\\Core\\\\/')
            ->layerPattern('Store', '/^App\\\\Store\\\\/')
            ->ruleset(['Core' => []])
            ->skipClassViolation('App\Core\Product', 'App\Store\Cart')
            ->skipClassViolation('App\Core\Catalog', 'App\Store\Cart')
            ->skipFunctionViolation('App\Core\make', 'App\Store\Cart')
            ->skipFunctionViolation('App\Core\build', 'App\Store\Cart')
            ->skipClassViolation('App\Core\Quota', 'App\Store\Cart')
            ->skipFunctionViolation('App\Core\limit', 'App\Store\Cart')
            ->skipFunctionViolation('App\Core\call', 'App\Store\Cart');

        $this->assertSame(
            [
                $ruleset('Class [App\Core\Quota]'),
                $ruleset('Function [App\Core\call()]'),
                $ruleset('Function [App\Core\limit()]'),
            ],
            $this->violations($basePath, $patterns())
        );
        $this->assertSame(
            [$ruleset('Function [App\Core\call()]')],
            $this->violations(
                $basePath,
                $patterns()
                    ->skipClassViolation('App\Core\Quota', ['App\Store\Cart', 'App\Store\CART'])
                    ->skipFunctionViolation('App\Core\limit', 'App\Store\CART')
            )
        );
    }

    public function testSourceNestedAndSharedLayersCauseNoFalsePositives(): void
    {
        $basePath = $this->makeProject();

        // App\Core\Registry and App\Other\Helper use each other, and Helper is
        // in no layer but the scan scope, synthesised or declared.
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()->layer('Source', 'src/')->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()->layer('Source[other]', 'src/Other/')->forbidCircularDependencies()
            )
        );

        // As a layer of its own, Other forms a pair with Core, one reference each way.
        $this->assertSame(
            [
                self::CORE_REGISTRY,
                self::CORE_PRODUCT,
                self::OTHER_HELPER,
            ],
            $this->violations(
                $basePath,
                $this->architecture()->layer('Other', 'src/Other/')->forbidCircularDependencies()
            )
        );

        // A layer nested in Core: its classes are in Core as well.
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()->layer('Pricing', 'src/Core/Pricing/')->forbidCircularDependencies()
            )
        );

        // A layer shared by both sides of the pair.
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()
                    ->layerPattern('Commerce', '/^App\\\\(Core|Storefront)\\\\/')
                    ->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()->layer('Application', 'src/')->forbidCircularDependencies()
            )
        );
    }

    public function testSkipsAndDocblockDependenciesShapeTheGraph(): void
    {
        $basePath = $this->makeProject();
        $both     = [self::CORE_PRODUCT, self::STOREFRONT_CART];

        // Without Checkout and the ExpressCheckout inheriting from it, the
        // counts are equal.
        $this->assertSame(
            $both,
            $this->violations(
                $basePath,
                $this->architecture()
                    ->skipPath('src/Storefront/Checkout.php')
                    ->skipPath('src/Storefront/Express*')
                    ->forbidCircularDependencies()
            )
        );

        // A skipped class is no dependency either.
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()->skipPath('src/Storefront/Cart.php')->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()->skipPath('src/Core/Product.php')->forbidCircularDependencies()
            )
        );

        // A ruleset skip path leaves out the references of its files, as in
        // the ruleset checks: without those of Product, there is no circle.
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()->skipPathsForRuleset('src/Core/Product.php')->forbidCircularDependencies()
            )
        );

        // Its files are still dependencies: Product uses the skipped Cart,
        // and Checkout and ExpressCheckout keep Storefront ahead of Core.
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()->skipPathsForRuleset('src/Storefront/Cart.php')->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            $both,
            $this->violations(
                $basePath,
                $this->architecture()
                    ->skipPathsForRuleset(['src/Storefront/Checkout.php', 'src/Storefront/Express*'])
                    ->forbidCircularDependencies()
            )
        );

        // The same with a pre-resolved file list that still holds the skipped file.
        $analyser = new Analyser($basePath);
        $skipped  = $this->architecture()->skipPath('src/Storefront/Cart.php')->forbidCircularDependencies();

        $this->assertFalse(
            $analyser->analyse(
                $skipped,
                [],
                null,
                AnalyserOptions::sequential(),
                $analyser->filesForAnalysis($this->architecture())
            )->hasViolations()
        );

        $this->assertSame(
            $both,
            $this->violations(
                $basePath,
                $this->architecture()
                    ->skipClassViolation('App\Storefront\Checkout', 'App\Core\Product')
                    ->skipClassViolation('App\Storefront\ExpressCheckout', 'App\Core\Product')
                    ->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()
                    ->skipClassViolation('App\Core\Product', 'App\Storefront\Cart')
                    ->forbidCircularDependencies()
            )
        );

        // Core\Pricing\Money names Cart, Checkout and ExpressCheckout in its
        // docblocks, which leaves Storefront with fewer references than Core.
        $this->assertSame(
            [self::STOREFRONT_CART, self::STOREFRONT_CHECKOUT, self::STOREFRONT_EXPRESS],
            $this->violations(
                $basePath,
                $this->architecture()->withDocblockDependencies()->forbidCircularDependencies()
            )
        );
    }

    public function testNamedFunctionsCountAsReferences(): void
    {
        $basePath = $this->makeProject();

        file_put_contents($basePath . '/src/Core/functions.php', $this->classSource('Core', <<<'PHP'
use App\Storefront\Cart;
use App\Storefront\ExpressCheckout;

// The second spelling of Cart is the same class, counted once. A function or
// a constant named like the class Checkout is not that class.
function make_cart(?\app\storefront\cart $same = null, ?ExpressCheckout $expressCheckout = null): Cart
{
    \App\Storefront\checkout(\App\Storefront\Checkout);

    return new Cart();
}

PHP));
        // In no layer but the scan scope.
        file_put_contents($basePath . '/src/Other/functions.php', $this->classSource('Other', <<<'PHP'
use App\Core\Registry;

function make_registry(): Registry
{
    return new Registry();
}

PHP));

        $makeCart        = 'circular.Core: Layers [Core] and [Storefront] depend on each other:'
            . ' [App\Core\make_cart()] uses [App\Storefront\Cart].'
            . " Allow with except: ['Core' => 'Storefront']";
        $makeCartExpress = 'circular.Core: Layers [Core] and [Storefront] depend on each other:'
            . ' [App\Core\make_cart()] uses [App\Storefront\ExpressCheckout].'
            . " Allow with except: ['Core' => 'Storefront']";

        // The function brings Core to the three references of Storefront.
        $this->assertSame(
            [
                self::CORE_PRODUCT,
                $makeCart,
                $makeCartExpress,
                self::STOREFRONT_CART,
                self::STOREFRONT_CHECKOUT,
                self::STOREFRONT_EXPRESS,
            ],
            $this->violations($basePath, $this->architecture()->forbidCircularDependencies())
        );

        $this->assertSame(
            [self::CORE_PRODUCT, $makeCart],
            $this->violations(
                $basePath,
                $this->architecture()
                    ->skipFunctionViolation('App\Core\make_cart', 'App\Storefront\ExpressCheckout')
                    ->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()
                    ->skipFunctionViolation(
                        'App\Core\make_cart',
                        ['App\Storefront\Cart', 'App\Storefront\ExpressCheckout']
                    )
                    ->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()->skipPath('src/Core/functions.php')->forbidCircularDependencies()
            )
        );

        // A ruleset skip path leaves out the references of its functions too.
        $this->assertSame(
            [self::CORE_PRODUCT],
            $this->violations(
                $basePath,
                $this->architecture()->skipPathsForRuleset('src/Core/functions.php')->forbidCircularDependencies()
            )
        );
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $this->architecture()->forbidCircularDependencies(['Core' => 'Storefront'])
            )
        );
    }

    public function testLayerAllowedThroughRulesetReferenceTakesPartInCircle(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-circular-reference');

        // A may use B only through `+X`, which is X and the layers X may use.
        $architecture = static fn (): Architecture => Architecture::define()
            ->layer('A', 'src/A/')
            ->layer('B', 'src/B/')
            ->layer('C', 'src/C/')
            ->layer('X', 'src/X/')
            ->ruleset(['A' => ['+X'], 'X' => ['B', 'C'], 'B' => ['A']])
            ->forbidCircularDependencies();

        $this->writeSources($basePath, [
            'src/A/Thing.php' => [
                'A',
                <<<'PHP'
final class Thing
{
}

PHP,
            ],
            'src/B/Item.php'  => [
                'B',
                <<<'PHP'
final class Item
{
    public function __construct(public ?\App\A\Thing $thing = null)
    {
    }
}

PHP,
            ],
            'src/C/Part.php'  => [
                'C',
                <<<'PHP'
final class Part
{
}

PHP,
            ],
            'src/X/Box.php'   => [
                'X',
                <<<'PHP'
final class Box
{
    public function __construct(public ?\App\B\Item $item = null, public ?\App\C\Part $part = null)
    {
    }
}

PHP,
            ],
        ]);

        $runners = [
            'sequential' => AnalyserOptions::sequential(),
            'parallel'   => AnalyserOptions::parallel(2),
        ];

        // The ruleset allows the circle A → B → A, but no code of A uses B.
        foreach ($runners as $runner => $analyserOptions) {
            $this->assertSame([], $this->violations($basePath, $architecture(), $analyserOptions), $runner);
        }

        file_put_contents($basePath . '/src/A/Thing.php', $this->classSource('A', <<<'PHP'
final class Thing
{
    public function __construct(public ?\App\B\Item $item = null)
    {
    }
}

PHP));

        // The reference is recorded on B, the layer of the class, not on X.
        foreach ($runners as $runner => $analyserOptions) {
            $this->assertSame(
                [
                    'circular.A: Layers [A] and [B] depend on each other:'
                    . " [App\A\Thing] uses [App\B\Item]. Allow with except: ['A' => 'B']",
                    'circular.B: Layers [B] and [A] depend on each other:'
                    . " [App\B\Item] uses [App\A\Thing]. Allow with except: ['A' => 'B']",
                ],
                $this->violations($basePath, $architecture(), $analyserOptions),
                $runner
            );
        }
    }

    public function testFunctionsAndClassesReferToEachOther(): void
    {
        $thing = <<<'PHP'
final class Thing
{
}

PHP;
        $item  = <<<'PHP'
final class Item
{
    public function __construct(public ?\App\A\Thing $thing = null)
    {
    }
}

PHP;

        $itemUsesThing = 'circular.B: Layers [B] and [A] depend on each other:'
            . " [App\B\Item] uses [App\A\Thing]. Allow with except: ['A' => 'B']";

        $scenarios = [
            'function uses class'    => [
                [
                    'src/A/Thing.php'     => $thing,
                    'src/A/functions.php' => <<<'PHP'
function make(): \App\B\Item
{
    return new \App\B\Item();
}

PHP,
                    'src/B/Item.php'      => $item,
                ],
                [
                    'circular.A: Layers [A] and [B] depend on each other:'
                    . " [App\A\make()] uses [App\B\Item]. Allow with except: ['A' => 'B']",
                    $itemUsesThing,
                ],
            ],
            'class uses function'    => [
                [
                    'src/A/Thing.php'     => <<<'PHP'
final class Thing
{
    public function label(): string
    {
        return \App\B\label();
    }
}

PHP,
                    'src/B/Item.php'      => $item,
                    'src/B/functions.php' => <<<'PHP'
function label(): string
{
    return 'name';
}

PHP,
                ],
                [
                    'circular.A: Layers [A] and [B] depend on each other:'
                    . " [App\A\Thing] uses [App\B\label()]. Allow with except: ['A' => 'B']",
                    $itemUsesThing,
                ],
            ],
            'function uses function' => [
                [
                    'src/A/functions.php' => <<<'PHP'
// Function names are case-insensitive: both spellings are one function. A
// function of the same layer is no reference.
function make(): string
{
    return \App\B\label() . \App\B\LABEL() . suffix();
}

function suffix(): string
{
    return '!';
}

PHP,
                    'src/B/functions.php' => <<<'PHP'
function label(): string
{
    return \App\A\suffix();
}

PHP,
                ],
                [
                    'circular.A: Layers [A] and [B] depend on each other:'
                    . " [App\A\make()] uses [App\B\label()]. Allow with except: ['A' => 'B']",
                    'circular.B: Layers [B] and [A] depend on each other:'
                    . " [App\B\label()] uses [App\A\suffix()]. Allow with except: ['A' => 'B']",
                ],
            ],
        ];

        $architecture = static fn (): Architecture => Architecture::define()
            ->layer('A', 'src/A/')
            ->layer('B', 'src/B/')
            ->ruleset(['A' => ['B'], 'B' => ['A']])
            ->forbidCircularDependencies();

        foreach ($scenarios as $scenario => [$files, $expected]) {
            $basePath = $this->makeTemporaryDirectory('structarmed-circular-functions');

            file_put_contents($basePath . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');

            foreach ($files as $file => $body) {
                $path = $basePath . '/' . $file;

                if (! is_dir(dirname($path))) {
                    mkdir(dirname($path), 0777, true);
                }

                file_put_contents($path, $this->classSource(dirname($file) === 'src/A' ? 'A' : 'B', $body));
            }

            $this->assertSame($expected, $this->violations($basePath, $architecture()), $scenario);
        }

        // $basePath is the project of the last scenario. The call is skipped
        // by the declared name of the function, in either spelling.
        $this->assertSame(
            [],
            $this->violations(
                $basePath,
                $architecture()->skipFunctionViolation('App\A\make', 'App\B\label')
            )
        );
        $this->assertSame(
            [],
            $this->violations($basePath, $architecture()->skipPath('src/B/functions.php'))
        );
    }

    public function testInheritedFunctionCallsAreReferencesUnlikeUnqualifiedOnes(): void
    {
        $architecture = Architecture::define()
            ->layer('A', 'src/A/')
            ->layer('B', 'src/B/')
            ->ruleset(['A' => ['B'], 'B' => ['A']])
            ->forbidCircularDependencies();

        // One namespace in two layers: an unqualified call to a function of
        // another file may fall back to a global function, scanned or not, so
        // it is no reference.
        $unqualified = $this->makeTemporaryDirectory('structarmed-circular-functions');

        $this->writeSources($unqualified, [
            'src/A/functions.php' => [
                'Shared',
                <<<'PHP'
function first(): void
{
    second();
}

PHP,
            ],
            'src/A/Caller.php'    => [
                'Shared',
                <<<'PHP'
final class Caller
{
    public function call(): void
    {
        second();
    }
}

PHP,
            ],
            'src/B/functions.php' => [
                'Shared',
                <<<'PHP'
function second(): void
{
    first();
    new Caller();
}

PHP,
            ],
        ]);

        file_put_contents($unqualified . '/src/globals.php', <<<'PHP'
<?php

declare(strict_types=1);

function first(): void
{
}

function second(): void
{
}

PHP);

        $this->assertSame([], $this->violations($unqualified, $architecture));

        // A class calls what its traits and parents call.
        $inherited = $this->makeTemporaryDirectory('structarmed-circular-functions');

        $this->writeSources($inherited, [
            'src/A/SendsMail.php' => [
                'A',
                <<<'PHP'
trait SendsMail
{
    public function send(): void
    {
        \App\B\send_mail();
    }
}

PHP,
            ],
            'src/A/Invoice.php'   => [
                'A',
                <<<'PHP'
class Invoice
{
    use SendsMail;
}

PHP,
            ],
            'src/A/Reminder.php'  => [
                'A',
                <<<'PHP'
final class Reminder extends Invoice
{
    // Reached a second time through Invoice.
    use SendsMail;

    public function send(): void
    {
        \App\B\send_mail();
    }
}

PHP,
            ],
            'src/B/functions.php' => [
                'B',
                <<<'PHP'
function send_mail(): array
{
    return [\App\A\Invoice::class, \App\A\Reminder::class, \App\A\SendsMail::class];
}

PHP,
            ],
        ]);

        $this->assertSame(
            [
                'circular.A: Layers [A] and [B] depend on each other:'
                . " [App\A\Invoice] uses [App\B\send_mail()]. Allow with except: ['A' => 'B']",
                'circular.A: Layers [A] and [B] depend on each other:'
                . " [App\A\Reminder] uses [App\B\send_mail()]. Allow with except: ['A' => 'B']",
                'circular.A: Layers [A] and [B] depend on each other:'
                . " [App\A\SendsMail] uses [App\B\send_mail()]. Allow with except: ['A' => 'B']",
                'circular.B: Layers [B] and [A] depend on each other:'
                . " [App\B\send_mail()] uses [App\A\Invoice]. Allow with except: ['A' => 'B']",
                'circular.B: Layers [B] and [A] depend on each other:'
                . " [App\B\send_mail()] uses [App\A\Reminder]. Allow with except: ['A' => 'B']",
                'circular.B: Layers [B] and [A] depend on each other:'
                . " [App\B\send_mail()] uses [App\A\SendsMail]. Allow with except: ['A' => 'B']",
            ],
            $this->violations($inherited, $architecture)
        );
    }

    public function testOnlyExplicitCallsToFunctionsOfOtherFilesAreReferences(): void
    {
        $architecture = Architecture::define()
            ->layer('A', 'src/A/')
            ->layer('B', 'src/B/')
            ->ruleset(['A' => ['B'], 'B' => ['A']])
            ->forbidCircularDependencies();

        $shadow = [
            'Shared',
            <<<'PHP'
function strlen(string $string): int
{
    return \App\Shared\first() + (new Caller())->call();
}

PHP,
        ];

        // One namespace in two layers: strlen() only reaches App\Shared\strlen()
        // where its file is loaded, as a test mock is.
        $shadowed = $this->makeTemporaryDirectory('structarmed-circular-shadows');

        $this->writeSources($shadowed, [
            'src/A/functions.php' => [
                'Shared',
                <<<'PHP'
function first(): int
{
    return strlen('first');
}

PHP,
            ],
            'src/A/Caller.php'    => [
                'Shared',
                <<<'PHP'
class Caller
{
    public function call(): int
    {
        // The native call stays a call of the class.
        return STRLEN('caller') + \count([]);
    }
}

PHP,
            ],
            // The inherited call is no reference either.
            'src/A/Child.php'     => [
                'Shared',
                <<<'PHP'
final class Child extends Caller
{
}

PHP,
            ],
            'src/B/functions.php' => $shadow,
        ]);

        $this->assertSame([], $this->violations($shadowed, $architecture));

        // An imported or fully qualified call names the function, whatever
        // else the caller calls.
        $explicit = $this->makeTemporaryDirectory('structarmed-circular-shadows');

        $this->writeSources($explicit, [
            'src/A/functions.php' => [
                'Shared',
                <<<'PHP'
use function App\Shared\strlen;

function first(): int
{
    return strlen('first');
}

PHP,
            ],
            'src/A/Caller.php'    => [
                'Shared',
                <<<'PHP'
final class Caller
{
    public function call(): int
    {
        return strlen('caller') + \App\Shared\strlen('caller');
    }
}

PHP,
            ],
            'src/B/functions.php' => $shadow,
        ]);

        $this->assertSame(
            [
                'circular.A: Layers [A] and [B] depend on each other:'
                . " [App\Shared\Caller] uses [App\Shared\strlen()]. Allow with except: ['A' => 'B']",
                'circular.A: Layers [A] and [B] depend on each other:'
                . " [App\Shared\\first()] uses [App\Shared\strlen()]. Allow with except: ['A' => 'B']",
                'circular.B: Layers [B] and [A] depend on each other:'
                . " [App\Shared\strlen()] uses [App\Shared\Caller]. Allow with except: ['A' => 'B']",
                'circular.B: Layers [B] and [A] depend on each other:'
                . " [App\Shared\strlen()] uses [App\Shared\\first()]. Allow with except: ['A' => 'B']",
            ],
            $this->violations($explicit, $architecture)
        );

        // A function declared in the calling file is the one called.
        $sameFile = $this->makeTemporaryDirectory('structarmed-circular-shadows');

        $this->writeSources($sameFile, [
            'src/functions.php' => [
                'Shared',
                <<<'PHP'
function strlen(string $string): int
{
    return measure();
}

function measure(): int
{
    return strlen('measure');
}

PHP,
            ],
        ]);

        $this->assertSame(
            [
                'circular.A: Layers [A] and [B] depend on each other:'
                . " [App\Shared\measure()] uses [App\Shared\strlen()]. Allow with except: ['A' => 'B']",
                'circular.B: Layers [B] and [A] depend on each other:'
                . " [App\Shared\strlen()] uses [App\Shared\measure()]. Allow with except: ['A' => 'B']",
            ],
            $this->violations(
                $sameFile,
                Architecture::define()
                    ->layerPattern('A', '/\\\\measure$/')
                    ->layerPattern('B', '/\\\\strlen$/')
                    ->ruleset(['A' => ['B'], 'B' => ['A']])
                    ->forbidCircularDependencies()
            )
        );

        // A production call the mock of a test replaces: the test uses the
        // production class, which does not use the test.
        $mocked = $this->makeTemporaryDirectory('structarmed-circular-shadows');

        $this->writeSources($mocked, [
            'src/Analyser/Parallel/Extractor.php'       => [
                'Analyser\Parallel',
                <<<'PHP'
final class Extractor
{
    public function extract(): bool
    {
        return proc_open('php', [], $pipes) !== false;
    }
}

PHP,
            ],
            'tests/Analyser/Parallel/MockFunctions.php' => [
                'Analyser\Parallel',
                <<<'PHP'
function proc_open(string $command, array $descriptorSpec, mixed &$pipes): mixed
{
    return $GLOBALS['mock_proc_open'] ? false : \proc_open($command, $descriptorSpec, $pipes);
}

PHP,
            ],
            'tests/Analyser/Parallel/ExtractorTest.php' => [
                'Tests\Analyser\Parallel',
                <<<'PHP'
use App\Analyser\Parallel\Extractor;

final class ExtractorTest
{
    public function testExtract(): bool
    {
        return (new Extractor())->extract();
    }
}

PHP,
            ],
        ]);

        $this->assertSame(
            [],
            $this->violations(
                $mocked,
                Architecture::define()
                    ->layer('Analyser', 'src/Analyser/')
                    ->layer('Tests', 'tests/')
                    ->ruleset(['Analyser' => ['Tests'], 'Tests' => ['Analyser']])
                    ->forbidCircularDependencies()
            )
        );
    }

    public function testCliResultsFollowTheEffectiveOptionAndBaseline(): void
    {
        $basePath = $this->makeProject();
        $enabled  = $basePath . '/enabled';
        $allowed  = $basePath . '/allowed';
        $reported = [self::CORE_PRODUCT_MESSAGE];

        foreach ([['--no-cache'], ['--no-cache', '--disable-parallel'], ['--disable-parallel'], []] as $arguments) {
            // Each state is analysed twice, so the second run reads the cache
            // the first one wrote, where there is one.
            $this->assertSame([], $this->analyse($basePath, $arguments));
            $this->assertSame([], $this->analyse($basePath, $arguments));

            touch($enabled);

            $this->assertSame($reported, $this->analyse($basePath, $arguments));
            $this->assertSame($reported, $this->analyse($basePath, $arguments));

            touch($allowed);

            $this->assertSame([], $this->analyse($basePath, $arguments));
            $this->assertSame([], $this->analyse($basePath, $arguments));

            unlink($allowed);

            $this->assertSame($reported, $this->analyse($basePath, $arguments));

            unlink($enabled);
        }

        // A baseline holds a circular dependency violation like any other,
        // and a loop that is added afterwards is still reported.
        $shelf       = $basePath . '/src/Warehouse/Shelf.php';
        $shelfSource = (string) file_get_contents($shelf);
        $layers      = "\$architecture->layer('Billing', 'src/Billing/')->layer('Shipping', 'src/Shipping/')"
            . "->layer('Warehouse', 'src/Warehouse/')->forbidCircularDependencies()";

        // Without Shelf, nothing leads from Warehouse back to Billing.
        unlink($shelf);
        file_put_contents($basePath . '/circular.php', sprintf(self::IMPORTED_CONFIG, $layers . ';'));

        $this->assertSame($reported, $this->analyse($basePath));

        $this->analyse($basePath, ['--generate-baseline=' . $basePath . '/baseline.php']);
        file_put_contents($basePath . '/circular.php', sprintf(
            self::IMPORTED_CONFIG,
            $layers . "->baseline(__DIR__ . '/baseline.php');"
        ));

        $this->assertSame([], $this->analyse($basePath));

        file_put_contents($shelf, $shelfSource);

        $this->assertSame([self::LOOP_MESSAGE], $this->analyse($basePath));
        $this->assertSame([self::LOOP_MESSAGE], $this->analyse($basePath, ['--no-cache', '--disable-parallel']));
    }

    public function testPhpUnitExtensionResultsFollowTheEffectiveOption(): void
    {
        $basePath     = $this->makeProject();
        $previousPath = getcwd();
        $this->assertIsString($previousPath);

        chdir($basePath);

        try {
            $this->assertStringContainsString('No violations found', $this->bootstrap($basePath));

            touch($basePath . '/enabled');

            $output = $this->bootstrap($basePath, true);

            $this->assertStringContainsString('circular.Core', $output);
            $this->assertStringContainsString('[App\Core\Product] uses [App\Storefront\Cart]', $output);
            // From the cache this time.
            $this->assertStringContainsString(
                '[App\Core\Product] uses [App\Storefront\Cart]',
                $this->bootstrap($basePath, true)
            );

            touch($basePath . '/allowed');

            $this->assertStringContainsString('No violations found', $this->bootstrap($basePath));
        } finally {
            chdir($previousPath);
        }
    }

    private function architecture(): Architecture
    {
        // The ruleset allows every dependency of the project, so that only
        // circular dependency violations are left.
        return Architecture::define()
            ->layer('Core', 'src/Core/')
            ->layer('Storefront', 'src/Storefront/')
            ->ruleset(['Core' => ['Storefront', 'Other', 'Source', 'Billing'], 'Storefront' => ['Core']]);
    }

    /** @return list<string> */
    private function violations(
        string $basePath,
        Architecture $architecture,
        ?AnalyserOptions $analyserOptions = null,
        bool $sorted = true,
        ?AnalysisResultCache $analysisResultCache = null,
    ): array {
        $violations = array_map(
            static fn (RuleViolation $ruleViolation): string => sprintf(
                '%s: %s',
                $ruleViolation->ruleKey,
                $ruleViolation->message
            ),
            iterator_to_array(
                (new Analyser($basePath, $analysisResultCache))->analyse(
                    $architecture,
                    [],
                    null,
                    $analyserOptions ?? AnalyserOptions::sequential()
                ),
                false
            )
        );

        if ($sorted) {
            sort($violations);
        }

        return $violations;
    }

    /**
     * @phpstan-impure the config file reads marker files of the project
     */
    private function configuredArchitecture(string $basePath): Architecture
    {
        $architecture = require $basePath . '/structarmed.php';

        $this->assertInstanceOf(Architecture::class, $architecture);

        return $architecture;
    }

    private function makeProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-circular-dependencies');
        $files    = [
            'composer.json'                      => '{"autoload":{"psr-4":{"App\\\\":"src/"}}}',
            'circular.php'                       => sprintf(self::IMPORTED_CONFIG, self::CONDITIONAL_OPTION),
            'structarmed.php'                    => <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->forbidCircularDependencies()
    ->import(__DIR__ . '/circular.php')
    ->layer('Core', 'src/Core/')
    ->layer('Storefront', 'src/Storefront/')
    ->ruleset(['Core' => ['Storefront', 'Other'], 'Storefront' => ['Core']]);

PHP,
            'src/Core/Product.php'               => $this->classSource('Core', <<<'PHP'
use App\Storefront\Cart;

final class Product
{
    public function __construct(public ?Cart $cart = null, public ?Product $product = null)
    {
    }
}

PHP),
            'src/Core/Registry.php'              => $this->classSource('Core', <<<'PHP'
use App\Other\Helper;

use function App\Storefront\checkout;

final class Registry
{
    public function __construct(public ?Helper $helper = null)
    {
    }

    // A function named like the class Checkout is not that class.
    public function checkout(): mixed
    {
        return checkout();
    }
}

PHP),
            'src/Core/Pricing/Money.php'         => $this->classSource('Core\Pricing', <<<'PHP'
use App\Core\Product;

final class Money
{
    /**
     * @param \App\Storefront\Cart|\App\Storefront\Checkout $first
     * @param \App\Storefront\ExpressCheckout|\App\Storefront\Cart $second
     */
    public function __construct(public mixed $first, public mixed $second, public ?Product $product = null)
    {
    }
}

PHP),
            'src/Other/Helper.php'               => $this->classSource('Other', <<<'PHP'
use App\Core\Registry;

final class Helper
{
    public function __construct(public ?Registry $registry = null)
    {
    }
}

PHP),
            'src/Storefront/Cart.php'            => $this->classSource('Storefront', <<<'PHP'
use App\Core\Product;

final class Cart
{
    // The second spelling is the same class, counted once.
    public function __construct(public ?Product $product = null, public ?\app\core\product $same = null)
    {
    }
}

PHP),
            'src/Storefront/Checkout.php'        => $this->classSource('Storefront', <<<'PHP'
use App\Core\Product;
use Vendor\Package\Client;

class Checkout
{
    public function __construct(public ?Product $product = null, public ?Client $client = null)
    {
    }
}

PHP),
            'src/Storefront/ExpressCheckout.php' => $this->classSource('Storefront', <<<'PHP'
final class ExpressCheckout extends Checkout
{
}

PHP),
            'src/Billing/Invoice.php'            => $this->classSource('Billing', <<<'PHP'
use App\Shipping\Parcel;

final class Invoice
{
    public function __construct(public ?Parcel $parcel = null)
    {
    }
}

PHP),
            'src/Shipping/Parcel.php'            => $this->classSource('Shipping', <<<'PHP'
use App\Warehouse\Shelf;

final class Parcel
{
    public function __construct(public ?Shelf $shelf = null)
    {
    }
}

PHP),
            'src/Warehouse/Shelf.php'            => $this->classSource('Warehouse', <<<'PHP'
use App\Billing\Invoice;
use App\Core\Product;

final class Shelf
{
    public function __construct(public ?Invoice $invoice = null, public ?Product $product = null)
    {
    }
}

PHP),
        ];

        foreach ($files as $file => $contents) {
            $path = $basePath . '/' . $file;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }

            file_put_contents($path, $contents);
        }

        return $basePath;
    }

    /**
     * @param array<string, array{string, string}> $files Path → namespace below App and body
     */
    private function writeSources(string $basePath, array $files): void
    {
        file_put_contents($basePath . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');

        foreach ($files as $file => [$namespace, $body]) {
            $path = $basePath . '/' . $file;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }

            file_put_contents($path, $this->classSource($namespace, $body));
        }
    }

    private function classSource(string $namespace, string $body): string
    {
        return sprintf(self::CLASS_TEMPLATE, $namespace, $body);
    }

    /**
     * @phpstan-impure every call analyses the project again and may rewrite its cache
     * @param list<string> $arguments
     * @return list<string>
     */
    private function analyse(string $basePath, array $arguments = []): array
    {
        // every CLI run is its own process, so it starts without the composer.json memo
        (new ComposerJsonProvider())->clear();

        ob_start();
        (new AnalyseCommand())->run(
            [...$arguments, '--no-progress', '--config=' . $basePath . '/structarmed.php'],
            $basePath
        );
        $output = (string) ob_get_clean();

        preg_match_all('/Layers (?:\[|form )[^\n]+\]/', $output, $matches);

        $violations = $matches[0];

        sort($violations);

        return $violations;
    }

    /**
     * @phpstan-impure every call analyses the project again and may rewrite its cache
     */
    private function bootstrap(string $basePath, bool $expectsViolations = false): string
    {
        (new ComposerJsonProvider())->clear();

        $reflectionClass = new ReflectionClass(Configuration::class);
        $configuration   = $reflectionClass->newInstanceWithoutConstructor();
        $reflectionClass->getProperty('noProgress')->setValue($configuration, true);
        $reflectionClass->getProperty('colors')->setValue($configuration, false);

        $hasViolations = false;

        // the suite itself may run with the extension disabled, eg: on CI
        $disabled = getenv('STRUCTARMED_DISABLED');
        putenv('STRUCTARMED_DISABLED');

        ob_start();

        try {
            (new StructArmedExtension())->bootstrap(
                $configuration,
                new Facade(),
                ParameterCollection::fromArray(['progress' => 'false', 'config' => $basePath . '/structarmed.php'])
            );
        } catch (ViolationsFoundException) {
            $hasViolations = true;
        } finally {
            $output = (string) ob_get_clean();

            putenv($disabled === false ? 'STRUCTARMED_DISABLED' : 'STRUCTARMED_DISABLED=' . $disabled);
        }

        $this->assertSame($expectsViolations, $hasViolations);

        return $output;
    }
}
