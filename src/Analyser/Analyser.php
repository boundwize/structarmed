<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\FileAnalysisProvider;
use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\Extract\ExtractionResult;
use Boundwize\StructArmed\Analyser\Parallel\ParallelAnalysisNodeExtractor;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\File\PhpFileCollector;
use Boundwize\StructArmed\File\SkipPathMatcher;
use Boundwize\StructArmed\LayerMatcher\AnonymousClassLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\AnonymousFunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;
use Boundwize\StructArmed\LayerResolver\ChainLayerResolver;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use Boundwize\StructArmed\Rule\AbstractLayerAwareRule;
use Boundwize\StructArmed\Rule\AnonymousClassRuleInterface;
use Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface;
use Boundwize\StructArmed\Rule\ComposerBasePathsAwareRuleInterface;
use Boundwize\StructArmed\Rule\ComposerJsonRuleInterface;
use Boundwize\StructArmed\Rule\ExtendedClassAwareRuleInterface;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\FixableInterface;
use Boundwize\StructArmed\Rule\FunctionRuleInterface;
use Boundwize\StructArmed\Rule\MultipleProjectRuleViolationInterface;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\ProjectRuleInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Rule\SignatureTypesAwareRuleInterface;
use Boundwize\StructArmed\Rule\UsedFunctionAwareRuleInterface;
use Boundwize\StructArmed\Rule\UsedInterfaceAwareRuleInterface;
use Boundwize\StructArmed\Rule\UsedTraitAwareRuleInterface;
use Boundwize\StructArmed\Util\Path;

use function array_change_key_case;
use function array_combine;
use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_unique;
use function array_values;
use function count;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function getcwd;
use function in_array;
use function is_dir;
use function is_file;
use function serialize;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strrchr;
use function strtolower;
use function substr;

/**
 * @phpstan-import-type LayerMatcher from Architecture
 * @phpstan-type LayerMatcherNodeGroups list<array{
 *     list<ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode>,
 *     class-string<LayerMatcher>
 * }>
 * @phpstan-type ClassDependencyMaps array{
 *     dependencies: array<string, list<string>>,
 *     inheritanceDependencies: array<string, array<string, string>>,
 *     nonClassDependencies: array<string, list<string>>,
 *     classLayerMap: array<string, list<string>>,
 *     classPrimaryLayerMap: array<string, string>,
 *     layeredClassNameMap: array<string, string>,
 *     classNodeMap: array<string, ClassNode>
 * }
 */
final readonly class Analyser
{
    private string $basePath;

    public function __construct(
        string $basePath = '',
        private ?AnalysisResultCache $analysisResultCache = null,
        private string $analysisNodeCacheNamespace = '',
        private PhpFileCollector $phpFileCollector = new PhpFileCollector(),
    ) {
        $this->basePath = $basePath !== '' ? $basePath : (string) getcwd();
    }

    /**
     * @param list<string>      $scanPaths
     * @param list<string>|null $files Pre-resolved file list; when provided, skips an internal filesForAnalysis() call.
     */
    public function analyse(
        Architecture $architecture,
        array $scanPaths = [],
        ?ProgressHandlerInterface $progressHandler = null,
        ?AnalyserOptions $analyserOptions = null,
        ?array $files = null
    ): RuleViolationCollection {
        // The node graph holds no cycles to collect, yet its size makes every
        // cycle collector run scan tens of thousands of nodes. The collector is
        // enabled again only once the graph has been released.
        $isGcEnabled = gc_enabled();
        gc_disable();

        try {
            return $this->doAnalyse($architecture, $scanPaths, $progressHandler, $analyserOptions, $files);
        } finally {
            if ($isGcEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * @param list<string>      $scanPaths
     * @param list<string>|null $files
     */
    private function doAnalyse(
        Architecture $architecture,
        array $scanPaths,
        ?ProgressHandlerInterface $progressHandler,
        ?AnalyserOptions $analyserOptions,
        ?array $files
    ): RuleViolationCollection {
        $ruleViolationCollection = new RuleViolationCollection();

        $layers          = $this->resolveLayers($architecture);
        $rules           = $architecture->getRules();
        $globalSkipPaths = $architecture->getSkipPaths();
        $ruleSkipPaths   = $architecture->getRuleSkipPaths();
        $skippedRuleKeys = array_fill_keys($architecture->getSkippedRuleKeys(), true);

        $projectRuleViolations      = [];
        $fileAnalysisRules          = [];
        $nodeRules                  = [];
        $classNodeRules             = [];
        $functionNodeRules          = [];
        $anonymousFunctionNodeRules = [];
        $anonymousClassNodeRules    = [];
        $layerAwareRules            = [];
        $hasExtendedClassAwareRule  = false;
        $hasUsedInterfaceAwareRule  = false;
        $hasUsedTraitAwareRule      = false;
        $hasUsedFunctionAwareRule   = false;
        $withSignatures             = false;

        foreach ($rules as $key => $rule) {
            if (array_key_exists($key, $skippedRuleKeys)) {
                continue;
            }

            // Grouped per node kind here so the evaluation loop below matches
            // rules to nodes without re-checking interfaces per node × rule.
            if ($rule instanceof RuleInterface || $rule instanceof MultipleRuleViolationInterface) {
                $nodeRules[$key]      = $rule;
                $classNodeRules[$key] = $rule;
            }

            if ($rule instanceof FunctionRuleInterface) {
                $nodeRules[$key]         = $rule;
                $functionNodeRules[$key] = $rule;
            }

            if ($rule instanceof AnonymousFunctionRuleInterface) {
                $nodeRules[$key]                  = $rule;
                $anonymousFunctionNodeRules[$key] = $rule;
            }

            if ($rule instanceof AnonymousClassRuleInterface) {
                $nodeRules[$key]               = $rule;
                $anonymousClassNodeRules[$key] = $rule;
            }

            if ($rule instanceof AbstractLayerAwareRule) {
                $layerAwareRules[] = $rule;
            }

            if ($rule instanceof ExtendedClassAwareRuleInterface) {
                $hasExtendedClassAwareRule = true;
            }

            if ($rule instanceof UsedInterfaceAwareRuleInterface) {
                $hasUsedInterfaceAwareRule = true;
            }

            if ($rule instanceof UsedTraitAwareRuleInterface) {
                $hasUsedTraitAwareRule = true;
            }

            if ($rule instanceof UsedFunctionAwareRuleInterface) {
                $hasUsedFunctionAwareRule = true;
            }

            if ($rule instanceof SignatureTypesAwareRuleInterface) {
                $withSignatures = true;
            }

            if ($rule instanceof FileAnalysisRuleInterface) {
                $projectRuleViolations[$key] = [];
                $fileAnalysisRules[$key]     = $rule;
                continue;
            }

            if (! $rule instanceof ProjectRuleInterface && ! $rule instanceof MultipleProjectRuleViolationInterface) {
                continue;
            }

            $projectRuleViolations[$key] = [];

            $projectRuleSkipPaths = $this->mergedSkipPaths($globalSkipPaths, $ruleSkipPaths[$key] ?? []);

            if ($rule instanceof MultipleProjectRuleViolationInterface) {
                $violations = $rule->evaluateProjectAll($this->basePath, $architecture, $projectRuleSkipPaths);
            } else {
                $single     = $rule->evaluateProject($this->basePath, $architecture, $projectRuleSkipPaths);
                $violations = $single instanceof RuleViolation ? [$single] : [];
            }

            $projectRuleViolations[$key] = $this->withoutSkippedProjectViolations(
                $violations,
                $projectRuleSkipPaths,
            );
        }

        $layerPatterns      = $architecture->getLayerPatterns();
        $layerExcludePaths  = $architecture->getLayerExcludePaths();
        $chainLayerResolver = ChainLayerResolver::fromLayerConfig(
            $layers,
            $this->basePath,
            $layerPatterns,
            $layerExcludePaths
        );

        $files               ??= $this->filesForAnalysis($architecture, $scanPaths, $layers);
        $withFileAnalysis      = $fileAnalysisRules !== [];
        $hasClassLikeUsageRule = $hasExtendedClassAwareRule || $hasUsedInterfaceAwareRule || $hasUsedTraitAwareRule;

        $layerMatchers               = $architecture->getLayerMatchers();
        $layerExcludeMatchers        = $architecture->getLayerExcludeMatchers();
        $layerPatternExcludeMatchers = $architecture->getLayerPatternExcludeMatchers();
        $hasLayerExcludeMatchers     = $layerExcludeMatchers !== [] || $layerPatternExcludeMatchers !== [];
        $hasLayerMatchers            = $layerMatchers !== [] || $hasLayerExcludeMatchers;

        // Anonymous nodes are read only by their own rules, the usage passes
        // and layer matchers. Without those, parallel workers leave them out
        // of their results. Function usage and layer matchers read both kinds.
        $readsAnonymousNodes = $hasUsedFunctionAwareRule || $hasLayerMatchers;
        $anonymousNodeFlags  = 0;

        if ($readsAnonymousNodes || $anonymousClassNodeRules !== [] || $hasClassLikeUsageRule) {
            $anonymousNodeFlags |= ParallelAnalysisNodeExtractor::WITH_ANONYMOUS_CLASSES;
        }

        if ($readsAnonymousNodes || $anonymousFunctionNodeRules !== []) {
            $anonymousNodeFlags |= ParallelAnalysisNodeExtractor::WITH_ANONYMOUS_FUNCTIONS;
        }

        $extractionResult = $this->collectAnalysisNodes(
            $files,
            $progressHandler,
            $layers,
            $layerPatterns,
            $chainLayerResolver,
            $analyserOptions ?? AnalyserOptions::parallel(),
            $withFileAnalysis,
            $layerExcludePaths,
            $withSignatures,
            $hasClassLikeUsageRule || $hasUsedFunctionAwareRule,
            $architecture->hasDocblockDependencies(),
            $anonymousNodeFlags,
        );
        $classNodes       = $extractionResult->classNodes;

        if ($withFileAnalysis) {
            $fileAnalyses = FileAnalysisProvider::forScope($extractionResult->fileAnalyses, $files)->analyses();

            foreach ($fileAnalysisRules as $key => $rule) {
                $projectRuleViolations[$key] = $rule->evaluateFileAnalyses(
                    $this->basePath,
                    $architecture,
                    $fileAnalyses,
                    $this->mergedSkipPaths($globalSkipPaths, $ruleSkipPaths[$key] ?? []),
                );
            }

            // File rules have consumed the syntax facts. Keep only the node and
            // usage data needed by the remaining analysis passes.
            $extractionResult = new ExtractionResult(
                $classNodes,
                [],
                $extractionResult->anonymousClassNodes,
                $extractionResult->fileReferences,
                $extractionResult->fileInstantiations,
                $extractionResult->functionNodes,
                $extractionResult->anonymousFunctionNodes,
            );
            unset($fileAnalyses);
        }

        $excludedPatternLayers = [];

        // Node rules and layer matchers may query inheritance. Declarative
        // ruleset checks use separate dependency resolution.
        if ($nodeRules !== [] || $hasLayerMatchers) {
            $this->resolveRecursiveParents($classNodes, $extractionResult->anonymousClassNodes);
        }

        // Matched layers depend on other files through the parent chain, so
        // they are settled here on every run rather than in the node cache,
        // before anything below reads a layer.
        if ($hasLayerMatchers) {
            // Keep the existing node arrays and select supported matchers once
            // per kind, rather than copying every node into one combined list.
            $matcherNodeGroups = [
                [$classNodes, LayerMatcherInterface::class],
                [$extractionResult->functionNodes, FunctionLayerMatcherInterface::class],
                [$extractionResult->anonymousClassNodes, AnonymousClassLayerMatcherInterface::class],
                [$extractionResult->anonymousFunctionNodes, AnonymousFunctionLayerMatcherInterface::class],
            ];

            // Exclusions go first: a layer matcher may put a node back in a
            // layer of the same name.
            if ($hasLayerExcludeMatchers) {
                $excludedPatternLayers = $this->applyLayerExcludeMatchers(
                    $matcherNodeGroups,
                    $layerExcludeMatchers,
                    $layerPatternExcludeMatchers,
                    $layers,
                    $layerPatterns,
                    $layerExcludePaths
                );
            }

            if ($layerMatchers !== []) {
                $this->applyLayerMatchers($matcherNodeGroups, $layerMatchers);
            }

            unset($matcherNodeGroups);
        }

        // Node rules may query resolved function calls.
        if ($nodeRules !== []) {
            $this->resolveFunctionFallbackCalls(
                [
                    $classNodes,
                    $extractionResult->functionNodes,
                    $extractionResult->anonymousFunctionNodes,
                    $extractionResult->anonymousClassNodes,
                ],
                $extractionResult->functionNodes,
            );
        }

        if ($hasClassLikeUsageRule) {
            $this->markClassLikeUsage(
                $classNodes,
                $extractionResult,
                $hasExtendedClassAwareRule,
                $hasUsedInterfaceAwareRule,
            );
        }

        if ($hasUsedFunctionAwareRule) {
            $this->markFunctionUsage($classNodes, $extractionResult);
        }

        $nodeRuleGroups = [
            [$extractionResult->functionNodes, $functionNodeRules],
            [$extractionResult->anonymousFunctionNodes, $anonymousFunctionNodeRules],
            [$extractionResult->anonymousClassNodes, $anonymousClassNodeRules],
        ];

        // File facts and usage references are no longer needed. Release them
        // before allocating the dependency maps and evaluating node rules.
        unset($extractionResult);

        foreach ($projectRuleViolations as $key => $violations) {
            $isFixable = $rules[$key] instanceof FixableInterface;
            $this->addViolations($violations, $key, $isFixable, $ruleViolationCollection);
        }

        // The collection holds its own clones, so the originals are released.
        unset($projectRuleViolations, $violations);

        // Evaluate declarative ruleset alongside class rules, but buffer its
        // violations so report ordering remains class rules before ruleset.
        $rulesetAllowedLayerMaps = $this->rulesetAllowedLayerMaps($architecture->getRuleset());

        $classViolationSkipMaps = [];

        foreach ($architecture->getClassViolationSkips() as $skipClassName => $skippedDependencies) {
            $classViolationSkipMaps[$skipClassName] = array_fill_keys($skippedDependencies, true);
        }

        $globalSkipPathMatcher      = SkipPathMatcher::compile($this->basePath, $globalSkipPaths);
        $ruleSkipMatchers           = $this->ruleSkipMatchers($nodeRules, $ruleSkipPaths);
        $rulesetSkipPaths           = $architecture->getRulesetSkipPaths();
        $rulesetSkipPathMatcher     = SkipPathMatcher::compile($this->basePath, $rulesetSkipPaths);
        $rulesetViolationCollection = new RuleViolationCollection();
        $hasRuleset                 = $rulesetAllowedLayerMaps !== [];
        $scanScopeLayerMap          = $hasRuleset ? $this->scanScopeLayerMap($architecture) : [];
        $hasLayerAwareRules         = $layerAwareRules !== [];
        $classDependencyMaps        = $this->classDependencyMaps($classNodes, $hasRuleset, $hasLayerAwareRules);
        $dependencyMap              = $classDependencyMaps['dependencies'];
        $inheritanceDependencyMap   = $classDependencyMaps['inheritanceDependencies'];
        $classLayerMap              = $classDependencyMaps['classLayerMap'];
        $classPrimaryLayerMap       = $classDependencyMaps['classPrimaryLayerMap'];
        $layeredClassNameMap        = $classDependencyMaps['layeredClassNameMap'];

        $resolvedInheritedDependencies = [];

        // Scanned class names that some class uses as a function or constant.
        $nonClassLayeredClassNames = [];

        foreach ($hasRuleset ? $classNodes : [] as $classNode) {
            foreach ($classNode->nonClassDependencies as $nonClassDependency) {
                if (isset($classPrimaryLayerMap[$nonClassDependency])) {
                    $nonClassLayeredClassNames[$nonClassDependency] = $nonClassDependency;
                }
            }
        }

        // Whether a dependency is allowed depends only on the class's layer, and
        // the same dependencies recur across many classes, so each allowed
        // (layer, dependency) pair is checked once.
        $allowedDependencies = [];

        if ($hasLayerAwareRules) {
            // Built once here so the rules share one lowercase copy.
            $classNodeMap          = $classDependencyMaps['classNodeMap'];
            $lowercaseClassNodeMap = array_change_key_case($classNodeMap);

            foreach ($layerAwareRules as $layerAwareRule) {
                $layerAwareRule->injectClassNodeMap($classNodeMap, $lowercaseClassNodeMap);
            }
        }

        // Function-likes and anonymous classes are not part of the class
        // hierarchy, so they take no part in the declarative ruleset below; a
        // rule only sees the node kind whose interface it implements, so each
        // node collection is paired with the rules grouped for its kind above.
        try {
            $this->evaluateClassNodeRules(
                $classNodes,
                $classNodeRules,
                $globalSkipPathMatcher,
                $ruleSkipMatchers,
                $ruleViolationCollection
            );
            $this->evaluateNodeRules(
                $nodeRuleGroups,
                $globalSkipPathMatcher,
                $ruleSkipMatchers,
                $ruleViolationCollection
            );
        } finally {
            // The rules outlive this call with the architecture; left in place,
            // the maps would keep the whole class node graph alive after it.
            foreach ($layerAwareRules as $layerAwareRule) {
                $layerAwareRule->injectClassNodeMap([], []);
            }
        }

        // Function-like and anonymous class nodes are referenced only from
        // here; the ruleset checks below read class nodes alone.
        unset($nodeRuleGroups);

        // Declarative ruleset dependency checks, per class node.
        foreach ($hasRuleset ? $classNodes : [] as $classNode) {
            if ($globalSkipPathMatcher->isSkipped($classNode->file)) {
                continue;
            }

            if ($classNode->layer === null) {
                continue;
            }

            if ($rulesetSkipPaths !== [] && $rulesetSkipPathMatcher->isSkipped($classNode->file)) {
                continue;
            }

            $allowedLayerMap = $rulesetAllowedLayerMaps[$classNode->layer] ?? null;

            if ($allowedLayerMap === null) {
                // Layer not listed in ruleset — no restriction.
                continue;
            }

            $skippedDepsForClass = $classViolationSkipMaps[$classNode->className] ?? [];
            $dependencies        = $this->dependenciesForClass(
                $classNode->className,
                $dependencyMap,
                $inheritanceDependencyMap,
                $resolvedInheritedDependencies
            );

            foreach ($dependencies as $dependency) {
                if (
                    isset($skippedDepsForClass[$dependency])
                    || isset($allowedDependencies[$classNode->layer][$dependency])
                ) {
                    continue;
                }

                $primaryLayer = $classPrimaryLayerMap[$dependency] ?? null;
                $scannedName  = $dependency;
                $isMemoised   = true;

                // Class-like names are case-insensitive, so a name that misses
                // by letter case alone is still that scanned class. A function
                // or constant of that name, in any letter case, is not, so the
                // outcome depends on the class using it and is not memoised.
                $declaredName = $primaryLayer === null
                    ? $layeredClassNameMap[strtolower($dependency)] ?? null
                    : $nonClassLayeredClassNames[$dependency] ?? null;

                if ($declaredName !== null) {
                    $isMemoised   = false;
                    $primaryLayer = null;

                    if (! $this->isNonClassDependency($dependency, $classNode->className, $classDependencyMaps)) {
                        $scannedName  = $declaredName;
                        $primaryLayer = $classPrimaryLayerMap[$declaredName];
                    }
                }

                // Same primary layer is always allowed. This check is not redundant
                // with the loop below: for a dep whose primary layer is a PSR-4
                // catch-all, $depLayers is re-resolved without its file path and
                // therefore need not contain the primary layer.
                if ($primaryLayer === $classNode->layer) {
                    if ($isMemoised) {
                        $allowedDependencies[$classNode->layer][$dependency] = true;
                    }

                    continue;
                }

                if ($primaryLayer !== null && ! array_key_exists($primaryLayer, $scanScopeLayerMap)) {
                    // Scanned dep in a specific layer (not a PSR4 catch-all): keep every
                    // layer collected at scan time, including path-based ones.
                    $depLayers = $classLayerMap[$scannedName] ?? [$primaryLayer];
                } else {
                    // Unscanned or catch-all dep: resolve layers without a known file path.
                    $depLayers = $chainLayerResolver->resolveAll($dependency, '');

                    // The name alone would bring back a pattern layer the
                    // class was excluded from by a matcher. Class-like names
                    // are case-insensitive; a function or constant of the
                    // same name is not that class, so the outcome for such a
                    // name depends on the class using it and is not memoised.
                    $excludedLayers = $excludedPatternLayers === []
                        ? []
                        : $excludedPatternLayers[strtolower($dependency)] ?? [];
                    $isMemoised     = $isMemoised && $excludedLayers === [];

                    if (
                        $excludedLayers !== []
                        && ! $this->isNonClassDependency($dependency, $classNode->className, $classDependencyMaps)
                    ) {
                        $depLayers = array_values(array_diff($depLayers, $excludedLayers));
                    }
                }

                // External / unregistered dependency — not restricted.
                $isAllowed = $depLayers === [];

                // A dependency is permitted when any of its layers is the class's own
                // layer (shared secondary layer) or is explicitly allowed, regardless
                // of whether the dependency was scanned or resolved without a file path.
                foreach ($depLayers as $depLayer) {
                    if ($classNode->layer === $depLayer || isset($allowedLayerMap[$depLayer])) {
                        $isAllowed = true;
                        break;
                    }
                }

                if ($isAllowed) {
                    if ($isMemoised) {
                        $allowedDependencies[$classNode->layer][$dependency] = true;
                    }

                    continue;
                }

                $violatingLayer = $primaryLayer ?? $depLayers[0];

                $rulesetViolationCollection->add(new RuleViolation(
                    message:   sprintf(
                        '%s [%s] in layer [%s] must not depend on [%s] which belongs to layer [%s]',
                        $classNode->getType(),
                        $classNode->className,
                        $classNode->layer,
                        $dependency,
                        $violatingLayer
                    ),
                    file:      $classNode->file,
                    line:      $classNode->line,
                    className: $classNode->className,
                    layer:     $classNode->layer,
                    ruleKey:   'ruleset.' . $classNode->layer,
                ));
            }
        }

        // Extraction order varies with cache state and parallel workers, so sort
        // to keep reports, the violation cache and baselines stable across runs.
        // Each group is sorted on its own to keep ruleset violations last.
        if ($ruleViolationCollection->hasViolations()) {
            $ruleViolationCollection->sort();
        }

        if ($rulesetViolationCollection->hasViolations()) {
            $rulesetViolationCollection->sort();
        }

        $ruleViolationCollection->merge($rulesetViolationCollection);

        return $ruleViolationCollection;
    }

    /**
     * Evaluates the class nodes against the class rules. A rule implementing
     * MultipleRuleViolationInterface reports through evaluateAll(), every
     * other one through evaluate().
     *
     * @param list<ClassNode> $classNodes
     * @param array<string, RuleInterface|MultipleRuleViolationInterface> $rules Class rules, by key
     * @param array<string, SkipPathMatcher> $ruleSkipMatchers
     */
    private function evaluateClassNodeRules(
        array $classNodes,
        array $rules,
        SkipPathMatcher $globalSkipPathMatcher,
        array $ruleSkipMatchers,
        RuleViolationCollection $ruleViolationCollection
    ): void {
        foreach ($classNodes as $classNode) {
            if ($globalSkipPathMatcher->isSkipped($classNode->file)) {
                continue;
            }

            foreach ($rules as $key => $rule) {
                if (isset($ruleSkipMatchers[$key]) && $ruleSkipMatchers[$key]->isSkipped($classNode->file)) {
                    continue;
                }

                if (! $rule->appliesTo($classNode)) {
                    continue;
                }

                if ($rule instanceof MultipleRuleViolationInterface) {
                    $violations = $rule->evaluateAll($classNode);
                } else {
                    $violation  = $rule->evaluate($classNode);
                    $violations = $violation instanceof RuleViolation ? [$violation] : [];
                }

                if ($violations !== []) {
                    $isFixable = $rule instanceof FixableInterface;
                    $this->addViolations($violations, $key, $isFixable, $ruleViolationCollection);
                }
            }
        }
    }

    /**
     * Evaluates each function-like and anonymous class node collection
     * against the rules grouped for its node kind, in a single evaluation
     * implementation: their rule interfaces share the appliesTo()/evaluate()
     * method names, and a rule only receives the node kind whose interface it
     * implements.
     *
     * @param list<array{0: list<object>, 1: array<string, object>}> $nodeGroups
     * @param array<string, SkipPathMatcher> $ruleSkipMatchers
     * @phpstan-param list<array{
     *     0: list<FunctionNode>|list<AnonymousFunctionNode>|list<AnonymousClassNode>,
     *     1: array<string, FunctionRuleInterface|AnonymousFunctionRuleInterface|AnonymousClassRuleInterface>
     * }> $nodeGroups
     */
    private function evaluateNodeRules(
        array $nodeGroups,
        SkipPathMatcher $globalSkipPathMatcher,
        array $ruleSkipMatchers,
        RuleViolationCollection $ruleViolationCollection
    ): void {
        foreach ($nodeGroups as [$nodes, $rules]) {
            if ($rules === []) {
                continue;
            }

            $this->evaluateNodeKindRules(
                $nodes,
                $rules,
                $globalSkipPathMatcher,
                $ruleSkipMatchers,
                $ruleViolationCollection
            );
        }
    }

    /**
     * @param list<object> $nodes Nodes of one kind
     * @param array<string, object> $rules Rules grouped for that node kind, by key
     * @param array<string, SkipPathMatcher> $ruleSkipMatchers
     * @phpstan-param list<FunctionNode>|list<AnonymousFunctionNode>|list<AnonymousClassNode> $nodes
     * @phpstan-param array<string, FunctionRuleInterface|AnonymousFunctionRuleInterface
     *     |AnonymousClassRuleInterface> $rules
     */
    private function evaluateNodeKindRules(
        array $nodes,
        array $rules,
        SkipPathMatcher $globalSkipPathMatcher,
        array $ruleSkipMatchers,
        RuleViolationCollection $ruleViolationCollection
    ): void {
        foreach ($nodes as $node) {
            if ($globalSkipPathMatcher->isSkipped($node->file)) {
                continue;
            }

            foreach ($rules as $key => $rule) {
                if (isset($ruleSkipMatchers[$key]) && $ruleSkipMatchers[$key]->isSkipped($node->file)) {
                    continue;
                }

                if (! $rule->appliesTo($node)) {
                    continue;
                }

                $violation = $rule->evaluate($node);

                if ($violation instanceof RuleViolation) {
                    $isFixable = $rule instanceof FixableInterface;
                    $this->addViolations([$violation], $key, $isFixable, $ruleViolationCollection);
                }
            }
        }
    }

    /**
     * @param RuleViolation[] $violations
     */
    private function addViolations(
        array $violations,
        string $ruleKey,
        bool $isFixable,
        RuleViolationCollection $ruleViolationCollection
    ): void {
        foreach ($violations as $violation) {
            // clone before adding to the collection so reused rule violations stay independent.
            $freshViolation = clone $violation;

            $freshViolation->ruleKey = $ruleKey;
            $freshViolation->fixable = $isFixable;
            $ruleViolationCollection->add($freshViolation);
        }
    }

    /**
     * Expand `+LayerName` references in a ruleset into their concrete allowed layers,
     * keyed as hash maps so the per-dependency hot loop uses O(1) isset() lookups
     * instead of in_array()/array_intersect() scans.
     *
     * `+LayerName` means: include `LayerName` itself and all layers that `LayerName` is allowed to depend on.
     * References to unknown layers expand to nothing. Circular references are skipped.
     *
     * @param array<string, list<string>> $ruleset
     * @return array<string, array<string, true>>
     */
    private function rulesetAllowedLayerMaps(array $ruleset): array
    {
        $allowedLayerMaps = [];

        foreach ($ruleset as $layer => $allowedLayers) {
            $expandedLayers           = [$layer => true];
            $allowedLayerMaps[$layer] = $this->expandAllowedLayers($allowedLayers, $ruleset, $expandedLayers);
        }

        return $allowedLayerMaps;
    }

    /**
     * @param list<string>                $allowedLayers
     * @param array<string, list<string>> $ruleset
     * @param array<string, true>         $expandedLayers Shared across branches to expand each reference only once.
     * @return array<string, true>
     */
    private function expandAllowedLayers(array $allowedLayers, array $ruleset, array &$expandedLayers): array
    {
        $allowedLayerMap = [];

        foreach ($allowedLayers as $allowedLayer) {
            if (! str_starts_with($allowedLayer, '+')) {
                $allowedLayerMap[$allowedLayer] = true;
                continue;
            }

            $referencedLayer = substr($allowedLayer, 1);

            if (isset($expandedLayers[$referencedLayer])) {
                continue;
            }

            // Include the referenced layer itself, then recursively its allowed layers.
            $expandedLayers[$referencedLayer]  = true;
            $allowedLayerMap[$referencedLayer] = true;

            $allowedLayerMap += $this->expandAllowedLayers($ruleset[$referencedLayer] ?? [], $ruleset, $expandedLayers);
        }

        return $allowedLayerMap;
    }

    /**
     * Empty layer paths are PSR-4 scan scopes resolved from composer.json, not
     * ruleset dependency layers. Classes found only through these layers are
     * treated like external dependencies during ruleset checks. A 'Source'
     * layer synthesised by resolveLayers() is a scan scope for the same reason.
     *
     * @return array<string, true>
     */
    private function scanScopeLayerMap(Architecture $architecture): array
    {
        $scanScopeLayerMap = [];

        $layerMatchers = $architecture->getLayerMatchers();

        foreach ($architecture->getLayers() as $layerName => $layerPaths) {
            // A layer a matcher also fills is a layer of the ruleset.
            if ($layerPaths === [] && ! isset($layerMatchers[$layerName])) {
                $scanScopeLayerMap[$layerName] = true;
            }
        }

        if ($this->isSourceSynthesised($architecture)) {
            $scanScopeLayerMap['Source'] = true;
        }

        return $scanScopeLayerMap;
    }

    /**
     * Whether resolveLayers() fills the 'Source' layer from composer.json
     * PSR-4 paths because the architecture leaves it undefined or empty.
     */
    private function isSourceSynthesised(Architecture $architecture): bool
    {
        $sourcePaths = $architecture->getLayers()['Source'] ?? null;

        return $sourcePaths === null || $sourcePaths === [];
    }

    /**
     * @param array<string, object> $nodeRules Node rules of every kind, by key
     * @param array<string, list<string>>  $ruleSkipPaths
     * @return array<string, SkipPathMatcher>
     */
    private function ruleSkipMatchers(array $nodeRules, array $ruleSkipPaths): array
    {
        $ruleSkipMatchers = [];

        foreach ($ruleSkipPaths as $key => $skipPaths) {
            if (! isset($nodeRules[$key]) || $skipPaths === []) {
                continue;
            }

            $ruleSkipMatchers[$key] = SkipPathMatcher::compile($this->basePath, $skipPaths);
        }

        return $ruleSkipMatchers;
    }

    /**
     * @param list<string> $globalSkipPaths
     * @param list<string> $ruleSkipPaths
     * @return list<string>
     */
    private function mergedSkipPaths(array $globalSkipPaths, array $ruleSkipPaths): array
    {
        if ($globalSkipPaths === []) {
            return $ruleSkipPaths;
        }

        if ($ruleSkipPaths === []) {
            return $globalSkipPaths;
        }

        return array_values(array_unique([...$globalSkipPaths, ...$ruleSkipPaths]));
    }

    /**
     * @param list<ClassNode> $classNodes
     * @return ClassDependencyMaps
     */
    private function classDependencyMaps(
        array $classNodes,
        bool $collectRulesetMaps,
        bool $collectClassNodeMap,
    ): array {
        if (! $collectRulesetMaps && ! $collectClassNodeMap) {
            return [
                'dependencies'            => [],
                'inheritanceDependencies' => [],
                'nonClassDependencies'    => [],
                'classLayerMap'           => [],
                'classPrimaryLayerMap'    => [],
                'layeredClassNameMap'     => [],
                'classNodeMap'            => [],
            ];
        }

        $dependencyMap            = [];
        $inheritanceDependencyMap = [];
        $nonClassDependencyMap    = [];
        $classLayerMap            = [];
        $classPrimaryLayerMap     = [];
        $layeredClassNameMap      = [];
        $classNodeMap             = [];

        foreach ($classNodes as $classNode) {
            if ($collectClassNodeMap) {
                $classNodeMap[$classNode->className] = $classNode;
            }

            if (! $collectRulesetMaps) {
                continue;
            }

            // Class-like names are case-insensitive, so both maps are keyed by
            // the lowercase name, and each inheritance target carries its
            // lowercase lookup key next to the spelling it was written with.
            // Dependency values themselves are never normalised: they may name
            // constants, which are case-sensitive.
            $classNameKey                 = strtolower($classNode->className);
            $dependencyMap[$classNameKey] = $classNode->dependencies;
            $inheritanceDependencies      = [];

            foreach ($classNode->implements as $interface) {
                $inheritanceDependencies[strtolower($interface)] ??= $interface;
            }

            foreach ($classNode->interfaceExtends as $interface) {
                $inheritanceDependencies[strtolower($interface)] ??= $interface;
            }

            if ($classNode->extends !== null) {
                $inheritanceDependencies[strtolower($classNode->extends)] ??= $classNode->extends;
            }

            foreach ($classNode->traits as $trait) {
                $inheritanceDependencies[strtolower($trait)] ??= $trait;
            }

            $inheritanceDependencyMap[$classNameKey] = $inheritanceDependencies;

            // Only a name of a class excluded from a pattern layer, or a name that
            // matches a scanned class, by letter case alone or exactly, is ever
            // looked up here, to tell that class from a function or constant.
            if ($classNode->nonClassDependencies !== []) {
                $nonClassDependencyMap[$classNameKey] = $classNode->nonClassDependencies;
            }

            if ($classNode->layers !== []) {
                $classLayerMap[$classNode->className] = $classNode->layers;
            }

            if ($classNode->layer !== null) {
                $classPrimaryLayerMap[$classNode->className] = $classNode->layer;
                $layeredClassNameMap[$classNameKey]          = $classNode->className;
            }
        }

        return [
            'dependencies'            => $dependencyMap,
            'inheritanceDependencies' => $inheritanceDependencyMap,
            'nonClassDependencies'    => $nonClassDependencyMap,
            'classLayerMap'           => $classLayerMap,
            'classPrimaryLayerMap'    => $classPrimaryLayerMap,
            'layeredClassNameMap'     => $layeredClassNameMap,
            'classNodeMap'            => $classNodeMap,
        ];
    }

    /**
     * Whether the class and the class-likes it inherits from only ever use
     * $dependency as a function or constant name.
     *
     * @param ClassDependencyMaps $classDependencyMaps
     */
    private function isNonClassDependency(string $dependency, string $className, array $classDependencyMaps): bool
    {
        // All three are keyed by lowercase class-like name.
        $dependencyMap            = $classDependencyMaps['dependencies'];
        $inheritanceDependencyMap = $classDependencyMaps['inheritanceDependencies'];
        $nonClassDependencyMap    = $classDependencyMaps['nonClassDependencies'];
        $isNonClassDependency     = false;
        $classNameKeys            = [strtolower($className)];
        $seen                     = [];

        while ($classNameKeys !== []) {
            $classNameKey = array_pop($classNameKeys);

            if (isset($seen[$classNameKey])) {
                continue;
            }

            $seen[$classNameKey] = true;

            if (in_array($dependency, $dependencyMap[$classNameKey] ?? [], true)) {
                if (! in_array($dependency, $nonClassDependencyMap[$classNameKey] ?? [], true)) {
                    return false;
                }

                $isNonClassDependency = true;
            }

            foreach ($inheritanceDependencyMap[$classNameKey] ?? [] as $inheritedKey => $inherited) {
                $classNameKeys[] = $inheritedKey;
            }
        }

        return $isNonClassDependency;
    }

    /**
     * @param array<string, list<string>>          $dependencyMap            Keyed by lowercase class-like name
     * @param array<string, array<string, string>> $inheritanceDependencyMap Keyed by lowercase class-like name
     * @param array<string, list<string>>          $resolvedInheritedDependencies
     * @return list<string>
     */
    private function dependenciesForClass(
        string $className,
        array $dependencyMap,
        array $inheritanceDependencyMap,
        array &$resolvedInheritedDependencies
    ): array {
        $classNameKey = strtolower($className);
        $dependencies = $dependencyMap[$classNameKey] ?? [];
        $inherited    = $inheritanceDependencyMap[$classNameKey] ?? [];

        if ($inherited === []) {
            return array_values(array_unique($dependencies));
        }

        // Deduplicate while merging shared ancestors, retaining first-seen
        // order and the original spelling of function and constant names.
        $dependencies = array_combine($dependencies, $dependencies);
        $seen         = [$classNameKey => true];

        foreach ($inherited as $dependencyKey => $dependency) {
            $cycleDetected = false;
            $resolved      = $this->dependenciesForInheritanceDependency(
                $dependencyKey,
                $dependencyMap,
                $inheritanceDependencyMap,
                $resolvedInheritedDependencies,
                $seen,
                $cycleDetected
            );

            $dependencies[$dependency] = $dependency;

            foreach ($resolved as $resolvedDependency) {
                $dependencies[$resolvedDependency] = $resolvedDependency;
            }
        }

        return array_values($dependencies);
    }

    /**
     * Returns the dependencies the inheritance target brings in, without the
     * target itself: each caller adds the target in the spelling it was
     * written with, so the cached list is shared as is.
     *
     * `$dependencyKey` is the lowercase lookup key of the inheritance target.
     *
     * @param array<string, list<string>>          $dependencyMap            Keyed by lowercase class-like name
     * @param array<string, array<string, string>> $inheritanceDependencyMap Keyed by lowercase class-like name
     * @param array<string, list<string>>          $resolvedInheritedDependencies
     * @param array<string, true>                  $seen
     * @return list<string>
     */
    private function dependenciesForInheritanceDependency(
        string $dependencyKey,
        array $dependencyMap,
        array $inheritanceDependencyMap,
        array &$resolvedInheritedDependencies,
        array &$seen,
        bool &$cycleDetected
    ): array {
        if (isset($seen[$dependencyKey])) {
            $cycleDetected = true;

            return [];
        }

        if (isset($resolvedInheritedDependencies[$dependencyKey])) {
            return $resolvedInheritedDependencies[$dependencyKey];
        }

        $hasCycle             = false;
        $resolvedDependencies = $dependencyMap[$dependencyKey] ?? [];
        $resolvedDependencies = array_combine($resolvedDependencies, $resolvedDependencies);
        // Share the active path across recursion instead of copying it at
        // each depth. Remove this entry before returning to a sibling branch.
        $seen[$dependencyKey] = true;

        foreach ($inheritanceDependencyMap[$dependencyKey] ?? [] as $inheritedDependencyKey => $inheritedDependency) {
            $childHasCycle = false;
            $resolved      = $this->dependenciesForInheritanceDependency(
                $inheritedDependencyKey,
                $dependencyMap,
                $inheritanceDependencyMap,
                $resolvedInheritedDependencies,
                $seen,
                $childHasCycle
            );

            $resolvedDependencies[$inheritedDependency] = $inheritedDependency;

            foreach ($resolved as $resolvedDependency) {
                $resolvedDependencies[$resolvedDependency] = $resolvedDependency;
            }

            $hasCycle = $hasCycle || $childHasCycle;
        }

        unset($seen[$dependencyKey]);

        $resolvedDependencies = array_values($resolvedDependencies);

        if (! $hasCycle) {
            $resolvedInheritedDependencies[$dependencyKey] = $resolvedDependencies;
        }

        $cycleDetected = $hasCycle;

        return $resolvedDependencies;
    }

    /**
     * A node's own inheritance-clause names (and the imports that exist for
     * them) are structural relations, not value references. Excluding them
     * keeps "referenced" meaningful for the unresolved dynamic instantiation
     * check: a class extended by a child is not thereby a possible
     * `new $class` target. The usage-aware deletion rules are unaffected —
     * each combines this flag with its structural extended/implemented/trait
     * marking.
     *
     * @param list<string>        $dependencies
     * @param array<string|null>  $clauseNames  Structural names and dependencies used only as functions or constants
     * @param array<string, true> $used
     */
    private function markDependenciesUsed(array $dependencies, array $clauseNames, array &$used): void
    {
        $excludedKeys = [];

        foreach ($clauseNames as $clauseName) {
            if ($clauseName !== null) {
                $excludedKeys[strtolower($clauseName)] = true;
            }
        }

        foreach ($dependencies as $dependency) {
            $dependencyKey = strtolower($dependency);

            if (! isset($excludedKeys[$dependencyKey])) {
                $used[$dependencyKey] = true;
            }
        }
    }

    /**
     * Collect and apply class-like usage flags with one collection pass and one
     * application pass over the class nodes. Extended classes use the recursive
     * parent chain resolved by {@see resolveRecursiveParents()}; instantiated
     * classes come from resolved `new` expressions collected per file.
     *
     * @param list<ClassNode> $classNodes
     */
    private function markClassLikeUsage(
        array $classNodes,
        ExtractionResult $extractionResult,
        bool $markExtended,
        bool $markImplemented,
    ): void {
        $extended    = [];
        $implemented = [];
        $used        = [];

        foreach ($classNodes as $classNode) {
            if ($markExtended) {
                foreach ($classNode->parentClasses as $parentClass) {
                    $extended[strtolower($parentClass)] = true;
                }
            }

            if ($markImplemented) {
                foreach ($classNode->parentInterfaces as $parentInterface) {
                    $implemented[strtolower($parentInterface)] = true;
                }
            }

            foreach ($classNode->traits as $trait) {
                $used[strtolower($trait)] = true;
            }

            $this->markDependenciesUsed(
                $classNode->dependencies,
                [
                    $classNode->className,
                    $classNode->extends,
                    ...$classNode->implements,
                    ...$classNode->interfaceExtends,
                    ...$classNode->traits,
                    ...$classNode->nonClassDependencies,
                ],
                $used,
            );
        }

        // Anonymous classes have no ClassNode of their own, so their inheritance
        // and trait-use relationships, and their body references, are tracked
        // separately.
        foreach ($extractionResult->anonymousClassNodes as $anonymousClassNode) {
            if ($markExtended && $anonymousClassNode->extends !== null) {
                $extended[strtolower($anonymousClassNode->extends)] = true;
            }

            if ($markImplemented) {
                foreach ($anonymousClassNode->implements as $interface) {
                    $implemented[strtolower($interface)] = true;
                }
            }

            foreach ($anonymousClassNode->traits as $trait) {
                $used[strtolower($trait)] = true;
            }

            $this->markDependenciesUsed(
                $anonymousClassNode->dependencies,
                [
                    $anonymousClassNode->extends,
                    ...$anonymousClassNode->implements,
                    ...$anonymousClassNode->traits,
                    ...$anonymousClassNode->nonClassDependencies,
                ],
                $used,
            );
        }

        // References made outside any class-like scope — procedural functions
        // and top-level statements — have no ClassNode either, so they are
        // tracked per file.
        foreach ($extractionResult->fileReferences as $references) {
            foreach ($references as $reference) {
                $used[strtolower($reference)] = true;
            }
        }

        $instantiated    = [];
        $deferredMarkers = [];

        foreach ($extractionResult->fileInstantiations as $instantiations) {
            foreach ($instantiations as $instantiation) {
                $deferredMarker = AnalysisNodeCollector::parseDeferredInstantiationMarker($instantiation);

                if ($deferredMarker === null) {
                    $instantiated[strtolower($instantiation)] = true;

                    continue;
                }

                $deferredMarkers[$instantiation] = $deferredMarker;
            }
        }

        // Classes whose descendants are instantiated too (`new static()`).
        $instantiatedWithDescendants = [];

        if ($deferredMarkers !== []) {
            $this->resolveDeferredInstantiations(
                $deferredMarkers,
                $classNodes,
                $extractionResult->anonymousClassNodes,
                $instantiated,
                $instantiatedWithDescendants
            );
        }

        foreach ($classNodes as $classNode) {
            $classNameKey = strtolower($classNode->className);

            // Only a concrete class can be instantiated: `new self()` in an
            // abstract class, or `new static()` reaching an abstract class,
            // can never succeed and so is not a usage.
            $isInstantiated = $classNode->isClass() && ! $classNode->isAbstract && (
                isset($instantiated[$classNameKey])
                || $this->isSelfOrDescendantOfAny($classNode, $classNameKey, $instantiatedWithDescendants)
            );

            if ($markExtended && isset($extended[$classNameKey])) {
                $classNode->setExtended(true);
            }

            if ($markExtended && $isInstantiated) {
                $classNode->setInstantiated(true);
            }

            if ($markImplemented && isset($implemented[$classNameKey])) {
                $classNode->setImplemented(true);
            }

            // An instantiation is also a reference, so reuse its lookup here.
            if ($isInstantiated || isset($used[$classNameKey])) {
                $classNode->setReferenced(true);
            }
        }
    }

    /**
     * Resolve each node's fallback markers, its unqualified calls in a
     * namespace to a function not declared in the same file: PHP calls the
     * namespaced function when it is declared and the global one otherwise. A
     * conditionally declared namespaced function may not exist when the call
     * runs, so it keeps both.
     *
     * @param list<list<ClassNode>|list<FunctionNode>|list<AnonymousFunctionNode>|list<AnonymousClassNode>> $nodeGroups
     * @param list<FunctionNode> $functionNodes
     */
    private function resolveFunctionFallbackCalls(array $nodeGroups, array $functionNodes): void
    {
        // Namespaced function name => whether it is declared unconditionally.
        $declared = [];

        foreach ($functionNodes as $functionNode) {
            if (str_contains($functionNode->functionName, '\\')) {
                $functionNameKey            = strtolower($functionNode->functionName);
                $declared[$functionNameKey] = ($declared[$functionNameKey] ?? false) || ! $functionNode->isConditional;
            }
        }

        // The same marker appears in many nodes, including closures and
        // their enclosing scopes. Share its resolution for this run only.
        $resolvedCalls = [];

        foreach ($nodeGroups as $nodeGroup) {
            foreach ($nodeGroup as $node) {
                if ($node->functionCalls === []) {
                    continue;
                }

                $functionCalls = $this->resolveNodeFunctionCalls($node->functionCalls, $declared, $resolvedCalls);

                if ($functionCalls !== null) {
                    $node->setFunctionCalls($functionCalls);
                }
            }
        }
    }

    /**
     * @param string[] $functionCalls
     * @param array<string, bool> $declared
     * @param array<string, list<string>> $resolvedCalls
     * @return list<string>|null Null when no call needs resolving.
     */
    private function resolveNodeFunctionCalls(array $functionCalls, array $declared, array &$resolvedCalls): ?array
    {
        $calls         = [];
        $hasFallback   = false;
        $hasSingleCall = count($functionCalls) === 1;

        foreach ($functionCalls as $functionCall) {
            if (! isset($resolvedCalls[$functionCall])) {
                $namespacedName = AnalysisNodeCollector::parseFunctionFallbackMarker($functionCall);

                if ($namespacedName === null) {
                    $calls[$functionCall] = true;

                    continue;
                }

                $isUnconditional              = $declared[strtolower($namespacedName)] ?? null;
                $resolvedCalls[$functionCall] = [];

                if ($isUnconditional !== null) {
                    $resolvedCalls[$functionCall][] = $namespacedName;
                }

                if ($isUnconditional !== true) {
                    $resolvedCalls[$functionCall][] = substr((string) strrchr($namespacedName, '\\'), 1);
                }
            }

            // Single-call scopes can share the resolved list directly.
            if ($hasSingleCall) {
                return $resolvedCalls[$functionCall];
            }

            $hasFallback = true;

            foreach ($resolvedCalls[$functionCall] as $resolvedCall) {
                $calls[$resolvedCall] = true;
            }
        }

        return $hasFallback ? array_keys($calls) : null;
    }

    /**
     * Flag each named function referenced from another scanned scope: a call
     * (including a first-class callable) or a function-name string such as a
     * callable 'App\helper'. A function calling itself is not a usage.
     *
     * Node calls are already resolved by resolveFunctionFallbackCalls(). A
     * fallback marker in the file references stands for an unqualified call
     * in a namespace: it uses the namespaced function and, unless that is
     * declared unconditionally, the global one too, never a same-named
     * function elsewhere.
     *
     * Calls made in closures are already merged into their enclosing
     * function-like or class-like, so only top-level closures are read.
     *
     * @param list<ClassNode> $classNodes
     */
    private function markFunctionUsage(array $classNodes, ExtractionResult $extractionResult): void
    {
        if ($extractionResult->functionNodes === []) {
            return;
        }

        $used = [];

        foreach ([$classNodes, $extractionResult->anonymousClassNodes] as $classLikeNodes) {
            foreach ($classLikeNodes as $classLikeNode) {
                foreach ($classLikeNode->functionCalls as $functionCall) {
                    $used[$functionCall] = true;
                }
            }
        }

        foreach ($extractionResult->anonymousFunctionNodes as $anonymousFunctionNode) {
            if ($anonymousFunctionNode->enclosingClassName !== null) {
                continue;
            }

            if ($anonymousFunctionNode->enclosingFunctionName !== null) {
                continue;
            }

            foreach ($anonymousFunctionNode->functionCalls as $functionCall) {
                $used[$functionCall] = true;
            }
        }

        $declared = [];

        foreach ($extractionResult->functionNodes as $functionNode) {
            if (! $functionNode->isConditional) {
                $declared[strtolower($functionNode->functionName)] = true;
            }

            foreach ($functionNode->functionCalls as $functionCall) {
                if (strcasecmp($functionCall, $functionNode->functionName) !== 0) {
                    $used[$functionCall] = true;
                }
            }
        }

        // Deduplicate call spellings across scopes before normalizing their case.
        $used = array_change_key_case($used);

        $seenReferences = [];

        foreach ($extractionResult->fileReferences as $references) {
            foreach ($references as $reference) {
                // Files share most of their references, so each one is only
                // resolved once per run.
                if (isset($seenReferences[$reference])) {
                    continue;
                }

                $seenReferences[$reference] = true;
                $referenceKey               = strtolower($reference);
                $functionReference          = AnalysisNodeCollector::parseFunctionReference($referenceKey);

                if ($functionReference !== null) {
                    $used[$functionReference] = true;

                    continue;
                }

                $namespacedName = AnalysisNodeCollector::parseFunctionFallbackMarker($referenceKey);

                // Plain names are class references. Callable-name strings
                // also carry a function marker, collected separately.
                if ($namespacedName === null) {
                    continue;
                }

                $used[$namespacedName] = true;

                if (! isset($declared[$namespacedName])) {
                    $used[substr((string) strrchr($namespacedName, '\\'), 1)] = true;
                }
            }
        }

        foreach ($extractionResult->functionNodes as $functionNode) {
            if (isset($used[strtolower($functionNode->functionName)])) {
                $functionNode->setReferenced(true);
            }
        }
    }

    /**
     * Whether `new static()` in any of the given classes can bind to this
     * one: the class itself or any descendant.
     *
     * @param array<string, true> $classNames Lowercased class names
     */
    private function isSelfOrDescendantOfAny(ClassNode $classNode, string $classNameKey, array $classNames): bool
    {
        if ($classNames === []) {
            return false;
        }

        if (isset($classNames[$classNameKey])) {
            return true;
        }

        foreach ($classNode->parentClasses as $parentClass) {
            if (isset($classNames[strtolower($parentClass)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve `new self()`, `new static()`, and `new parent()` markers, which
     * follow PHP's binding of each keyword: `self` is the class declaring or
     * composing the method, `static` additionally covers its descendants, and
     * `parent` is the parent of the declaring or composing class. Inside a
     * trait, the composing classes are every class using the trait, directly
     * or through another trait that uses it; the trait itself is never
     * instantiated.
     *
     * @param array<string, array{0: 'self'|'static'|'parent', 1: string}> $deferredMarkers
     * @param list<ClassNode>          $classNodes
     * @param list<AnonymousClassNode> $anonymousClassNodes
     * @param array<string, true>      $instantiated                Lowercased class names
     * @param array<string, true>      $instantiatedWithDescendants Lowercased class names
     */
    private function resolveDeferredInstantiations(
        array $deferredMarkers,
        array $classNodes,
        array $anonymousClassNodes,
        array &$instantiated,
        array &$instantiatedWithDescendants,
    ): void {
        $traitNames   = [];
        $usersByTrait = [];

        foreach ($classNodes as $classNode) {
            if ($classNode->isTrait) {
                $traitNames[strtolower($classNode->className)] = true;
            }

            foreach ($classNode->traits as $trait) {
                $usersByTrait[strtolower($trait)][] = $classNode;
            }
        }

        foreach ($anonymousClassNodes as $anonymousClassNode) {
            foreach ($anonymousClassNode->traits as $trait) {
                $usersByTrait[strtolower($trait)][] = $anonymousClassNode;
            }
        }

        foreach ($deferredMarkers as [$keyword, $classLikeName]) {
            $classLikeKey = strtolower($classLikeName);

            // Only `static` defers in a class: `self` and `parent` resolve
            // to plain class names at collection time.
            if (! isset($traitNames[$classLikeKey])) {
                $instantiatedWithDescendants[$classLikeKey] = true;

                continue;
            }

            $visitedTraits    = [];
            $composingClasses = [];
            $this->collectTraitUsers($classLikeName, $usersByTrait, $visitedTraits, $composingClasses);

            foreach ($composingClasses as $composingClass) {
                // The class the keyword binds to in this composing class.
                if ($keyword === 'parent') {
                    $boundClassName = $composingClass->extends;
                } else {
                    // An anonymous class has no name that could be instantiated.
                    $boundClassName = $composingClass instanceof ClassNode ? $composingClass->className : null;
                }

                if ($boundClassName === null) {
                    continue;
                }

                if ($keyword === 'static') {
                    $instantiatedWithDescendants[strtolower($boundClassName)] = true;
                } else {
                    $instantiated[strtolower($boundClassName)] = true;
                }
            }
        }
    }

    /**
     * Collect the non-trait class-likes using a trait, directly or through
     * another trait that uses it.
     *
     * @param array<string, list<ClassNode|AnonymousClassNode>> $usersByTrait
     * @param array<string, true>                               $visitedTraits
     * @param list<ClassNode|AnonymousClassNode>                $users
     */
    private function collectTraitUsers(
        string $traitName,
        array $usersByTrait,
        array &$visitedTraits,
        array &$users,
    ): void {
        $traitKey = strtolower($traitName);

        if (isset($visitedTraits[$traitKey])) {
            return;
        }

        $visitedTraits[$traitKey] = true;

        foreach ($usersByTrait[$traitKey] ?? [] as $user) {
            if ($user instanceof ClassNode && $user->isTrait) {
                $this->collectTraitUsers($user->className, $usersByTrait, $visitedTraits, $users);

                continue;
            }

            $users[] = $user;
        }
    }

    /**
     * Put each node a layer matcher matches in that matcher's layer, ahead of
     * the path-based and pattern-based layers it was collected with: the first
     * matched layer, in registration order, becomes the primary layer.
     *
     * @param LayerMatcherNodeGroups $nodeGroups
     * @param array<string, LayerMatcher> $layerMatchers
     */
    private function applyLayerMatchers(array $nodeGroups, array $layerMatchers): void
    {
        foreach ($nodeGroups as [$nodes, $matcherInterface]) {
            $supportedMatchers = $this->matchersForNodeKind($layerMatchers, $matcherInterface);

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
     * @param array<string, list<LayerMatcher>> $layerExcludeMatchers
     * @param array<string, list<LayerMatcher>> $layerPatternExcludeMatchers
     * @param array<string, string|list<string>> $layers
     * @param array<string, array<string, mixed>> $layerPatterns
     * @phpstan-param array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }> $layerPatterns
     * @param array<string, list<string>> $layerExcludePaths
     * @return array<string, list<string>> lowercase class name → pattern-based layers it was excluded from
     */
    private function applyLayerExcludeMatchers(
        array $nodeGroups,
        array $layerExcludeMatchers,
        array $layerPatternExcludeMatchers,
        array $layers,
        array $layerPatterns,
        array $layerExcludePaths,
    ): array {
        $layerResolvers        = [];
        $excludedPatternLayers = [];

        foreach ($nodeGroups as [$nodes, $matcherInterface]) {
            $pathMatchers    = $this->excludeMatchersForNodeKind($layerExcludeMatchers, $matcherInterface);
            $patternMatchers = $this->excludeMatchersForNodeKind($layerPatternExcludeMatchers, $matcherInterface);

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
                    array_diff_key($layers, array_flip($excludedPaths)),
                    $this->basePath,
                    array_diff_key($layerPatterns, array_flip($excludedPatterns)),
                    $layerExcludePaths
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

    /**
     * @param list<ClassNode>          $classNodes
     * @param list<AnonymousClassNode> $anonymousClassNodes
     */
    private function resolveRecursiveParents(array $classNodes, array $anonymousClassNodes): void
    {
        $parentClassMap     = [];
        $parentInterfaceMap = [];
        $parentsCache       = [];

        foreach ($classNodes as $classNode) {
            $classNameKey                      = strtolower($classNode->className);
            $parentClassMap[$classNameKey]     = $classNode->extends !== null
                ? [$classNode->extends]
                : [];
            $parentInterfaceMap[$classNameKey] = $classNode->interfaceExtends !== []
                ? array_values(array_unique([...$classNode->implements, ...$classNode->interfaceExtends]))
                : array_values($classNode->implements);
        }

        foreach ($classNodes as $classNode) {
            $classNameKey = strtolower($classNode->className);

            if (
                $parentClassMap[$classNameKey] === []
                && $parentInterfaceMap[$classNameKey] === []
            ) {
                continue;
            }

            // Only recursive lookups need memoizing: retaining a cache entry
            // for every leaf duplicates results that no descendant will read.
            $cycleDetected = false;
            $seen          = [$classNameKey => true];
            $result        = $parentsCache[$classNameKey] ?? $this->collectRecursiveParents(
                $parentClassMap[$classNameKey],
                $parentInterfaceMap[$classNameKey],
                $parentClassMap,
                $parentInterfaceMap,
                $parentsCache,
                $seen,
                $cycleDetected
            );

            $classNode->setRecursiveParents($result['classes'], $result['interfaces']);
        }

        // An anonymous class is never a parent, so it is absent from the maps and
        // starts the DFS from its own `extends`/`implements` clauses instead.
        foreach ($anonymousClassNodes as $anonymousClassNode) {
            if ($anonymousClassNode->extends === null && $anonymousClassNode->implements === []) {
                continue;
            }

            $cycleDetected = false;
            $seen          = [];
            $result        = $this->collectRecursiveParents(
                $anonymousClassNode->extends !== null ? [$anonymousClassNode->extends] : [],
                $anonymousClassNode->implements,
                $parentClassMap,
                $parentInterfaceMap,
                $parentsCache,
                $seen,
                $cycleDetected
            );

            $anonymousClassNode->setRecursiveParents($result['classes'], $result['interfaces']);
        }
    }

    /**
     * Cached, name-keyed entry point to the parent-chain DFS for a scanned class-like.
     *
     * @param array<string, list<string>>                                        $parentClassMap
     * @param array<string, list<string>>                                        $parentInterfaceMap
     * @param array<string, array{classes: list<string>, interfaces: list<string>}> $cache
     * @param array<string, true>                                                $seen
     * @return array{classes: list<string>, interfaces: list<string>}
     */
    private function recursiveParents(
        string $classNameKey,
        array $parentClassMap,
        array $parentInterfaceMap,
        array &$cache,
        array &$seen,
        bool &$cycleDetected
    ): array {
        if (isset($cache[$classNameKey])) {
            return $cache[$classNameKey];
        }

        $hasCycle = false;
        $result   = $this->collectRecursiveParents(
            $parentClassMap[$classNameKey] ?? [],
            $parentInterfaceMap[$classNameKey] ?? [],
            $parentClassMap,
            $parentInterfaceMap,
            $cache,
            $seen,
            $hasCycle
        );

        if (! $hasCycle) {
            $cache[$classNameKey] = $result;
        }

        $cycleDetected = $hasCycle;

        return $result;
    }

    /**
     * Single DFS that collects both ancestor classes and transitively implemented/extended
     * interfaces in one pass, avoiding the double traversal of the parent-class chain that
     * the previous two-method approach required. Seeded with a node's direct parents so an
     * anonymous class, which has no name to look up in the maps, resolves its chain the
     * same way a named class does.
     *
     * @param string[]                                                           $parentClasses
     * @param string[]                                                           $parentInterfaces
     * @param array<string, list<string>>                                        $parentClassMap
     * @param array<string, list<string>>                                        $parentInterfaceMap
     * @param array<string, array{classes: list<string>, interfaces: list<string>}> $cache
     * @param array<string, true>                                                $seen
     * @return array{classes: list<string>, interfaces: list<string>}
     */
    private function collectRecursiveParents(
        array $parentClasses,
        array $parentInterfaces,
        array $parentClassMap,
        array $parentInterfaceMap,
        array &$cache,
        array &$seen,
        bool &$hasCycle
    ): array {
        $classesSet    = [];
        $interfacesSet = [];

        foreach ($parentClasses as $parentClass) {
            $parentClassKey = strtolower($parentClass);

            if (isset($seen[$parentClassKey])) {
                $hasCycle = true;
                continue;
            }

            $childHasCycle            = false;
            $classesSet[$parentClass] = true;
            $seen[$parentClassKey]    = true;
            $result                   = $this->recursiveParents(
                $parentClassKey,
                $parentClassMap,
                $parentInterfaceMap,
                $cache,
                $seen,
                $childHasCycle
            );
            unset($seen[$parentClassKey]);

            foreach ($result['classes'] as $ancestor) {
                $classesSet[$ancestor] = true;
            }

            foreach ($result['interfaces'] as $iface) {
                $interfacesSet[$iface] = true;
            }

            $hasCycle = $hasCycle || $childHasCycle;
        }

        foreach ($parentInterfaces as $parentInterface) {
            $parentInterfaceKey = strtolower($parentInterface);

            if (isset($seen[$parentInterfaceKey])) {
                $hasCycle = true;
                continue;
            }

            $childHasCycle                   = false;
            $interfacesSet[$parentInterface] = true;
            $seen[$parentInterfaceKey]       = true;
            $result                          = $this->recursiveParents(
                $parentInterfaceKey,
                $parentClassMap,
                $parentInterfaceMap,
                $cache,
                $seen,
                $childHasCycle
            );
            unset($seen[$parentInterfaceKey]);

            foreach ($result['interfaces'] as $ancestor) {
                $interfacesSet[$ancestor] = true;
            }

            $hasCycle = $hasCycle || $childHasCycle;
        }

        return [
            'classes'    => array_keys($classesSet),
            'interfaces' => array_keys($interfacesSet),
        ];
    }

    /**
     * @param list<string> $files
     * @param array<string, string|list<string>> $layers
     * @param array<string, array<string, mixed>> $layerPatterns
     * @phpstan-param array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }> $layerPatterns
     * @param array<string, list<string>> $layerExcludePaths
     */
    private function collectAnalysisNodes(
        array $files,
        ?ProgressHandlerInterface $progressHandler,
        array $layers,
        array $layerPatterns,
        ChainLayerResolver $chainLayerResolver,
        AnalyserOptions $options,
        bool $withFileAnalysis,
        array $layerExcludePaths,
        bool $withSignatures,
        bool $withFileReferences,
        bool $withDocblockDependencies,
        int $anonymousNodeFlags,
    ): ExtractionResult {
        // Each extractor hydrates its files' node-cache payloads itself, so in
        // parallel mode that work is split across the workers instead of being
        // done serially here before any worker starts.
        if ($options->isParallel()) {
            $extractionResult = (new ParallelAnalysisNodeExtractor(
                $this->basePath,
                $layers,
                $layerPatterns,
                $options->workerCount,
                $this->analysisResultCache?->getCacheDirectory(),
                $this->analysisResultCache,
                $this->analysisNodeCacheNamespace,
                $layerExcludePaths,
            ))->extract(
                $files,
                $progressHandler,
                $withFileAnalysis,
                $withSignatures,
                $withFileReferences,
                $withDocblockDependencies,
                $anonymousNodeFlags,
            );
        } else {
            $extractionResult = (new AnalysisNodeExtractor(
                $chainLayerResolver,
                analysisResultCache: $this->analysisResultCache,
                analysisNodeCacheNamespace: $this->analysisNodeCacheNamespace,
            ))->extract(
                $files,
                $progressHandler,
                $withFileAnalysis,
                $withSignatures,
                $withFileReferences,
                $withDocblockDependencies,
            );
        }

        $progressHandler?->finish();

        return $extractionResult;
    }

    /**
     * @param list<RuleViolation> $violations
     * @param list<string> $skipPaths
     * @return list<RuleViolation>
     */
    private function withoutSkippedProjectViolations(array $violations, array $skipPaths): array
    {
        if ($violations === [] || $skipPaths === []) {
            return $violations;
        }

        $skipPathMatcher = SkipPathMatcher::compile($this->basePath, $skipPaths);

        return array_values(array_filter(
            $violations,
            static fn(RuleViolation $ruleViolation): bool => $ruleViolation->file === ''
                || ! $skipPathMatcher->isSkipped($ruleViolation->file),
        ));
    }

    /**
     * @param list<string> $scanPaths
     * @param array<string, string|list<string>>|null $layers
     * @return list<string>
     */
    public function filesForAnalysis(Architecture $architecture, array $scanPaths = [], ?array $layers = null): array
    {
        $layers        ??= $this->resolveLayers($architecture);
        $files           = [];
        $skipPathMatcher = SkipPathMatcher::compile($this->basePath, $architecture->getSkipPaths());

        // Explicit scan paths count only what they name; composer.json rules
        // are still evaluated, and fixed, without their files being listed.
        $composerFiles = $scanPaths === [] ? $this->composerFilesForAnalysis($architecture) : [];
        $scanPaths     = $this->scanPaths($layers, $scanPaths);

        foreach (array_unique($scanPaths) as $layerPath) {
            $fullPath = Path::normalise(
                Path::resolve($layerPath, $this->basePath),
                canonicalise: true
            );

            if ($skipPathMatcher->isSkipped($fullPath)) {
                continue;
            }

            if (is_file($fullPath)) {
                if (Path::isAnalysableFile($fullPath, $this->basePath)) {
                    $files[] = $fullPath;
                }

                continue;
            }

            if (! is_dir($fullPath)) {
                continue;
            }

            foreach ($this->phpFileCollector->collect($fullPath, $skipPathMatcher) as $file) {
                $files[] = $file;
            }
        }

        foreach ($composerFiles as $composerFile) {
            $files[] = $composerFile;
        }

        return array_values(array_unique($files));
    }

    /**
     * The composer.json files the active composer.json rules evaluate: the
     * project one and any nested one a rule resolves from its source paths.
     * Each file is listed once, unless every rule reading it skips it.
     *
     * @return list<string>
     */
    private function composerFilesForAnalysis(Architecture $architecture): array
    {
        $skippedRuleKeys = array_fill_keys($architecture->getSkippedRuleKeys(), true);
        $globalSkipPaths = $architecture->getSkipPaths();
        $ruleSkipPaths   = $architecture->getRuleSkipPaths();
        $composerFiles   = [];

        foreach ($architecture->getRules() as $key => $rule) {
            if (array_key_exists($key, $skippedRuleKeys)) {
                continue;
            }

            if (! $rule instanceof ComposerJsonRuleInterface) {
                continue;
            }

            $basePaths       = $rule instanceof ComposerBasePathsAwareRuleInterface
                ? $rule->composerBasePaths($this->basePath)
                : [$this->basePath];
            $skipPathMatcher = SkipPathMatcher::compile(
                $this->basePath,
                $this->mergedSkipPaths($globalSkipPaths, $ruleSkipPaths[$key] ?? [])
            );

            foreach ($basePaths as $basePath) {
                $composerFile = Path::normalise(Path::resolve('composer.json', $basePath), canonicalise: true);

                if (isset($composerFiles[$composerFile])) {
                    continue;
                }

                if ($skipPathMatcher->isSkipped($composerFile)) {
                    continue;
                }

                if (is_file($composerFile)) {
                    $composerFiles[$composerFile] = $composerFile;
                }
            }
        }

        return array_values($composerFiles);
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function resolveLayers(Architecture $architecture): array
    {
        $layers           = $architecture->getLayers();
        $sourceArrayPaths = $layers['Source[]'] ?? null;

        if ($this->isSourceSynthesised($architecture)) {
            $layers['Source'] = (new Psr4PathResolver())->paths($this->basePath);
        }

        $sourcePaths = $layers['Source'] ?? [];

        if ($sourceArrayPaths === [] && $sourcePaths !== []) {
            $layers['Source[]'] = $sourcePaths;
        }

        return $layers;
    }

    /**
     * @param array<string, string|list<string>> $layers
     * @param list<string> $scanPaths
     * @return list<string>
     */
    private function scanPaths(array $layers, array $scanPaths): array
    {
        if ($scanPaths !== []) {
            return $scanPaths;
        }

        $paths = [];

        foreach ($layers as $layer) {
            foreach ((array) $layer as $layerPath) {
                $paths[] = $layerPath;
            }
        }

        return $paths;
    }
}
