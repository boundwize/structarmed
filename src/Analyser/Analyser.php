<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\Capture\FileAnalysisProvider;
use Boundwize\StructArmed\Analyser\Dependency\CircularDependencyDetector;
use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\Extract\ExtractionResult;
use Boundwize\StructArmed\Analyser\Parallel\ParallelAnalysisNodeExtractor;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\File\PhpFileCollector;
use Boundwize\StructArmed\File\SkipPathMatcher;
use Boundwize\StructArmed\LayerResolver\ChainLayerResolver;
use Boundwize\StructArmed\LayerResolver\MatcherLayerResolver;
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
use Boundwize\StructArmed\Util\SourceLayerName;

use function array_change_key_case;
use function array_combine;
use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_push;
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
use function spl_object_id;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strpos;
use function strrchr;
use function strtolower;
use function substr;

/**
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

        $analyserOptions  ??= AnalyserOptions::parallel();
        $isParallel         = $analyserOptions->isParallel();
        $anonymousNodeFlags = 0;

        // Anonymous nodes are read only by their own rules, the usage passes
        // and layer matchers. Without those, parallel workers leave them out
        // of their results. Function usage and layer matchers read both kinds.
        if ($isParallel) {
            $readsAnonymousNodes = $hasUsedFunctionAwareRule || $hasLayerMatchers;

            if ($readsAnonymousNodes || $anonymousClassNodeRules !== [] || $hasClassLikeUsageRule) {
                $anonymousNodeFlags |= ParallelAnalysisNodeExtractor::WITH_ANONYMOUS_CLASSES;
            }

            if ($readsAnonymousNodes || $anonymousFunctionNodeRules !== []) {
                $anonymousNodeFlags |= ParallelAnalysisNodeExtractor::WITH_ANONYMOUS_FUNCTIONS;
            }
        }

        $hasLayerPatterns = $layerPatterns !== [];

        // Sequential extraction already holds the normalised layer config in
        // $chainLayerResolver; release the raw resolved map unless matchers need it.
        if (! $isParallel && ! $hasLayerMatchers) {
            $layers = [];
        }

        $extractionResult = $this->collectAnalysisNodes(
            $files,
            $progressHandler,
            $layers,
            $layerPatterns,
            $chainLayerResolver,
            $analyserOptions,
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
                $extractionResult->references,
                $extractionResult->instantiations,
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
            $excludedPatternLayers = (new MatcherLayerResolver(
                $layers,
                $this->basePath,
                $layerPatterns,
                $layerExcludePaths,
                $layerMatchers,
                $layerExcludeMatchers,
                $layerPatternExcludeMatchers,
            ))->resolve(
                $classNodes,
                $extractionResult->functionNodes,
                $extractionResult->anonymousClassNodes,
                $extractionResult->anonymousFunctionNodes,
            );
        }

        // Node rules may query resolved function calls. The circular
        // dependency check reads those of the class and named function nodes.
        $fallbackOnlyCalls = [];

        if ($nodeRules !== []) {
            $fallbackOnlyCalls = $this->resolveFunctionFallbackCalls(
                [
                    $classNodes,
                    $extractionResult->functionNodes,
                    $extractionResult->anonymousFunctionNodes,
                    $extractionResult->anonymousClassNodes,
                ],
                $extractionResult->functionNodes,
                $architecture->isForbidCircularDependencies(),
            );
        } elseif ($architecture->isForbidCircularDependencies() && $extractionResult->functionNodes !== []) {
            $fallbackOnlyCalls = $this->resolveFunctionFallbackCalls(
                [$classNodes, $extractionResult->functionNodes],
                $extractionResult->functionNodes,
                true,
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

        $functionNodes = $extractionResult->functionNodes;

        // Class rules first, so their violations stay ahead of the others.
        $nodeRuleGroups = [
            [$classNodes, $classNodeRules],
            [$functionNodes, $functionNodeRules],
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

        $functionViolationSkipMaps = [];

        foreach ($architecture->getFunctionViolationSkips() as $skipFunctionName => $skippedDependencies) {
            $functionViolationSkipMaps[$skipFunctionName] = array_fill_keys($skippedDependencies, true);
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

        // Scanned class names that some class or named function uses as a
        // function or constant.
        $nonClassLayeredClassNames = [];

        foreach ($hasRuleset ? $classNodes : [] as $classNode) {
            foreach ($classNode->nonClassDependencies as $nonClassDependency) {
                if (isset($classPrimaryLayerMap[$nonClassDependency])) {
                    $nonClassLayeredClassNames[$nonClassDependency] = $nonClassDependency;
                }
            }
        }

        foreach ($hasRuleset ? $functionNodes : [] as $functionNode) {
            foreach ($functionNode->dependencies as $dependency) {
                if (
                    isset($classPrimaryLayerMap[$dependency])
                    && ! in_array($dependency, $functionNode->classDependencies, true)
                ) {
                    $nonClassLayeredClassNames[$dependency] = $dependency;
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

        // Class nodes, function-likes and anonymous classes go through one
        // evaluation: a rule only sees the node kind whose interface it
        // implements, so each node collection is paired with the rules grouped
        // for its kind above. Anonymous functions and classes take no part in
        // the declarative ruleset below on their own.
        try {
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

        // Anonymous function and class nodes are referenced only from here;
        // the ruleset checks below read class and named function nodes alone.
        unset($nodeRuleGroups);

        // Named functions are checked after the class nodes, by their own
        // dependencies alone: they take no part in the class hierarchy.
        // Appended in place, as nothing below reads the class nodes alone.
        $rulesetNodes = $hasRuleset ? $classNodes : [];

        unset($classNodes);

        if ($hasRuleset) {
            array_push($rulesetNodes, ...$functionNodes);
        }

        unset($functionNodes);

        $fallbackLayers = null;

        // Declarative ruleset dependency checks, per class and function node.
        foreach ($rulesetNodes as $rulesetNode) {
            if ($rulesetNode->layer === null) {
                continue;
            }

            if ($globalSkipPathMatcher->isSkipped($rulesetNode->file)) {
                continue;
            }

            if ($rulesetSkipPaths !== [] && $rulesetSkipPathMatcher->isSkipped($rulesetNode->file)) {
                continue;
            }

            $allowedLayerMap = $rulesetAllowedLayerMaps[$rulesetNode->layer] ?? null;

            if ($allowedLayerMap === null) {
                // Layer not listed in ruleset — no restriction.
                continue;
            }

            if ($rulesetNode instanceof ClassNode) {
                $nodeName           = $rulesetNode->className;
                $skippedDepsForNode = $classViolationSkipMaps[$nodeName] ?? [];
                $dependencies       = $this->dependenciesForClass(
                    $nodeName,
                    $dependencyMap,
                    $inheritanceDependencyMap,
                    $resolvedInheritedDependencies
                );
            } else {
                $nodeName           = $rulesetNode->functionName;
                $skippedDepsForNode = $functionViolationSkipMaps[$nodeName] ?? [];
                $dependencies       = $rulesetNode->dependencies;
            }

            // Nearly every dependency is a memoised one, so the node's layer
            // is looked up once here rather than per dependency.
            $allowedDependencies[$rulesetNode->layer] ??= [];
            $allowedLayerDependencies                   = &$allowedDependencies[$rulesetNode->layer];

            foreach ($dependencies as $dependency) {
                if (isset($allowedLayerDependencies[$dependency]) || isset($skippedDepsForNode[$dependency])) {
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

                    // A function takes no part in the class hierarchy, so
                    // its own record of the name decides.
                    $isNonClassDependency = $rulesetNode instanceof FunctionNode
                        ? ! in_array($dependency, $rulesetNode->classDependencies, true)
                        : $this->isNonClassDependency($dependency, $nodeName, $classDependencyMaps);

                    if (! $isNonClassDependency) {
                        $scannedName = $declaredName;

                        // A skip names the class as declared, whatever the
                        // letter case of the reference.
                        if (isset($skippedDepsForNode[$scannedName])) {
                            continue;
                        }

                        $primaryLayer = $classPrimaryLayerMap[$declaredName];
                    }
                }

                // Same primary layer is always allowed. This check is not redundant
                // with the loop below: for a dep whose primary layer is a PSR-4
                // catch-all, $depLayers is re-resolved without its file path and
                // therefore need not contain the primary layer.
                if ($primaryLayer === $rulesetNode->layer) {
                    if ($isMemoised) {
                        $allowedLayerDependencies[$dependency] = true;
                    }

                    continue;
                }

                if ($primaryLayer !== null && ! array_key_exists($primaryLayer, $scanScopeLayerMap)) {
                    // Scanned dep in a specific layer (not a PSR4 catch-all): keep every
                    // layer collected at scan time, including path-based ones.
                    $depLayers = $classLayerMap[$scannedName] ?? [$primaryLayer];
                } elseif (! $hasLayerPatterns) {
                    // With path layers alone, the result without a file is the same for every name.
                    $fallbackLayers ??= $chainLayerResolver->resolveAll('', '');
                    $depLayers        = $fallbackLayers;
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
                        && ! ($rulesetNode instanceof FunctionNode
                            ? ! in_array($dependency, $rulesetNode->classDependencies, true)
                            : $this->isNonClassDependency($dependency, $nodeName, $classDependencyMaps))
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
                    if ($rulesetNode->layer === $depLayer || isset($allowedLayerMap[$depLayer])) {
                        $isAllowed = true;
                        break;
                    }
                }

                if ($isAllowed) {
                    if ($isMemoised) {
                        $allowedLayerDependencies[$dependency] = true;
                    }

                    continue;
                }

                $violatingLayer = $primaryLayer ?? $depLayers[0];

                $rulesetViolationCollection->add(new RuleViolation(
                    message:      sprintf(
                        '%s [%s] in layer [%s] must not depend on [%s] which belongs to layer [%s]',
                        $rulesetNode instanceof FunctionNode ? 'Function' : $rulesetNode->getType(),
                        $rulesetNode instanceof FunctionNode ? $nodeName . '()' : $nodeName,
                        $rulesetNode->layer,
                        $dependency,
                        $violatingLayer
                    ),
                    file:         $rulesetNode->file,
                    line:         $rulesetNode->line,
                    className:    $nodeName,
                    layer:        $rulesetNode->layer,
                    ruleKey:      'ruleset.' . $rulesetNode->layer,
                    functionName: $rulesetNode instanceof FunctionNode ? $nodeName : null,
                ));
            }
        }

        $circularViolationCollection = new RuleViolationCollection();

        // The check extends the ruleset, so it only runs when one is defined;
        // ConfigLoader rejects a config file that forbids circles without one.
        if ($hasRuleset && $architecture->isForbidCircularDependencies()) {
            $circularDependencyDetector = new CircularDependencyDetector(
                $architecture->getAllowedCircularDependencyPairs()
            );

            $this->collectLayerReferences(
                $circularDependencyDetector,
                $rulesetNodes,
                $globalSkipPathMatcher,
                $rulesetSkipPathMatcher,
                $classViolationSkipMaps,
                $functionViolationSkipMaps,
                $classDependencyMaps,
                $nonClassLayeredClassNames,
                $scanScopeLayerMap,
                $resolvedInheritedDependencies,
                $fallbackOnlyCalls,
            );

            foreach ($circularDependencyDetector->violations() as $violation) {
                $circularViolationCollection->add($violation);
            }
        }

        // Extraction order varies with cache state and parallel workers, so sort
        // to keep reports, the violation cache and baselines stable across runs.
        // Each group is sorted on its own to keep ruleset violations after the
        // rule violations, and circular dependency violations last.
        if ($ruleViolationCollection->hasViolations()) {
            $ruleViolationCollection->sort();
        }

        if ($rulesetViolationCollection->hasViolations()) {
            $rulesetViolationCollection->sort();
        }

        if ($circularViolationCollection->hasViolations()) {
            $circularViolationCollection->sort();
        }

        $ruleViolationCollection->merge($rulesetViolationCollection);
        $ruleViolationCollection->merge($circularViolationCollection);

        return $ruleViolationCollection;
    }

    /**
     * Evaluates each class, function-like and anonymous class node collection
     * against the rules grouped for its node kind, in a single evaluation
     * implementation: their rule interfaces share the appliesTo()/evaluate()
     * method names, and a rule only receives the node kind whose interface it
     * implements.
     *
     * @param list<array{0: list<object>, 1: array<string, object>}> $nodeGroups
     * @param array<string, SkipPathMatcher> $ruleSkipMatchers
     * @phpstan-param list<array{
     *     0: list<ClassNode>|list<FunctionNode>|list<AnonymousFunctionNode>|list<AnonymousClassNode>,
     *     1: array<string, RuleInterface|MultipleRuleViolationInterface|FunctionRuleInterface
     *         |AnonymousFunctionRuleInterface|AnonymousClassRuleInterface>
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
     * Evaluates the nodes of one kind against its rules. A rule implementing
     * MultipleRuleViolationInterface reports class nodes through evaluateAll();
     * it may also implement another node kind's interface, whose nodes go
     * through evaluate() like every other rule's.
     *
     * @param list<object> $nodes Nodes of one kind
     * @param array<string, object> $rules Rules grouped for that node kind, by key
     * @param array<string, SkipPathMatcher> $ruleSkipMatchers
     * @phpstan-param list<ClassNode>|list<FunctionNode>|list<AnonymousFunctionNode>|list<AnonymousClassNode> $nodes
     * @phpstan-param array<string, RuleInterface|MultipleRuleViolationInterface|FunctionRuleInterface
     *     |AnonymousFunctionRuleInterface|AnonymousClassRuleInterface> $rules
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

                if ($rule instanceof MultipleRuleViolationInterface && $node instanceof ClassNode) {
                    $violations = $rule->evaluateAll($node);
                } else {
                    // Rules are grouped per node kind by the caller, so a
                    // multi-violation rule only gets here with another node
                    // kind whose interface it also implements.
                    // phpcs:ignore SlevomatCodingStandard.Commenting.InlineDocCommentDeclaration.MissingVariable
                    /**
                     * @var RuleInterface|FunctionRuleInterface|AnonymousFunctionRuleInterface
                     *     |AnonymousClassRuleInterface $rule
                     */
                    $violation  = $rule->evaluate($node);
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
     * Passes each distinct class or named function → dependency reference
     * between two layers to the detector, from the dependencies the ruleset
     * checks read, inherited ones included. The dependency is a scanned
     * class-like, or a scanned named function the class or function calls:
     * calls are read from the resolved function calls, as an unqualified call
     * to a function of another file is no recorded dependency.
     *
     * Left out: a reference within a layer or between nodes sharing one, an
     * unscanned dependency, scan-scope layers, a node under a skipped path on
     * either end, a reference from a node under a ruleset skip path, and a
     * reference listed in skipClassViolation() or skipFunctionViolation().
     *
     * @param list<ClassNode|FunctionNode>        $rulesetNodes
     * @param array<string, array<string, true>>  $classViolationSkipMaps
     * @param array<string, array<string, true>>  $functionViolationSkipMaps
     * @param ClassDependencyMaps                 $classDependencyMaps
     * @param array<string, string>               $nonClassLayeredClassNames
     * @param array<string, true>                 $scanScopeLayerMap
     * @param array<string, array<string, string>> $resolvedInheritedDependencies
     * @param array<int, array<string, true>>     $fallbackOnlyCalls See resolveFunctionFallbackCalls()
     */
    private function collectLayerReferences(
        CircularDependencyDetector $circularDependencyDetector,
        array $rulesetNodes,
        SkipPathMatcher $globalSkipPathMatcher,
        SkipPathMatcher $rulesetSkipPathMatcher,
        array $classViolationSkipMaps,
        array $functionViolationSkipMaps,
        array $classDependencyMaps,
        array $nonClassLayeredClassNames,
        array $scanScopeLayerMap,
        array &$resolvedInheritedDependencies,
        array $fallbackOnlyCalls,
    ): void {
        $classLayerMap        = $classDependencyMaps['classLayerMap'];
        $classPrimaryLayerMap = $classDependencyMaps['classPrimaryLayerMap'];
        $layeredClassNameMap  = $classDependencyMaps['layeredClassNameMap'];

        // Class or function name → its layers without the scan-scope ones,
        // which every node of the scan shares. Only these nodes take part.
        // A function may be named like a class, so each kind has its own map.
        $comparedLayerMaps         = [];
        $functionComparedLayerMaps = [];
        $sourceNodes               = [];

        // Most nodes are in the same few layers, so those share one map.
        $sharedLayerMaps  = [];
        $previousLayers   = null;
        $comparedLayerMap = [];

        // Lowercase function name → the function, as function names are
        // case-insensitive.
        $calledFunctionNodes = [];

        // Lowercase class-like name → the functions it calls, whatever its
        // layer: a class inherits the calls of its parents and traits.
        $classFunctionCallMap = [];

        foreach ($rulesetNodes as $rulesetNode) {
            if ($rulesetNode instanceof ClassNode && $rulesetNode->functionCalls !== []) {
                $classFunctionCallMap[strtolower($rulesetNode->className)] = $this->functionCallsWithoutFallbackOnly(
                    $rulesetNode,
                    $fallbackOnlyCalls
                );
            }

            if ($rulesetNode->layer === null || $globalSkipPathMatcher->isSkipped($rulesetNode->file)) {
                continue;
            }

            // Nodes come file by file, so their layers rarely differ from
            // those of the node before: the map is looked up only when they
            // do. Each layer name follows its own length in the key, so that
            // no two lists of layers share one, whatever the names hold.
            if ($rulesetNode->layers !== $previousLayers) {
                $previousLayers = $rulesetNode->layers;
                $layersKey      = '';

                foreach ($previousLayers as $layer) {
                    $layersKey .= strlen($layer) . ':' . $layer;
                }

                $comparedLayerMap = $sharedLayerMaps[$layersKey] ?? null;

                if ($comparedLayerMap === null) {
                    $comparedLayerMap = [];

                    foreach ($previousLayers as $layer) {
                        if (! isset($scanScopeLayerMap[$layer]) && ! SourceLayerName::matches($layer)) {
                            $comparedLayerMap[$layer] = true;
                        }
                    }

                    $sharedLayerMaps[$layersKey] = $comparedLayerMap;
                }
            }

            if ($rulesetNode instanceof ClassNode) {
                $comparedLayerMaps[$rulesetNode->className] = $comparedLayerMap;
            } elseif (isset($comparedLayerMap[$rulesetNode->layer])) {
                $functionComparedLayerMaps[$rulesetNode->functionName]       = $comparedLayerMap;
                $calledFunctionNodes[strtolower($rulesetNode->functionName)] = $rulesetNode;
            }

            // A node under a ruleset skip path is still a dependency of the
            // others, as in the ruleset checks, but its own references are not read.
            if (
                isset($comparedLayerMap[$rulesetNode->layer])
                && ! $rulesetSkipPathMatcher->isSkipped($rulesetNode->file)
            ) {
                $sourceNodes[] = $rulesetNode;
            }
        }

        foreach ($sourceNodes as $sourceNode) {
            $seen = [];

            if ($sourceNode instanceof ClassNode) {
                $nodeName           = $sourceNode->className;
                $comparedLayerMap   = $comparedLayerMaps[$nodeName];
                $skippedDepsForNode = $classViolationSkipMaps[$nodeName] ?? [];
                $dependencies       = $this->dependenciesForClass(
                    $nodeName,
                    $classDependencyMaps['dependencies'],
                    $classDependencyMaps['inheritanceDependencies'],
                    $resolvedInheritedDependencies
                );
            } else {
                $nodeName           = $sourceNode->functionName;
                $comparedLayerMap   = $functionComparedLayerMaps[$nodeName];
                $skippedDepsForNode = $functionViolationSkipMaps[$nodeName] ?? [];
                $dependencies       = $sourceNode->dependencies;
            }

            // Calls to scanned functions. A name may be that of a class the
            // node uses as well, which the dependencies below tell.
            $functionCalls = match (true) {
                $calledFunctionNodes === []       => [],
                $sourceNode instanceof ClassNode  => $this->functionCallsForClass(
                    $nodeName,
                    $classFunctionCallMap,
                    $classDependencyMaps['inheritanceDependencies']
                ),
                default                           => $this->functionCallsWithoutFallbackOnly(
                    $sourceNode,
                    $fallbackOnlyCalls
                ),
            };

            foreach ($functionCalls as $functionCall) {
                $calledFunctionNode = $calledFunctionNodes[strtolower($functionCall)] ?? null;

                if ($calledFunctionNode === null) {
                    continue;
                }

                $calledFunctionName = $calledFunctionNode->functionName;
                $calledName         = $calledFunctionName . '()';

                if (
                    isset($seen[$calledName])
                    || isset($skippedDepsForNode[$functionCall])
                    || isset($skippedDepsForNode[$calledFunctionName])
                ) {
                    continue;
                }

                $seen[$calledName] = true;

                if (array_intersect_key($comparedLayerMap, $functionComparedLayerMaps[$calledFunctionName]) === []) {
                    $circularDependencyDetector->addReference(
                        $sourceNode,
                        $calledName,
                        (string) $calledFunctionNode->layer
                    );
                }
            }

            foreach ($dependencies as $dependency) {
                if (isset($skippedDepsForNode[$dependency])) {
                    continue;
                }

                // As in the ruleset checks: a name that differs from a scanned
                // class by letter case alone is that class, unless the node
                // only uses it as a function or constant name.
                $scannedName  = $dependency;
                $declaredName = isset($classPrimaryLayerMap[$dependency])
                    ? $nonClassLayeredClassNames[$dependency] ?? null
                    : $layeredClassNameMap[strtolower($dependency)] ?? null;

                if ($declaredName !== null) {
                    $isNonClassDependency = $sourceNode instanceof FunctionNode
                        ? ! in_array($dependency, $sourceNode->classDependencies, true)
                        : $this->isNonClassDependency($dependency, $nodeName, $classDependencyMaps);

                    if ($isNonClassDependency) {
                        continue;
                    }

                    $scannedName = $declaredName;
                }

                // Unscanned, unlayered, under a skipped path, or in a scan-scope layer.
                $dependencyLayer = $classPrimaryLayerMap[$scannedName] ?? null;

                if (
                    $dependencyLayer === null
                    || isset($comparedLayerMap[$dependencyLayer])
                    || isset($seen[$scannedName])
                    || isset($skippedDepsForNode[$scannedName])
                    || ! isset($comparedLayerMaps[$scannedName][$dependencyLayer])
                ) {
                    continue;
                }

                $seen[$scannedName] = true;

                foreach ($classLayerMap[$scannedName] ?? [] as $sharedLayer) {
                    if (isset($comparedLayerMap[$sharedLayer])) {
                        continue 2;
                    }
                }

                $circularDependencyDetector->addReference($sourceNode, $scannedName, $dependencyLayer);
            }
        }
    }

    /**
     * The resolved function calls of the node the circular dependency check
     * reads: all but the namespaced functions it only reaches through a
     * fallback marker.
     *
     * @param array<int, array<string, true>> $fallbackOnlyCalls
     * @return string[]
     */
    private function functionCallsWithoutFallbackOnly(ClassNode|FunctionNode $node, array $fallbackOnlyCalls): array
    {
        $fallbackCalls = $fallbackOnlyCalls[spl_object_id($node)] ?? null;

        if ($fallbackCalls === null) {
            return $node->functionCalls;
        }

        $functionCalls = [];

        foreach ($node->functionCalls as $functionCall) {
            if (! isset($fallbackCalls[strtolower($functionCall)])) {
                $functionCalls[] = $functionCall;
            }
        }

        return $functionCalls;
    }

    /**
     * The functions a class-like calls, with those of the class-likes it
     * inherits from. A function called at several levels is listed for each.
     *
     * @param array<string, string[]>              $classFunctionCallMap     Keyed by lowercase class-like name
     * @param array<string, array<string, string>> $inheritanceDependencyMap Keyed by lowercase class-like name
     * @return string[]
     */
    private function functionCallsForClass(
        string $className,
        array $classFunctionCallMap,
        array $inheritanceDependencyMap
    ): array {
        $classNameKey = strtolower($className);

        if (($inheritanceDependencyMap[$classNameKey] ?? []) === []) {
            return $classFunctionCallMap[$classNameKey] ?? [];
        }

        $functionCalls = [];
        $classNameKeys = [$classNameKey];
        $seen          = [];

        while ($classNameKeys !== []) {
            $classNameKey = array_pop($classNameKeys);

            if (isset($seen[$classNameKey])) {
                continue;
            }

            $seen[$classNameKey] = true;

            array_push($functionCalls, ...$classFunctionCallMap[$classNameKey] ?? []);

            foreach ($inheritanceDependencyMap[$classNameKey] ?? [] as $inheritedKey => $inherited) {
                $classNameKeys[] = $inheritedKey;
            }
        }

        return $functionCalls;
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

            if ($classNode->layer === null) {
                continue;
            }

            $classPrimaryLayerMap[$classNode->className] = $classNode->layer;
            $layeredClassNameMap[$classNameKey]          = $classNode->className;

            // The primary layer suffices unless the class belongs to several layers.
            if (count($classNode->layers) > 1) {
                $classLayerMap[$classNode->className] = $classNode->layers;
            } else {
                // A later declaration of the same class replaces its earlier layers.
                unset($classLayerMap[$classNode->className]);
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
     * @param array<string, array<string, string>> $resolvedInheritedDependencies
     * @return array<array-key, string> Callers only read the values, so merged dependencies keep their keys.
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

        // The collector lists each dependency of a class-like once.
        if ($inherited === []) {
            return $dependencies;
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

            $dependencies[$dependency] ??= $dependency;
            $dependencies               += $resolved;
        }

        return $dependencies;
    }

    /**
     * Returns the dependencies the inheritance target brings in, keyed by
     * themselves so each caller merges them with one array union, and without
     * the target itself: each caller adds the target in the spelling it was
     * written with, so the cached map is shared as is.
     *
     * `$dependencyKey` is the lowercase lookup key of the inheritance target.
     *
     * @param array<string, list<string>>          $dependencyMap            Keyed by lowercase class-like name
     * @param array<string, array<string, string>> $inheritanceDependencyMap Keyed by lowercase class-like name
     * @param array<string, array<string, string>> $resolvedInheritedDependencies
     * @param array<string, true>                  $seen
     * @return array<string, string>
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

            $resolvedDependencies[$inheritedDependency] ??= $inheritedDependency;
            $resolvedDependencies                        += $resolved;

            $hasCycle = $hasCycle || $childHasCycle;
        }

        unset($seen[$dependencyKey]);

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
        // tracked separately.
        // Marker prefixes match AnalysisNodeCollector without autoloading it on cache hits.
        foreach ($extractionResult->references as $reference => $unused) {
            $classReference = match ($reference[0] ?? '') {
                '@'      => substr($reference, 1),
                '!', '?' => null,
                default  => $reference,
            };

            if ($classReference !== null) {
                $used[strtolower($classReference)] = true;
            }
        }

        $instantiated    = [];
        $deferredMarkers = [];

        foreach ($extractionResult->instantiations as $instantiation => $unused) {
            $separatorPosition = strpos($instantiation, '@');
            $keyword           = $separatorPosition === false ? '' : substr($instantiation, 0, $separatorPosition);

            if ($keyword !== 'self' && $keyword !== 'static' && $keyword !== 'parent') {
                $instantiated[strtolower($instantiation)] = true;

                continue;
            }

            $deferredMarkers[$instantiation] = [$keyword, substr($instantiation, $separatorPosition + 1)];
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
     * A marker only reaches the namespaced function where its file is loaded:
     * a test mock App\strlen() takes over the strlen() calls of its namespace
     * in the tests alone. On request, the namespaced functions a class or
     * named function calls in no other way are returned, for the circular
     * dependency check to leave them out. An imported or fully qualified call
     * is meant, and so is a call in the declaring file, which is no fallback
     * marker.
     *
     * @param list<list<ClassNode>|list<FunctionNode>|list<AnonymousFunctionNode>|list<AnonymousClassNode>> $nodeGroups
     * @param list<FunctionNode> $functionNodes
     * @return array<int, array<string, true>> Node object id => lowercase names of those functions
     */
    private function resolveFunctionFallbackCalls(
        array $nodeGroups,
        array $functionNodes,
        bool $collectFallbackOnlyCalls = false
    ): array {
        // Namespaced function name => whether it is declared unconditionally.
        $declared = [];

        foreach ($functionNodes as $functionNode) {
            if (str_contains($functionNode->functionName, '\\')) {
                $functionNameKey            = strtolower($functionNode->functionName);
                $declared[$functionNameKey] = ($declared[$functionNameKey] ?? false) || ! $functionNode->isConditional;
            }
        }

        $fallbackOnlyCalls = [];

        // The same marker appears in many nodes, including closures and
        // their enclosing scopes. Share its resolution for this run only.
        $resolvedCalls = [];

        // Marker => lowercase name of the declared namespaced function it
        // reaches. A marker left out is presumably a call to a native
        // function, so a scan with those alone has nothing to leave out.
        $declaredMarkers = [];

        foreach ($nodeGroups as $nodeGroup) {
            foreach ($nodeGroup as $node) {
                $unresolvedCalls = $node->functionCalls;

                if ($unresolvedCalls === []) {
                    continue;
                }

                $functionCalls = $this->resolveNodeFunctionCalls(
                    $unresolvedCalls,
                    $declared,
                    $resolvedCalls,
                    $declaredMarkers
                );

                if ($functionCalls !== null) {
                    $node->setFunctionCalls($functionCalls);
                }

                if (
                    $collectFallbackOnlyCalls
                    && $declaredMarkers !== []
                    && ($node instanceof ClassNode || $node instanceof FunctionNode)
                ) {
                    $fallbackCalls = $this->fallbackOnlyCalls($unresolvedCalls, $declaredMarkers);

                    if ($fallbackCalls !== []) {
                        $fallbackOnlyCalls[spl_object_id($node)] = $fallbackCalls;
                    }
                }
            }
        }

        return $fallbackOnlyCalls;
    }

    /**
     * The declared functions the unresolved calls reach through a fallback
     * marker only.
     *
     * @param list<string>          $functionCalls
     * @param array<string, string> $declaredMarkers
     * @return array<string, true>
     */
    private function fallbackOnlyCalls(array $functionCalls, array $declaredMarkers): array
    {
        $fallbackCalls = [];

        foreach ($functionCalls as $functionCall) {
            if (isset($declaredMarkers[$functionCall])) {
                $fallbackCalls[$declaredMarkers[$functionCall]] = true;
            }
        }

        if ($fallbackCalls === []) {
            return [];
        }

        // Called by its imported or fully qualified name as well.
        foreach ($functionCalls as $functionCall) {
            unset($fallbackCalls[strtolower($functionCall)]);
        }

        return $fallbackCalls;
    }

    /**
     * @param list<string> $functionCalls
     * @param array<string, bool> $declared
     * @param array<string, list<string>> $resolvedCalls
     * @param array<string, string> $declaredMarkers
     * @return list<string>|null Null when no call needs resolving.
     */
    private function resolveNodeFunctionCalls(
        array $functionCalls,
        array $declared,
        array &$resolvedCalls,
        array &$declaredMarkers
    ): ?array {
        $calls         = [];
        $hasFallback   = false;
        $hasSingleCall = count($functionCalls) === 1;

        foreach ($functionCalls as $functionCall) {
            if (! isset($resolvedCalls[$functionCall])) {
                // Prefix '?' matches AnalysisNodeCollector without autoloading it on cache hits.
                if (! str_starts_with($functionCall, '?')) {
                    $calls[$functionCall] = true;

                    continue;
                }

                $namespacedName = substr($functionCall, 1);

                $functionNameKey              = strtolower($namespacedName);
                $isUnconditional              = $declared[$functionNameKey] ?? null;
                $resolvedCalls[$functionCall] = [];

                if ($isUnconditional !== null) {
                    $resolvedCalls[$functionCall][] = $namespacedName;
                    $declaredMarkers[$functionCall] = $functionNameKey;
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

        // Marker prefixes match AnalysisNodeCollector without autoloading it on cache hits.
        foreach ($extractionResult->references as $reference => $unused) {
            $referenceKey = strtolower($reference);
            $prefix       = $referenceKey[0] ?? '';

            if ($prefix === '!' || $prefix === '@') {
                $used[substr($referenceKey, 1)] = true;

                continue;
            }

            // Plain names are class references only.
            if ($prefix !== '?') {
                continue;
            }

            $namespacedName        = substr($referenceKey, 1);
            $used[$namespacedName] = true;

            if (! isset($declared[$namespacedName])) {
                $used[substr((string) strrchr($namespacedName, '\\'), 1)] = true;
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
                : $classNode->implements;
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
        $paths         = [];

        foreach (array_unique($scanPaths) as $layerPath) {
            $fullPath = Path::normalise(
                Path::resolve($layerPath, $this->basePath),
                canonicalise: true
            );

            if (isset($paths[$fullPath]) || $skipPathMatcher->isSkipped($fullPath)) {
                continue;
            }

            if (is_file($fullPath)) {
                if (Path::isAnalysableFile($fullPath, $this->basePath)) {
                    $paths[$fullPath] = false;
                }

                continue;
            }

            if (is_dir($fullPath)) {
                $paths[$fullPath] = true;
            }
        }

        // Keep files and directories in first-seen order. A parent may visit a later
        // root, but pruning a subtree must leave any unreached root eligible.
        $directories = array_keys($paths, true, true);
        $scanRoots   = count($directories) > 1 ? array_fill_keys($directories, false) : [];

        foreach ($paths as $fullPath => $isDirectory) {
            if (! $isDirectory) {
                $files[] = $fullPath;

                continue;
            }

            foreach ($this->phpFileCollector->collect($fullPath, $skipPathMatcher, $scanRoots) as $file) {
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
