<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\Capture;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\LayerResolver\ChainLayerResolver;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_values;
use function get_object_vars;

#[CoversClass(AnalysisNodeCollector::class)]
final class DocblockDependencyCollectionTest extends TestCase
{
    private const CLASS_LIKES = <<<'PHP'
<?php

namespace App;

/**
 * Replaces \Doc\Prose\LegacyService.
 *
 * @mixin \Doc\ClassLevel\Mixin
 * @extends \Doc\ClassLevel\Repository<\Doc\ClassLevel\Entity>
 */
final class Service
{
    /** @use \Doc\TraitUse\HasFactory<\Doc\TraitUse\Factory> */
    use Concern;

    /** @var list<\Doc\Constant\Value> */
    public const VALUES = [];

    /** @var \Doc\Property\Item[] */
    private array $items = [];

    /**
     * @param list<\Doc\Constructor\Item> $items
     */
    public function __construct(
        array $items,
        /** @var \Doc\Promoted\Map<string, \Doc\Promoted\Value> */
        private array $map,
        /** @var \Doc\NotPromoted\Value */
        array $plain = [],
    ) {
    }

    /** @return \Doc\Method\Result See \Doc\Prose\Legacy */
    public function first(): mixed
    {
        /** @var \Doc\Local\Variable $local */
        $local = $this->items[0];

        return $local;
    }
}

/** @template-extends \Doc\InterfaceLevel\Base<\Doc\InterfaceLevel\Entity> */
interface Contract
{
    /** @throws \Doc\InterfaceMethod\Failure */
    public function run(): void;
}

/** @phpstan-use \Doc\TraitLevel\Shape */
trait Concern
{
    /** @psalm-return \Doc\TraitMethod\Result */
    public function concern(): mixed
    {
        return null;
    }
}

/** @implements \Doc\EnumLevel\HasLabel<\Doc\EnumLevel\Label> */
enum Status
{
    /** @var \Doc\EnumCase\Active */
    case Active;

    case Inactive;
}
PHP;

    public function testCollectsDocblockDependenciesOfClassLikesAndTheirMembers(): void
    {
        $expected = [
            'App\Service'  => [
                'Doc\ClassLevel\Mixin',
                'Doc\ClassLevel\Repository',
                'Doc\ClassLevel\Entity',
                'Doc\TraitUse\HasFactory',
                'Doc\TraitUse\Factory',
                'Doc\Constant\Value',
                'Doc\Property\Item',
                'Doc\Constructor\Item',
                'Doc\Promoted\Map',
                'Doc\Promoted\Value',
                'Doc\Method\Result',
            ],
            'App\Contract' => [
                'Doc\InterfaceLevel\Base',
                'Doc\InterfaceLevel\Entity',
                'Doc\InterfaceMethod\Failure',
            ],
            'App\Concern'  => ['Doc\TraitLevel\Shape', 'Doc\TraitMethod\Result'],
            'App\Status'   => ['Doc\EnumLevel\HasLabel', 'Doc\EnumLevel\Label', 'Doc\EnumCase\Active'],
        ];

        $disabled = $this->classNodes(self::CLASS_LIKES, false);
        $enabled  = $this->classNodes(self::CLASS_LIKES, true);

        foreach ($expected as $className => $docblockDependencies) {
            $this->assertSame(
                $docblockDependencies,
                array_values(array_diff($enabled[$className]->dependencies, $disabled[$className]->dependencies)),
                $className
            );
            $this->assertSame([], $enabled[$className]->nonClassDependencies, $className);
        }

        // Every other fact is the same with and without the option.
        foreach ($disabled as $className => $classNode) {
            $this->assertEquals(
                ['dependencies' => []] + get_object_vars($classNode),
                ['dependencies' => []] + get_object_vars($enabled[$className]),
                $className
            );
        }

        $this->assertNull($enabled['App\Service']->extends);
        $this->assertSame(['App\Concern'], $enabled['App\Service']->traits);
        $this->assertSame([], $enabled['App\Status']->implements);
        $this->assertSame([], $enabled['App\Contract']->interfaceExtends);
        $this->assertSame(3, $enabled['App\Service']->methods[0]->paramCount);
    }

    public function testResolvesRelativeDocblockNamesAgainstTheNamespaceAndItsImports(): void
    {
        $classNodes = $this->classNodes(<<<'PHP'
<?php

namespace App {
    use Doctrine\ORM\Mapping as ORM;
    use Acme\Entity\User;
    use Acme\Entity\{Admin as Root, function helper};

    /**
     * @template T of object
     * @phpstan-type Row array{id: int}
     */
    final class Service
    {
        /** @var Bar|Entity\Baz|ORM\Entity|User|Root|helper|string|null */
        public mixed $property;

        /**
         * @template TKey
         * @param array<TKey, T> $items
         * @return list<Row>|T|namespace\Result
         */
        public function run(array $items): mixed
        {
            return null;
        }
    }

    final class Other
    {
        /** @var T|ORM\Column */
        public mixed $property;
    }
}

namespace {
    final class GlobalService
    {
        /** @var Bar|Entity\Baz|ORM\Entity */
        public mixed $property;
    }
}
PHP, true);

        $this->assertSame(
            [
                'Doctrine\ORM\Mapping',
                'Acme\Entity\User',
                'Acme\Entity\Admin',
                'Acme\Entity\helper',
                'App\Bar',
                'App\Entity\Baz',
                'Doctrine\ORM\Mapping\Entity',
                'App\helper',
                'App\Result',
            ],
            $classNodes['App\Service']->dependencies
        );
        $this->assertContains('App\T', $classNodes['App\Other']->dependencies);
        $this->assertContains('Doctrine\ORM\Mapping\Column', $classNodes['App\Other']->dependencies);
        $this->assertSame(['Bar', 'Entity\Baz', 'ORM\Entity'], $classNodes['GlobalService']->dependencies);
    }

    public function testDocblockDependenciesStayInTheScopeDeclaringThem(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
<?php

namespace App;

/** @return \Doc\FunctionLevel\Result */
function helper(): mixed
{
    /** @var \Doc\FunctionBody\Local $local */
    $local = null;

    return new class {
        /** @var \Doc\InFunction\Property */
        public mixed $property;
    };
}

/** @var \Doc\TopLevel\Variable $topLevel */
$topLevel = null;

final class First
{
    /** @return \Doc\First\Result */
    public function run(): mixed
    {
        /** @param \Doc\Closure\Param $param */
        $closure = static function ($param): void {
        };

        /** @return \Doc\Arrow\Result */
        $arrow = static fn () => null;

        return new
            /** @extends \Doc\Anonymous\Base<\Doc\Anonymous\Entity> */
            class extends Base {
                /** @return \Doc\Anonymous\Result */
                public function run(): mixed
                {
                    return null;
                }
            };
    }
}

final class Second
{
    /** @return \Doc\Second\Result */
    public function run(): mixed
    {
        return null;
    }
}
PHP, true);

        $classNodes = [];

        foreach ($analysisNodeCollector->getClassNodes() as $classNode) {
            $classNodes[$classNode->className] = $classNode->dependencies;
        }

        // A nested class-like's dependencies also belong to the class-like declaring it.
        $this->assertSame(
            [
                'Doc\First\Result',
                'Doc\Anonymous\Base',
                'Doc\Anonymous\Entity',
                'App\Base',
                'Doc\Anonymous\Result',
            ],
            $classNodes['App\First']
        );
        $this->assertSame(['Doc\Second\Result'], $classNodes['App\Second']);

        [$inFunction, $inMethod] = $analysisNodeCollector->getAnonymousClassNodes();

        $this->assertSame(['Doc\InFunction\Property'], $inFunction->dependencies);
        $this->assertSame(
            ['Doc\Anonymous\Base', 'Doc\Anonymous\Entity', 'App\Base', 'Doc\Anonymous\Result'],
            $inMethod->dependencies
        );
        $this->assertSame('App\Base', $inMethod->extends);

        // A function's own docblock is not read; the anonymous class it declares still is.
        $this->assertSame(['Doc\InFunction\Property'], $analysisNodeCollector->getFunctionNodes()[0]->dependencies);

        foreach ($analysisNodeCollector->getAnonymousFunctionNodes() as $anonymousFunctionNode) {
            $this->assertSame([], $anonymousFunctionNode->dependencies);
        }

        $this->assertSame([], $analysisNodeCollector->getFileReferences());
        $this->assertSame([], $analysisNodeCollector->getFileInstantiations());
    }

    public function testDocblockDependenciesAreClassLikeNamesAndKeepExistingDeduplication(): void
    {
        $code = <<<'PHP'
<?php

namespace App;

use Doc\Imported\User;

use function Doc\Shared\name;

final class Service
{
    /**
     * @param \Doc\Imported\User $user
     * @param \doc\imported\user $same
     * @param \Doc\Shared\name $name
     * @return \Doc\Imported\User
     */
    public function process(User $user, mixed $same, mixed $name): User
    {
        return \Doc\Called\helper($user) . name() . \Doc\FETCHED;
    }
}
PHP;

        $disabled = $this->classNodes($code, false)['App\Service'];
        $enabled  = $this->classNodes($code, true)['App\Service'];

        $this->assertSame(
            ['Doc\Imported\User', 'Doc\Shared\name', 'Doc\Called\helper', 'Doc\FETCHED'],
            $disabled->dependencies
        );
        $this->assertSame(['Doc\Shared\name', 'Doc\Called\helper', 'Doc\FETCHED'], $disabled->nonClassDependencies);

        // The native order is kept; a differently cased spelling is added as written.
        $this->assertSame(
            ['Doc\Imported\User', 'Doc\Shared\name', 'doc\imported\user', 'Doc\Called\helper', 'Doc\FETCHED'],
            $enabled->dependencies
        );
        // Named as a type, the function's name is a class-like dependency as well.
        $this->assertSame(['Doc\Called\helper', 'Doc\FETCHED'], $enabled->nonClassDependencies);
        $this->assertSame($disabled->functionCalls, $enabled->functionCalls);
        $this->assertSame($disabled->constantFetches, $enabled->constantFetches);
    }

    public function testKeepsNoDocblockDependenciesBetweenFiles(): void
    {
        $analysisNodeCollector = $this->collect(<<<'PHP'
<?php

/** @mixin \Doc\FirstFile\Mixin */
final class First
{
}
PHP, true);

        $this->traverse($analysisNodeCollector, '<?php final class Second {}');

        [$first, $second] = $analysisNodeCollector->getClassNodes();

        $this->assertSame(['Doc\FirstFile\Mixin'], $first->dependencies);
        $this->assertSame([], $second->dependencies);
    }

    /** @return array<string, ClassNode> */
    private function classNodes(string $code, bool $withDocblockDependencies): array
    {
        $classNodes = [];

        foreach ($this->collect($code, $withDocblockDependencies)->getClassNodes() as $classNode) {
            $classNodes[$classNode->className] = $classNode;
        }

        return $classNodes;
    }

    private function collect(string $code, bool $withDocblockDependencies): AnalysisNodeCollector
    {
        $analysisNodeCollector = new AnalysisNodeCollector(
            new ChainLayerResolver(),
            withDocblockDependencies: $withDocblockDependencies,
        );

        $this->traverse($analysisNodeCollector, $code);

        return $analysisNodeCollector;
    }

    private function traverse(AnalysisNodeCollector $analysisNodeCollector, string $code): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast    = $parser->parse($code);

        $analysisNodeCollector->setCurrentFile('/fake/path/Foo.php', $parser->getTokens());

        (new NodeTraverser(new NameResolver(), $analysisNodeCollector))->traverse($ast ?? []);
    }
}
