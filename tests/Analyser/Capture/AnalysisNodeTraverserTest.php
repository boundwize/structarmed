<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeTraverser;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\LayerResolver\Resolvers\NamespaceLayerResolver;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AnalysisNodeTraverser::class)]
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
            $listener($callback(), \E_ALL, $index);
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
PHP;

    public function testTraversesLikePhpParserNodeTraverser(): void
    {
        [$expectedAst, $expectedCollector] = $this->traverse(
            static fn (AnalysisNodeVisitor $analysisNodeVisitor): NodeTraverser
                => new NodeTraverser($analysisNodeVisitor),
        );
        [$ast, $analysisNodeCollector]     = $this->traverse(
            static fn (AnalysisNodeVisitor $analysisNodeVisitor): AnalysisNodeTraverser
                => new AnalysisNodeTraverser($analysisNodeVisitor),
        );

        $this->assertNotSame([], $analysisNodeCollector->getClassNodes());
        $this->assertEquals($expectedAst, $ast);
        $this->assertEquals($expectedCollector, $analysisNodeCollector);
    }

    /**
     * @param callable(AnalysisNodeVisitor): (NodeTraverser|AnalysisNodeTraverser) $makeTraverser
     * @return array{Node[], AnalysisNodeCollector}
     */
    private function traverse(callable $makeTraverser): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse(self::CODE) ?? [];

        $analysisNodeCollector = new AnalysisNodeCollector(
            new NamespaceLayerResolver(['Domain' => 'src/Domain/'], self::BASE_PATH),
            withSignatures: true,
        );
        $analysisNodeCollector->setCurrentFile(self::FILE, $parser->getTokens());

        $traverser = $makeTraverser(new AnalysisNodeVisitor($analysisNodeCollector));

        return [$traverser->traverse($ast), $analysisNodeCollector];
    }
}
