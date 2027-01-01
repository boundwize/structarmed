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

    /** @var array<string, array<string, string|null>> File path → name → layer */
    private array $resolveCachedLayer = [];

    /** @var array<string, array<string, list<string>>> File path → name → layers */
    private array $resolveAllCachedLayers = [];

    /**
     * The file whose names are cached. Names are resolved file by file, so
     * only the last file is kept, next to the names looked up without a file.
     */
    private ?string $cachedFilePath = null;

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
        $this->releaseOtherFile($filePath);

        if (array_key_exists($name, $this->resolveCachedLayer[$filePath] ?? [])) {
            return $this->resolveCachedLayer[$filePath][$name];
        }

        foreach ($this->resolvers as $resolver) {
            $layer = $resolver->resolve($name, $filePath);

            if ($layer !== null) {
                return $this->resolveCachedLayer[$filePath][$name] = $layer;
            }
        }

        return $this->resolveCachedLayer[$filePath][$name] = null;
    }

    public function resolveAll(string $name, string $filePath): array
    {
        // Keyed by file first, then by name: both strings are the keys as
        // they are, so no joined copy of them is kept. A dependency is looked
        // up without a file.
        $this->releaseOtherFile($filePath);

        if (isset($this->resolveAllCachedLayers[$filePath][$name])) {
            return $this->resolveAllCachedLayers[$filePath][$name];
        }

        $matchedLayers = [];

        foreach ($this->resolvers as $resolver) {
            foreach ($resolver->resolveAll($name, $filePath) as $singleLayer) {
                if (! in_array($singleLayer, $matchedLayers, true)) {
                    $matchedLayers[] = $singleLayer;
                }
            }
        }

        return $this->resolveAllCachedLayers[$filePath][$name] = $matchedLayers;
    }

    private function releaseOtherFile(string $filePath): void
    {
        if ($filePath === '' || $filePath === $this->cachedFilePath) {
            return;
        }

        if ($this->cachedFilePath !== null) {
            unset(
                $this->resolveCachedLayer[$this->cachedFilePath],
                $this->resolveAllCachedLayers[$this->cachedFilePath]
            );
        }

        $this->cachedFilePath = $filePath;
    }
}
