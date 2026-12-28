<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeTraverser;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\LayerResolver\Resolvers\PathLayerResolver;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function array_diff_key;
use function array_intersect;
use function array_keys;
use function array_values;
use function is_array;
use function serialize;
use function sprintf;

#[CoversClass(AnalysisNodeTraverser::class)]
#[CoversClass(AnalysisNodeVisitor::class)]
#[CoversMethod(AnalysisNodeCollector::class, 'getTraversalShortcuts')]
final class AnalysisNodeTraverserTest extends TestCase
{
    private const BASE_PATH = '/structarmed-test-project';

    private const FILE = self::BASE_PATH . '/src/Domain/Order.php';

    private const CODE = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Domain;

use App\Contract\{Payable, Shippable as Ships};
use App\Support\Money;
use InvalidArgumentException as Invalid;

use function App\Support\format;
use function App\Support\probe as function_exists;
use function strlen;

use const App\Support\LIMIT;

#[Flag()]
const MODE = TRUE;

#[Entity(name: 'order')]
final class Order extends Aggregate implements Payable, Ships
{
    use Timestamps;

    public const int MAX = 0x10;

    public string $label {
        get => format($this->label);
        set(string $value) {
            $this->label = $value;
        }
    }

    public function __construct(private readonly Money $total, private ?Customer $customer = null)
    {
    }

    public function pay(Money|int $amount, callable ...$listeners): static
    {
        $this->send(items: [Currency::class => new Discount(0.5), ...$listeners]);
        $class = 'App\\Support\\' . ('Mon' . 'ey');
        $instance = new $class();
        $callback = fn () => self::pay($amount, ...$listeners);
        $bound = $callback->bindTo($this);
        $reflected = (new \ReflectionClass(Money::class))->newInstance();
        $dynamic = ${format($amount)};
        [, $second] = [1, 2];
        ['key' => $value] = ['key' => LIMIT];

        if ($amount instanceof Money && strlen($this->label) > self::MAX) {
            throw new Invalid(Money::class . " $second {$value}");
        }

        try {
            $result = match (true) {
                $amount === 1 => new class ($this) extends Aggregate {
                },
                default => array_map(static fn (int $item): int => $item * 2, [1, 2, 3]),
            };
        } catch (Invalid | \RuntimeException $exception) {
            $result = $exception::class;
        } finally {
            $callback = function () use ($amount, &$result): ?Money {
                return $this->customer?->wallet(...) ? Money::of(10_000) : null;
            };
        }

        foreach ($listeners as $index => $listener) {
            $listener($callback(), \E_ALL, $index, $_SERVER['REQUEST_URI']);
        }

        return $this;
    }
}

enum Status: string implements Payable
{
    case Paid = 'paid';
}

interface Refundable extends Payable
{
    public function refund(Order $order): void;
}

function helper(Order $order): Status
{
    return Status::Paid;
}

if (! \function_exists('App\\Domain\\' . ('opt' . 'ional'))) {
    function optional(): void
    {
        echo TRUE, 10_000, 0.5;
    }
}

\function_exists(?)('App\Domain\optional');
(__NAMESPACE__ . '\optional') |> \function_exists(...);
function_exists(?)('App\Domain\helper');
'App\Domain\helper' |> function_exists(...);
PHP;

    #[DataProvider('provideCollectionModes')]
    public function testTraversesLikePhpParserNodeTraverser(
        bool $withFileAnalysis,
        bool $withSignatures,
        bool $withFileReferences,
    ): void {
        [$expectedAst, $expectedCollector] = $this->traverse(
            self::CODE,
            static fn (AnalysisNodeCollector $collector): NodeTraverser
                => new NodeTraverser(new NameResolver(), $collector),
            $withFileAnalysis,
            $withSignatures,
            $withFileReferences,
        );
        [$ast, $analysisNodeCollector]     = $this->traverse(
            self::CODE,
            static fn (AnalysisNodeCollector $collector): AnalysisNodeTraverser
                => new AnalysisNodeTraverser(new AnalysisNodeVisitor($collector)),
            $withFileAnalysis,
            $withSignatures,
            $withFileReferences,
        );

        $this->assertNotSame([], $analysisNodeCollector->getClassNodes());
        $this->assertEquals($expectedAst, $ast);
        $this->assertEquals($expectedCollector, $analysisNodeCollector);
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function provideCollectionModes(): iterable
    {
        foreach ([false, true] as $withFileAnalysis) {
            foreach ([false, true] as $withSignatures) {
                foreach ([false, true] as $withFileReferences) {
                    yield sprintf(
                        'file analysis: %d, signatures: %d, references: %d',
                        $withFileAnalysis,
                        $withSignatures,
                        $withFileReferences,
                    ) => [$withFileAnalysis, $withSignatures, $withFileReferences];
                }
            }
        }
    }

    /**
     * Each body runs through one category of traversal shortcut. The class
     * names and numbers sit in every child position, so the collected lists
     * also pin the order the children are traversed in.
     */
    #[DataProvider('provideShortcutBodies')]
    public function testTraversesShortcutNodesLikePhpParserNodeTraverser(string $body): void
    {
        $code = self::shortcutCode($body);

        [$expectedAst, $expectedCollector] = $this->traverse(
            $code,
            static fn (AnalysisNodeCollector $collector): NodeTraverser
                => new NodeTraverser(new NameResolver(), $collector),
        );
        [$ast, $analysisNodeCollector]     = $this->traverse(
            $code,
            static fn (AnalysisNodeCollector $collector): AnalysisNodeTraverser
                => new AnalysisNodeTraverser(new AnalysisNodeVisitor($collector)),
        );

        $this->assertNotSame([], $analysisNodeCollector->getFileReferences());
        $this->assertEquals($expectedAst, $ast);
        $this->assertEquals($expectedCollector, $analysisNodeCollector);
        $this->assertSame($expectedCollector->getFileReferences(), $analysisNodeCollector->getFileReferences());
        $this->assertSame(
            $expectedCollector->getLargeNumericLiterals(),
            $analysisNodeCollector->getLargeNumericLiterals()
        );
    }

    /** @return iterable<string, array{string}> */
    public static function provideShortcutBodies(): iterable
    {
        yield 'assignment' => [
            <<<'PHP'
$first = $second = First::class;
${Second::class} = Third::class;
[$third, ${$_GET['name']}] = [10_000, new Fourth()];
PHP,
        ];

        yield 'property fetch' => [
            <<<'PHP'
$value = $object->first->second;
$value = (new First())->{Second::class}->{$object->{$_GET['name']}};
$value = First::create()->{'na' . 'me'}->third;
PHP,
        ];

        yield 'array dimension fetch' => [
            <<<'PHP'
$list[] = First::class;
$list[Second::class][] = Third::class;
$value = (new Fourth())[Fifth::class][$_POST['key']][10_000];
PHP,
        ];

        yield 'return' => [
            <<<'PHP'
$empty = function (): void {
    return;
};
$nested = fn () => function () {
    return [First::class => new Second(), 10_000 => $this];
};

return Third::class;
PHP,
        ];

        yield 'boolean not' => [
            <<<'PHP'
$value = ! First::check(10_000);
$value = ! ! $object->{Second::class};
$value = ! ($_GET['flag'] instanceof Third);
PHP,
        ];

        yield 'comparison' => [
            <<<'PHP'
$value = First::class === Second::class;
$value = new Third() !== $object->{Fourth::class};
$value = (10_000 === $_GET['a']) !== (Fifth::VALUE === 20_000);
PHP,
        ];

        yield 'arithmetic' => [
            <<<'PHP'
$value = First::VALUE + Second::VALUE - Third::VALUE;
$value = 10_000 - (20_000 + $list[Fourth::class]) + -$object->{Fifth::class};
$value = $_GET['a'] + (new Sixth())->total - 0x10;
PHP,
        ];
    }

    /**
     * The invariants a traversal shortcut relies on, for every listed class:
     * the fixtures of this test contain it, its children are listed in
     * PHP-Parser's order, and NameResolver::enterNode() leaves it untouched.
     */
    public function testTraversalShortcutsKeepTheirInvariants(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $nodes  = $parser->parse(self::CODE) ?? [];

        foreach (self::provideShortcutBodies() as [$body]) {
            $nodes = [...$nodes, ...$parser->parse(self::shortcutCode($body)) ?? []];
        }

        [, $analysisNodeCollector] = $this->traverse(
            self::CODE,
            static fn (AnalysisNodeCollector $collector): AnalysisNodeTraverser
                => new AnalysisNodeTraverser(new AnalysisNodeVisitor($collector)),
        );
        $shortcuts                 = $analysisNodeCollector->getTraversalShortcuts();

        $nameResolver = new NameResolver();
        $nameResolver->beforeTraverse($nodes);

        $shortcutNodes = (new NodeFinder())->find(
            $nodes,
            static fn (Node $node): bool => isset($shortcuts[$node::class]),
        );
        $found         = [];

        foreach ($shortcutNodes as $shortcutNode) {
            $found[$shortcutNode::class] = true;

            // Serialized, not cloned: a clone shares its child nodes, so a
            // change to one of them would go unnoticed.
            $unresolved = serialize($shortcutNode);
            $nameResolver->enterNode($shortcutNode);

            $this->assertSame($unresolved, serialize($shortcutNode));
        }

        $this->assertSame([], array_keys(array_diff_key($shortcuts, $found)));

        foreach ($shortcuts as $nodeClass => $shortcut) {
            $children = is_array($shortcut) ? $shortcut['children'] : [];

            $this->assertSame(
                $children,
                array_values(array_intersect(
                    (new ReflectionClass($nodeClass))->newInstanceWithoutConstructor()->getSubNodeNames(),
                    $children,
                )),
                $nodeClass,
            );
        }
    }

    private static function shortcutCode(string $body): string
    {
        return <<<PHP
<?php

namespace App\Domain;

use App\Support\{First, Second, Third};
use App\Support\Fourth as Fifth;

function shortcut(object \$object, array \$list): mixed
{
    {$body}
}
PHP;
    }

    /**
     * @param callable(AnalysisNodeCollector): (NodeTraverser|AnalysisNodeTraverser) $makeTraverser
     * @return array{Node[], AnalysisNodeCollector}
     */
    private function traverse(
        string $code,
        callable $makeTraverser,
        bool $withFileAnalysis = true,
        bool $withSignatures = false,
        bool $withFileReferences = true,
    ): array {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse($code) ?? [];

        $analysisNodeCollector = new AnalysisNodeCollector(
            new PathLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH),
            withFileAnalysis: $withFileAnalysis,
            withSignatures: $withSignatures,
            withFileReferences: $withFileReferences,
        );
        $analysisNodeCollector->setCurrentFile(self::FILE, $parser->getTokens());

        $traverser = $makeTraverser($analysisNodeCollector);

        return [$traverser->traverse($ast), $analysisNodeCollector];
    }
}
