<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerResolver;

use Boundwize\StructArmed\LayerResolver\Resolvers\NameRegexLayerResolver;
use Boundwize\StructArmed\LayerResolver\Resolvers\PathLayerResolver;

use function in_array;

final class ChainLayerResolver implements LayerResolverInterface
{
    /** @var LayerResolverInterface[] */
    private readonly array $resolvers;

    /**
     * Name → layers of a dependency, which is looked up without a file, and
     * many times over. A name looked up with a file is resolved per call: it
     * is asked for once, or a few times for the closures of one declaration.
     *
     * @var array<string, list<string>>
     */
    private array $dependencyLayers = [];

    public function __construct(LayerResolverInterface ...$resolvers)
    {
        $this->resolvers = $resolvers;
    }

    /**
     * @param array<string, string|list<string>> $layers
     * @param array<string, array<string, mixed>> $layerPatterns
     * @phpstan-param array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }> $layerPatterns
     * @param array<string, list<string>> $layerExcludePaths
     */
    public static function fromLayerConfig(
        array $layers,
        string $basePath,
        array $layerPatterns = [],
        array $layerExcludePaths = [],
    ): self {
        return $layerPatterns !== []
            ? new self(
                new NameRegexLayerResolver($layerPatterns),
                new PathLayerResolver($layers, $basePath, $layerExcludePaths)
            )
            : new self(
                new PathLayerResolver($layers, $basePath, $layerExcludePaths)
            );
    }

    public function resolve(string $name, string $filePath): ?string
    {
        foreach ($this->resolvers as $resolver) {
            $layer = $resolver->resolve($name, $filePath);

            if ($layer !== null) {
                return $layer;
            }
        }

        return null;
    }

    public function resolveAll(string $name, string $filePath): array
    {
        if ($filePath === '' && isset($this->dependencyLayers[$name])) {
            return $this->dependencyLayers[$name];
        }

        $matchedLayers = [];

        foreach ($this->resolvers as $resolver) {
            foreach ($resolver->resolveAll($name, $filePath) as $singleLayer) {
                if (! in_array($singleLayer, $matchedLayers, true)) {
                    $matchedLayers[] = $singleLayer;
                }
            }
        }

        if ($filePath === '') {
            $this->dependencyLayers[$name] = $matchedLayers;
        }

        return $matchedLayers;
    }
}
