<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeTraverser;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\LayerResolver\Resolvers\NamespaceLayerResolver;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
PHP;

    #[DataProvider('provideCollectionModes')]
    public function testTraversesLikePhpParserNodeTraverser(
        bool $withFileAnalysis,
        bool $withSignatures,
        bool $withFileReferences,
    ): void {
        [$expectedAst, $expectedCollector] = $this->traverse(
            static fn (AnalysisNodeCollector $collector): NodeTraverser
                => new NodeTraverser(new NameResolver(), $collector),
            $withFileAnalysis,
            $withSignatures,
            $withFileReferences,
        );
        [$ast, $analysisNodeCollector]     = $this->traverse(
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
     * @param callable(AnalysisNodeCollector): (NodeTraverser|AnalysisNodeTraverser) $makeTraverser
     * @return array{Node[], AnalysisNodeCollector}
     */
    private function traverse(
        callable $makeTraverser,
        bool $withFileAnalysis,
        bool $withSignatures,
        bool $withFileReferences,
    ): array {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse(self::CODE) ?? [];

        $analysisNodeCollector = new AnalysisNodeCollector(
            new NamespaceLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH),
            withFileAnalysis: $withFileAnalysis,
            withSignatures: $withSignatures,
            withFileReferences: $withFileReferences,
        );
        $analysisNodeCollector->setCurrentFile(self::FILE, $parser->getTokens());

        $traverser = $makeTraverser($analysisNodeCollector);

        return [$traverser->traverse($ast), $analysisNodeCollector];
    }
}
