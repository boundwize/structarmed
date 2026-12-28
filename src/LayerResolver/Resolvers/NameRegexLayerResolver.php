<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerResolver\Resolvers;

use Boundwize\StructArmed\LayerResolver\LayerResolverInterface;

use function is_string;
use function preg_match;

/**
 * Resolves a layer by matching the fully-qualified name of a declaration against a regex pattern.
 *
 * The declaration is not limited to classes: a function or a constant is
 * matched the same way, and a closure or anonymous class is matched by the
 * name of the class or function declaring it.
 *
 * Useful for codebases where architecture layers are expressed through namespaces
 * (or namespace sub-trees) rather than file-system paths.
 *
 * Supports optional exclude patterns which prevent a name from being assigned
 * to the layer even when the primary pattern matches.
 *
 * Example:
 *   'HTTP' → pattern '/^App\\HTTP\\.*$/', excludePattern '/(Exception|URI)/'
 *   A class 'App\HTTP\Request' resolves to 'HTTP'.
 *   A class 'App\HTTP\URI'     does NOT resolve to 'HTTP' (excluded).
 */
final readonly class NameRegexLayerResolver implements LayerResolverInterface
{
    /**
     * @param array<string, array<string, mixed>> $layerPatterns
     * @phpstan-param array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }> $layerPatterns
     *        Map of layer name → pattern config.
     */
    public function __construct(private array $layerPatterns)
    {
    }

    public function resolve(string $name, string $filePath): ?string
    {
        foreach ($this->layerPatterns as $layerName => $config) {
            if (! $this->matchesPattern($config['pattern'], $name)) {
                continue;
            }

            if ($config['excludePattern'] !== null && $this->matchesPattern($config['excludePattern'], $name)) {
                continue;
            }

            // A numeric layer name is an integer as an array key.
            return (string) $layerName;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function resolveAll(string $name, string $filePath): array
    {
        $matched = [];

        foreach ($this->layerPatterns as $layerName => $config) {
            if (! $this->matchesPattern($config['pattern'], $name)) {
                continue;
            }

            if ($config['excludePattern'] !== null && $this->matchesPattern($config['excludePattern'], $name)) {
                continue;
            }

            $matched[] = (string) $layerName;
        }

        return $matched;
    }

    /**
     * @param string|list<string|null> $patterns
     */
    private function matchesPattern(string|array $patterns, string $name): bool
    {
        if (is_string($patterns)) {
            return (bool) preg_match($patterns, $name);
        }

        foreach ($patterns as $pattern) {
            if ($pattern === null) {
                continue;
            }

            if ((bool) preg_match($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
