<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerResolver;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\LayerMatcher\AnonymousClassLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\AnonymousFunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;

use function array_diff_key;
use function array_flip;
use function count;
use function in_array;
use function serialize;
use function strtolower;

/**
 * Settles the layers of collected nodes against the layer matchers and the
 * exclude matchers of an architecture. Matchers read a node, so this runs in
 * the coordinator on every run, after recursive parents are resolved, and its
 * results never reach the node cache.
 *
 * @phpstan-type LayerMatcher LayerMatcherInterface|FunctionLayerMatcherInterface|AnonymousClassLayerMatcherInterface|AnonymousFunctionLayerMatcherInterface
 * @phpstan-type LayerMatcherNodeGroups list<array{
 *     list<ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode>,
 *     class-string<LayerMatcher>
 * }>
 */
final readonly class MatcherLayerResolver
{
    /**
     * @param array<string, string|list<string>> $layers
     * @param array<string, array<string, mixed>> $layerPatterns
     * @phpstan-param array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }> $layerPatterns
     * @param array<string, list<string>> $layerExcludePaths
     * @param array<string, LayerMatcher> $layerMatchers
     * @param array<string, list<LayerMatcher>> $layerExcludeMatchers
     * @param array<string, list<LayerMatcher>> $layerPatternExcludeMatchers
     */
    public function __construct(
        private array $layers,
        private string $basePath,
        private array $layerPatterns,
        private array $layerExcludePaths,
        private array $layerMatchers,
        private array $layerExcludeMatchers,
        private array $layerPatternExcludeMatchers,
    ) {
    }

    /**
     * @param list<ClassNode> $classNodes
     * @param list<FunctionNode> $functionNodes
     * @param list<AnonymousClassNode> $anonymousClassNodes
     * @param list<AnonymousFunctionNode> $anonymousFunctionNodes
     * @return array<string, list<string>> lowercase class name → pattern-based layers it was excluded from
     */
    public function resolve(
        array $classNodes,
        array $functionNodes,
        array $anonymousClassNodes,
        array $anonymousFunctionNodes,
    ): array {
        // Keep the existing node arrays and select supported matchers once
        // per kind, rather than copying every node into one combined list.
        $nodeGroups = [
            [$classNodes, LayerMatcherInterface::class],
            [$functionNodes, FunctionLayerMatcherInterface::class],
            [$anonymousClassNodes, AnonymousClassLayerMatcherInterface::class],
            [$anonymousFunctionNodes, AnonymousFunctionLayerMatcherInterface::class],
        ];

        // Exclusions go first: a layer matcher may put a node back in a
        // layer of the same name.
        $excludedPatternLayers = $this->layerExcludeMatchers !== [] || $this->layerPatternExcludeMatchers !== []
            ? $this->applyLayerExcludeMatchers($nodeGroups)
            : [];

        if ($this->layerMatchers !== []) {
            $this->applyLayerMatchers($nodeGroups);
        }

        return $excludedPatternLayers;
    }

    /**
     * Put each node a layer matcher matches in that matcher's layer, ahead of
     * the path-based and pattern-based layers it was collected with: the first
     * matched layer, in registration order, becomes the primary layer.
     *
     * @param LayerMatcherNodeGroups $nodeGroups
     */
    private function applyLayerMatchers(array $nodeGroups): void
    {
        foreach ($nodeGroups as [$nodes, $matcherInterface]) {
            $supportedMatchers = $this->matchersForNodeKind($this->layerMatchers, $matcherInterface);

            if ($supportedMatchers === []) {
                continue;
            }

            $this->applyNodeKindLayerMatchers($nodes, $supportedMatchers);
        }
    }

    /**
     * @param list<ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode> $nodes Nodes of one kind
     * @param array<string, LayerMatcher> $layerMatchers Matchers supporting that node kind
     */
    private function applyNodeKindLayerMatchers(array $nodes, array $layerMatchers): void
    {
        foreach ($nodes as $node) {
            $layers = [];

            foreach ($layerMatchers as $layerName => $layerMatcher) {
                if ($layerMatcher->matches($node)) {
                    // A numeric layer name is an int as an array key.
                    $layers[] = (string) $layerName;
                }
            }

            if ($layers === []) {
                continue;
            }

            foreach ($node->layers as $layer) {
                if (! in_array($layer, $layers, true)) {
                    $layers[] = $layer;
                }
            }

            $node->setLayers($layers[0], $layers);
        }
    }

    /**
     * Take each node out of the path-based and pattern-based layers whose
     * exclude matcher matches it. The node's layers are resolved again
     * without those layers, so the primary layer keeps the usual precedence,
     * and a layer of the same name defined the other way still counts.
     *
     * @param LayerMatcherNodeGroups $nodeGroups
     * @return array<string, list<string>> lowercase class name → pattern-based layers it was excluded from
     */
    private function applyLayerExcludeMatchers(array $nodeGroups): array
    {
        $layerResolvers        = [];
        $excludedPatternLayers = [];

        foreach ($nodeGroups as [$nodes, $matcherInterface]) {
            $pathMatchers    = $this->excludeMatchersForNodeKind($this->layerExcludeMatchers, $matcherInterface);
            $patternMatchers = $this->excludeMatchersForNodeKind(
                $this->layerPatternExcludeMatchers,
                $matcherInterface
            );

            if ($pathMatchers === [] && $patternMatchers === []) {
                continue;
            }

            foreach ($nodes as $node) {
                $excludedPaths    = $this->matchedLayers($node, $pathMatchers);
                $excludedPatterns = $this->matchedLayers($node, $patternMatchers);

                if ($excludedPaths === [] && $excludedPatterns === []) {
                    continue;
                }

                // Nodes excluded from the same layers share one resolver.
                $resolverKey   = serialize([$excludedPaths, $excludedPatterns]);
                $layerResolver = $layerResolvers[$resolverKey] ??= ChainLayerResolver::fromLayerConfig(
                    array_diff_key($this->layers, array_flip($excludedPaths)),
                    $this->basePath,
                    array_diff_key($this->layerPatterns, array_flip($excludedPatterns)),
                    $this->layerExcludePaths
                );

                // The name the collector resolved the node's layers with.
                $scopeName = match (true) {
                    $node instanceof ClassNode => $node->className,
                    $node instanceof FunctionNode => $node->functionName,
                    default => $node->enclosingClassName ?? $node->enclosingFunctionName ?? '',
                };

                // With zero or one match, resolveAll() already determines the
                // primary layer; resolve() only settles overlapping matches.
                $remainingLayers = $layerResolver->resolveAll($scopeName, $node->file);

                $node->setLayers(
                    match (count($remainingLayers)) {
                        0       => null,
                        1       => $remainingLayers[0],
                        default => $layerResolver->resolve($scopeName, $node->file),
                    },
                    $remainingLayers
                );

                if ($excludedPatterns !== [] && $node instanceof ClassNode) {
                    $excludedPatternLayers[strtolower($node->className)] = $excludedPatterns;
                }
            }
        }

        return $excludedPatternLayers;
    }

    /**
     * The layers of the node where one of the layer's matchers matches it. A
     * node is in far fewer layers than there are matchers, so the node's
     * layers drive the lookup.
     *
     * @param array<string, list<LayerMatcher>> $layerMatchers
     * @return list<string>
     */
    private function matchedLayers(
        ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode $node,
        array $layerMatchers,
    ): array {
        $matchedLayers = [];

        foreach ($node->layers as $layer) {
            foreach ($layerMatchers[$layer] ?? [] as $layerMatcher) {
                if ($layerMatcher->matches($node)) {
                    $matchedLayers[] = $layer;
                    continue 2;
                }
            }
        }

        return $matchedLayers;
    }

    /**
     * @param array<string, list<LayerMatcher>> $layerMatchers
     * @param class-string<LayerMatcher> $matcherInterface
     * @return array<string, list<LayerMatcher>>
     */
    private function excludeMatchersForNodeKind(array $layerMatchers, string $matcherInterface): array
    {
        $supportedMatchers = [];

        foreach ($layerMatchers as $layerName => $layerNameMatchers) {
            foreach ($layerNameMatchers as $layerNameMatcher) {
                if ($layerNameMatcher instanceof $matcherInterface) {
                    $supportedMatchers[$layerName][] = $layerNameMatcher;
                }
            }
        }

        return $supportedMatchers;
    }

    /**
     * @param array<string, LayerMatcher> $layerMatchers
     * @param class-string<LayerMatcher> $matcherInterface
     * @return array<string, LayerMatcher>
     */
    private function matchersForNodeKind(array $layerMatchers, string $matcherInterface): array
    {
        $supportedMatchers = [];

        foreach ($layerMatchers as $layerName => $layerMatcher) {
            if ($layerMatcher instanceof $matcherInterface) {
                $supportedMatchers[$layerName] = $layerMatcher;
            }
        }

        return $supportedMatchers;
    }
}
