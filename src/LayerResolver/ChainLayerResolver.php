<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerResolver;

use Boundwize\StructArmed\LayerResolver\Resolvers\NameRegexLayerResolver;
use Boundwize\StructArmed\LayerResolver\Resolvers\PathLayerResolver;

use function array_key_exists;
use function in_array;

final class ChainLayerResolver implements LayerResolverInterface
{
    /** @var LayerResolverInterface[] */
    private readonly array $resolvers;

    /** @var array<string, string|null> */
    private array $resolveCachedLayer = [];

    /** @var array<string, list<string>> */
    private array $resolveAllCachedLayers = [];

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
        $key = $name . "\0" . $filePath;

        if (array_key_exists($key, $this->resolveCachedLayer)) {
            return $this->resolveCachedLayer[$key];
        }

        foreach ($this->resolvers as $resolver) {
            $layer = $resolver->resolve($name, $filePath);

            if ($layer !== null) {
                return $this->resolveCachedLayer[$key] = $layer;
            }
        }

        return $this->resolveCachedLayer[$key] = null;
    }

    public function resolveAll(string $name, string $filePath): array
    {
        // A dependency is looked up without a file: its name is the key as it
        // is, which saves a second copy of the name of every dependency. No
        // other key can equal it, as a name holds no NUL byte.
        $key = $filePath === '' ? $name : $name . "\0" . $filePath;

        if (isset($this->resolveAllCachedLayers[$key])) {
            return $this->resolveAllCachedLayers[$key];
        }

        $matchedLayers = [];

        foreach ($this->resolvers as $resolver) {
            foreach ($resolver->resolveAll($name, $filePath) as $singleLayer) {
                if (! in_array($singleLayer, $matchedLayers, true)) {
                    $matchedLayers[] = $singleLayer;
                }
            }
        }

        return $this->resolveAllCachedLayers[$key] = $matchedLayers;
    }
}
