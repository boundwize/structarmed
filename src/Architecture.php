<?php

declare(strict_types=1);

namespace Boundwize\StructArmed;

use Boundwize\StructArmed\Exception\RuleNotFoundException;
use Boundwize\StructArmed\LayerMatcher\AnonymousClassLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\AnonymousFunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;
use Boundwize\StructArmed\Preset\PresetInterface;
use Boundwize\StructArmed\Rule\AnonymousClassRuleInterface;
use Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface;
use Boundwize\StructArmed\Rule\FileAnalysisRuleInterface;
use Boundwize\StructArmed\Rule\FunctionRuleInterface;
use Boundwize\StructArmed\Rule\MultipleProjectRuleViolationInterface;
use Boundwize\StructArmed\Rule\MultipleRuleViolationInterface;
use Boundwize\StructArmed\Rule\ProjectRuleInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Util\SourceLayerName;
use InvalidArgumentException;

use function array_is_list;
use function array_key_exists;
use function array_merge;
use function array_unique;
use function array_values;
use function is_array;
use function is_callable;
use function is_file;
use function is_int;
use function is_string;
use function ksort;
use function realpath;
use function sprintf;
use function strcmp;

use const SORT_STRING;

/**
 * Fluent architecture definition builder.
 *
 * Minimum config:
 *
 *   return Architecture::define()
 *       ->layer('Domain',         'src/Domain/')
 *       ->layer('Application',    'src/Application/')
 *       ->layer('Infrastructure', 'src/Infrastructure/');
 *
 * With preset:
 *
 *   return Architecture::define()
 *       ->layer('Domain',         'src/Domain/')
 *       ->layer('Application',    'src/Application/')
 *       ->layer('Infrastructure', 'src/Infrastructure/')
 *       ->withPreset(Preset::DDD());
 *
 * Override preset rules:
 *
 *   ->skipRule(DddPreset::DOMAIN_NO_BASE_EXCEPTION)
 *   ->replaceRule(DddPreset::ENTITY_MUST_BE_FINAL, new MustBeFinalRule(...))
 *
 * @phpstan-type LayerMatcher LayerMatcherInterface|FunctionLayerMatcherInterface|AnonymousClassLayerMatcherInterface|AnonymousFunctionLayerMatcherInterface
 */
final class Architecture
{
    /** @var array<string, string|list<string>> name → path prefixes */
    private array $layers = [];

    /** @var array<string, list<string>> name → path prefixes excluded from the layer */
    private array $layerExcludePaths = [];

    /**
     * Matchers that take matching nodes out of a path-based layer.
     *
     * @var array<string, list<LayerMatcher>> name → matchers
     */
    private array $layerExcludeMatchers = [];

    /**
     * Matchers that take matching nodes out of a pattern-based layer.
     *
     * @var array<string, list<LayerMatcher>> name → matchers
     */
    private array $layerPatternExcludeMatchers = [];

    /**
     * @var array<string, RuleInterface|MultipleRuleViolationInterface|ProjectRuleInterface
     *      |MultipleProjectRuleViolationInterface|FileAnalysisRuleInterface|FunctionRuleInterface
     *      |AnonymousFunctionRuleInterface|AnonymousClassRuleInterface> key → rule
     */
    private array $rules = [];

    /** @var array<class-string<PresetInterface>, list<string>|null> */
    private array $presetSourcePaths = [];

    /** @var list<string> */
    private array $skipPaths = [];

    /** @var list<string> */
    private array $pendingSkips = [];

    /** @var list<string> */
    private array $skippedRuleKeys = [];

    /** @var array<string, list<string>> */
    private array $ruleSkipPaths = [];

    /**
     * Layers resolved by class-name regex patterns rather than file-system paths.
     *
     * @var array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }>
     */
    private array $layerPatterns = [];

    /**
     * Layers resolved by a node characteristic, such as an ancestor.
     *
     * @var array<string, LayerMatcher>
     */
    private array $layerMatchers = [];

    /**
     * Allowed layer dependencies: layer name → list of layers it may depend on.
     * Any dependency that resolves to a layer NOT in the allowed list is a violation.
     * Layers absent from this map are not checked.
     *
     * @var array<string, list<string>>
     */
    private array $ruleset = [];

    /**
     * Per-class violation skips: class name → list of dependency class names to ignore.
     *
     * @var array<string, list<string>>
     */
    private array $classViolationSkips = [];

    /**
     * Per-function violation skips: function name → list of dependency names to ignore.
     *
     * @var array<string, list<string>>
     */
    private array $functionViolationSkips = [];

    /**
     * Path globs that are excluded from ruleset evaluation only.
     * Files matching these globs are still scanned for all other rules (e.g. PSR4).
     *
     * @var list<string>
     */
    private array $rulesetSkipPaths = [];

    private ?string $cacheDirectory = null;

    private ?string $baseline = null;

    private bool $hasDocblockDependencies = false;

    private bool $forbidsCircularDependencies = false;

    /** @var list<array{string, string}> layer pairs, each sorted by name */
    private array $allowedCircularDependencyPairs = [];

    /** @var list<string> config files applied through import(), nested imports included */
    private array $importedFiles = [];

    /** @var array<string, true> config files whose import() is still running */
    private array $importing = [];

    private function __construct()
    {
    }

    public static function define(): self
    {
        return new self();
    }

    /**
     * Apply another config file, which returns a callable that receives this
     * Architecture:
     *
     *   return Architecture::define()
     *       ->import(__DIR__ . '/module/Foo/structarmed.php')
     *       ->import(__DIR__ . '/module/Bar/structarmed.php');
     *
     *   // module/Foo/structarmed.php
     *   return static function (Architecture $architecture): void {
     *       $architecture->layer('Foo', 'module/Foo/src/');
     *   };
     *
     * Imported files are part of the config cache key, so changing one
     * invalidates the analysis cache.
     */
    public function import(string $file): self
    {
        if (! is_file($file)) {
            throw new InvalidArgumentException(
                sprintf('Imported configuration file [%s] does not exist.', $file)
            );
        }

        $importedFile = realpath($file) ?: $file;

        // only imports still in progress are tracked, so a file imported twice
        // through separate branches is applied again rather than rejected
        if (isset($this->importing[$importedFile])) {
            throw new InvalidArgumentException(sprintf('Circular import of configuration [%s].', $file));
        }

        // the resolved path, since a relative one is searched for in the include_path first
        $configure = require $importedFile;

        if (! is_callable($configure)) {
            throw new InvalidArgumentException(
                sprintf('Imported configuration [%s] must return a callable.', $file)
            );
        }

        $this->importing[$importedFile] = true;

        try {
            $configure($this);
        } finally {
            unset($this->importing[$importedFile]);
        }

        $this->importedFiles[] = $importedFile;

        return $this;
    }

    // -------------------------------------------------------------------------
    // Layer definition
    // -------------------------------------------------------------------------

    /**
     * @param string|list<string>      $path
     * @param string|list<string>|null $excludePath Optional path prefixes; files under these are excluded
     *                                              from the layer even when $path matches, e.g. a nested
     *                                              directory registered as its own layer. Not supported
     *                                              for the Source layer; use skip() there instead.
     * @param LayerMatcher|array<LayerMatcher>|null $excludeMatcher Optional matcher, or list of matchers;
     *                                                 nodes any of them matches are excluded from the
     *                                                 layer even when $path matches, e.g. classes
     *                                                 marked with an attribute. Not supported for the
     *                                                 Source layer.
     */
    public function layer(
        string $name,
        string|array $path,
        string|array|null $excludePath = null,
        LayerMatcherInterface|FunctionLayerMatcherInterface|AnonymousClassLayerMatcherInterface|
        AnonymousFunctionLayerMatcherInterface|array|null $excludeMatcher = null,
    ): self {
        $excludePath = (array) $excludePath;
        if ($excludePath !== [] && SourceLayerName::matches($name)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Layer "%s" does not support excludePath. Use ->skip() to exclude specific paths.',
                    $name
                )
            );
        }

        $excludeMatchers = $this->normaliseExcludeMatchers($excludeMatcher);
        if ($excludeMatchers !== [] && SourceLayerName::matches($name)) {
            throw new InvalidArgumentException(sprintf('Layer "%s" does not support excludeMatcher.', $name));
        }

        $this->layers[$name]            = $path;
        $this->layerExcludePaths[$name] = $excludePath;

        unset($this->layerExcludeMatchers[$name]);

        if ($excludeMatchers !== []) {
            $this->layerExcludeMatchers[$name] = $excludeMatchers;
        }

        return $this;
    }

    /**
     * Define a layer by matching the fully-qualified class name against one or more regex patterns.
     *
     * Use this when architecture layers are expressed through namespace conventions
     * rather than directory structure.
     *
     * @param string                   $name           Layer name.
     * @param string|list<string>      $pattern        Regex matched against the FQN (e.g. '/^App\\HTTP\\.*$/').
     * @param string|array|null $excludePattern Optional regex; classes matching this are excluded
     *                                          from the layer even when $pattern matches.
     * @phpstan-param string|list<string|null>|null $excludePattern
     * @param LayerMatcher|array<LayerMatcher>|null $excludeMatcher Optional matcher, or list of matchers;
     *                                          nodes any of them matches are excluded from
     *                                          the layer even when $pattern matches.
     */
    public function layerPattern(
        string $name,
        string|array $pattern,
        string|array|null $excludePattern = null,
        LayerMatcherInterface|FunctionLayerMatcherInterface|AnonymousClassLayerMatcherInterface|
        AnonymousFunctionLayerMatcherInterface|array|null $excludeMatcher = null,
    ): self {
        $this->assertNotSourceLayerName($name, 'layerPattern()');

        $this->layerPatterns[$name] = [
            'pattern'        => $pattern,
            'excludePattern' => $excludePattern,
        ];

        unset($this->layerPatternExcludeMatchers[$name]);

        $excludeMatchers = $this->normaliseExcludeMatchers($excludeMatcher);
        if ($excludeMatchers !== []) {
            $this->layerPatternExcludeMatchers[$name] = $excludeMatchers;
        }

        return $this;
    }

    /**
     * @param LayerMatcher|array<LayerMatcher>|null $excludeMatcher
     * @return list<LayerMatcher>
     */
    private function normaliseExcludeMatchers(
        LayerMatcherInterface|FunctionLayerMatcherInterface|AnonymousClassLayerMatcherInterface|
        AnonymousFunctionLayerMatcherInterface|array|null $excludeMatcher,
    ): array {
        return match (true) {
            $excludeMatcher === null  => [],
            is_array($excludeMatcher) => array_values($excludeMatcher),
            default                   => [$excludeMatcher],
        };
    }

    /**
     * Define a layer by what a node is rather than where it lives, such as
     * every class extending a base class:
     *
     *   ->layerMatcher('Model', new AncestorMatcher(Model::class))
     *
     * A node matched here keeps its path-based and pattern-based layers. The
     * matched layer becomes its primary layer; when several matchers match,
     * the one registered first does.
     */
    public function layerMatcher(
        string $name,
        LayerMatcherInterface|FunctionLayerMatcherInterface|AnonymousClassLayerMatcherInterface|
        AnonymousFunctionLayerMatcherInterface $layerMatcher,
    ): self {
        $this->assertNotSourceLayerName($name, 'layerMatcher()');

        $this->layerMatchers[$name] = $layerMatcher;

        return $this;
    }

    /**
     * Declare which layers each layer is allowed to depend on.
     *
     * Layers not listed as keys are not restricted; layers listed as keys may only
     * depend on the listed layers (dependencies that resolve to any other defined
     * layer are violations).
     *
     * @param array<string, list<string>> $ruleset  Map of layer name → allowed layer names.
     */
    public function ruleset(array $ruleset): self
    {
        $this->ruleset = $ruleset;

        return $this;
    }

    /**
     * Skip specific class-level dependency violations.
     *
     * When a class in one layer depends on a specific class in another layer, the
     * violation for that pair can be suppressed here without disabling the entire rule.
     *
     * @param string          $className    Fully-qualified class name of the violating class.
     * @param string|list<string> $dependencies  One or more FQN dependency class names to ignore.
     */
    public function skipClassViolation(string $className, string|array $dependencies): self
    {
        foreach ((array) $dependencies as $dep) {
            $this->classViolationSkips[$className][] = $dep;
        }

        return $this;
    }

    /**
     * Skip specific function-level dependency violations.
     *
     * The named function counterpart of skipClassViolation(): when a named function
     * in one layer depends on a specific class, function or constant in another
     * layer, the violation for that pair can be suppressed here.
     *
     * @param string              $functionName Fully-qualified name of the violating function.
     * @param string|list<string> $dependencies One or more FQN dependency names to ignore.
     */
    public function skipFunctionViolation(string $functionName, string|array $dependencies): self
    {
        foreach ((array) $dependencies as $dep) {
            $this->functionViolationSkips[$functionName][] = $dep;
        }

        return $this;
    }

    public function skipPath(string $path): self
    {
        $this->skipPaths[] = $path;

        return $this;
    }

    /**
     * @param string|list<string> $paths
     */
    public function skipPaths(string|array $paths): self
    {
        foreach ((array) $paths as $path) {
            $this->skipPaths[] = $path;
        }

        return $this;
    }

    /**
     * Exclude file paths from ruleset evaluation only.
     *
     * Files matching these glob patterns are still scanned for all other rules
     * (e.g. PSR4 namespace checks). Only the declarative ruleset layer-dependency
     * checks are skipped for matching files, along with the references they
     * add to the forbidCircularDependencies() check.
     *
     * @param string|list<string> $paths
     */
    public function skipPathsForRuleset(string|array $paths): self
    {
        foreach ((array) $paths as $path) {
            $this->rulesetSkipPaths[] = $path;
        }

        return $this;
    }

    public function skipRule(string $ruleKey): self
    {
        return $this->skipRules([$ruleKey]);
    }

    /**
     * @param string|list<string> $ruleKeys
     */
    public function skipRules(string|array $ruleKeys): self
    {
        foreach ((array) $ruleKeys as $ruleKey) {
            $this->skippedRuleKeys[] = $ruleKey;
        }

        return $this;
    }

    /**
     * @param array<int|string, string|list<string>> $paths
     */
    public function skip(array $paths): self
    {
        foreach ($paths as $ruleKey => $pathConfig) {
            if (is_int($ruleKey)) {
                foreach ((array) $pathConfig as $skip) {
                    $this->registerPendingSkip($skip);
                }

                continue;
            }

            foreach ((array) $pathConfig as $path) {
                $this->ruleSkipPaths[$ruleKey][] = $path;
            }
        }

        return $this;
    }

    public function cacheDirectory(?string $cacheDirectory): self
    {
        $this->cacheDirectory = $cacheDirectory;

        return $this;
    }

    public function baseline(?string $baseline): self
    {
        $this->baseline = $baseline;

        return $this;
    }

    /**
     * Count the class-like names in docblock types
     * (`@param list<\App\Entity\User> $users`) as dependencies of the
     * class-like declaring them. Off by default; the last call wins.
     *
     * Only the docblocks of class-likes and their members are read. A name
     * without a leading `\` is resolved like one in code: through the imports
     * (`ORM\Entity`), otherwise against the current namespace.
     */
    public function withDocblockDependencies(bool $enabled = true): self
    {
        $this->hasDocblockDependencies = $enabled;

        return $this;
    }

    /**
     * Report layers that depend on each other in a circle, on top of a
     * ruleset(): a config file that forbids them without a ruleset is
     * rejected when it is loaded. Off unless called;
     * the allowed pairs of the last call replace those of an earlier call, and
     * allowCircularDependencies() turns the check off again.
     *
     *   ->forbidCircularDependencies(except: [
     *       'Analyser' => ['Cache', 'Rule'],
     *       'Core'     => 'Preset',
     *   ])
     *
     * Two layers that depend on each other are reported on the direction
     * with fewer references, or on both when the counts are equal. A longer
     * loop is reported on its link with the fewest references, unless it runs
     * through a link that is reported already.
     *
     * @param array<string, string|list<string>> $except Layer name → the layers it may form a circle with.
     *                                                   Either layer of a pair can be the key; the references
     *                                                   between the two layers are ignored.
     * @phpstan-param array<mixed> $except
     */
    public function forbidCircularDependencies(array $except = []): self
    {
        $allowedPairs = [];

        // A list has no layer names as keys: it is a list of names or of pairs.
        $isValid = $except === [] || ! array_is_list($except);

        foreach ($isValid ? $except : [] as $layer => $otherLayers) {
            // A numeric layer name is an integer as an array key.
            $layer       = (string) $layer;
            $otherLayers = is_array($otherLayers) ? $otherLayers : [$otherLayers];
            $isValid     = $layer !== '' && $otherLayers !== [];

            foreach ($isValid ? $otherLayers : [] as $otherLayer) {
                if (! is_string($otherLayer) || $otherLayer === '' || $otherLayer === $layer) {
                    $isValid = false;

                    break;
                }

                // Sorted, so that neither the order of the pairs nor of their
                // names changes the analysis cache key.
                $allowedPair = strcmp($layer, $otherLayer) < 0 ? [$layer, $otherLayer] : [$otherLayer, $layer];

                $allowedPairs[$allowedPair[0]][$allowedPair[1]] = $allowedPair;
            }

            if (! $isValid) {
                break;
            }
        }

        if (! $isValid) {
            throw new InvalidArgumentException(
                'forbidCircularDependencies() expects $except to map a layer name to one or more'
                . " other layer names, such as ['Analyser' => ['Cache', 'Rule']]."
            );
        }

        ksort($allowedPairs, SORT_STRING);

        $sortedAllowedPairs = [];

        foreach ($allowedPairs as $allowedPairsOfLayer) {
            ksort($allowedPairsOfLayer, SORT_STRING);

            foreach ($allowedPairsOfLayer as $allowedPair) {
                $sortedAllowedPairs[] = $allowedPair;
            }
        }

        $this->forbidsCircularDependencies    = true;
        $this->allowedCircularDependencyPairs = $sortedAllowedPairs;

        return $this;
    }

    /**
     * Turn off the check forbidCircularDependencies() turned on, such as by
     * an imported config file. Of the two methods, the last call wins.
     */
    public function allowCircularDependencies(): self
    {
        $this->forbidsCircularDependencies    = false;
        $this->allowedCircularDependencyPairs = [];

        return $this;
    }

    /**
     * Preset management
     */
    public function withPreset(PresetInterface $preset): self
    {
        $preset->apply($this);

        return $this;
    }

    public function withPresets(PresetInterface ...$presets): self
    {
        foreach ($presets as $preset) {
            $this->withPreset($preset);
        }

        return $this;
    }

    /**
     * Combine source paths contributed through preset inheritance.
     *
     * This preserves an inherited preset's existing scope when another preset
     * extends it, such as PSR-12 -> PSR-1 -> PSR-4. Applying the same top-level
     * preset more than once is not a supported configuration.
     *
     * For example:
     *
     *   ->withPreset(Preset::PSR4(sourcePaths: ['src/']))
     *   ->withPreset(Preset::PSR1(sourcePaths: ['tests/']))
     *
     * PSR-4 applies to both src/ and tests/, while PSR-1 remains scoped to tests/.
     *
     * A null scope represents all Composer-discovered source paths and therefore
     * takes precedence over any explicit subset.
     *
     * @internal Used by scoped presets while they are applied.
     *
     * @param class-string<PresetInterface> $preset
     * @param list<string>|null              $sourcePaths
     * @return list<string>|null
     */
    public function registerPresetSourcePaths(string $preset, ?array $sourcePaths): ?array
    {
        if (! array_key_exists($preset, $this->presetSourcePaths)) {
            return $this->presetSourcePaths[$preset] = $sourcePaths;
        }

        $existing = $this->presetSourcePaths[$preset];

        if ($existing === null || $sourcePaths === null) {
            return $this->presetSourcePaths[$preset] = null;
        }

        $merged = [...$existing, ...$sourcePaths];

        return $this->presetSourcePaths[$preset] = array_values(array_unique($merged));
    }

    // -------------------------------------------------------------------------
    // Rule management
    // -------------------------------------------------------------------------

    /**
     * Add a new custom rule.
     * If a rule with this key already exists it will be replaced.
     */
    public function rule(
        string $key,
        RuleInterface|MultipleRuleViolationInterface|ProjectRuleInterface|MultipleProjectRuleViolationInterface
        |FileAnalysisRuleInterface|FunctionRuleInterface|AnonymousFunctionRuleInterface
        |AnonymousClassRuleInterface $rule,
    ): self {
        $this->rules[$key] = $rule;
        $this->resolvePendingRuleSkip($key);

        return $this;
    }

    /**
     * Replace an existing rule by its constant key.
     * Throws RuleNotFoundException if the key does not exist —
     * use rule() to add new rules instead.
     *
     * @throws RuleNotFoundException
     */
    public function replaceRule(
        string $key,
        RuleInterface|MultipleRuleViolationInterface|ProjectRuleInterface|MultipleProjectRuleViolationInterface
        |FileAnalysisRuleInterface|FunctionRuleInterface|AnonymousFunctionRuleInterface
        |AnonymousClassRuleInterface $rule,
    ): self {
        if (! isset($this->rules[$key])) {
            throw new RuleNotFoundException(sprintf(
                'Cannot replace rule [%s] — rule not found. '
                . 'Did you forget to call withPreset() first, or is the key wrong?',
                $key
            ));
        }

        $this->rules[$key] = $rule;

        return $this;
    }

    // -------------------------------------------------------------------------
    // Accessors for the Analyser
    // -------------------------------------------------------------------------

    /** @return array<string, string|list<string>> */
    public function getLayers(): array
    {
        return $this->layers;
    }

    /** @return array<string, list<string>> */
    public function getLayerExcludePaths(): array
    {
        return $this->layerExcludePaths;
    }

    /** @return array<string, list<LayerMatcher>> */
    public function getLayerExcludeMatchers(): array
    {
        return $this->layerExcludeMatchers;
    }

    /** @return array<string, list<LayerMatcher>> */
    public function getLayerPatternExcludeMatchers(): array
    {
        return $this->layerPatternExcludeMatchers;
    }

    /**
     * @return array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }>
     */
    public function getLayerPatterns(): array
    {
        return $this->layerPatterns;
    }

    /** @return array<string, LayerMatcher> */
    public function getLayerMatchers(): array
    {
        return $this->layerMatchers;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getRuleset(): array
    {
        return $this->ruleset;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getClassViolationSkips(): array
    {
        return $this->classViolationSkips;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getFunctionViolationSkips(): array
    {
        return $this->functionViolationSkips;
    }

    /**
     * @return list<string>
     */
    public function getRulesetSkipPaths(): array
    {
        return $this->rulesetSkipPaths;
    }

    /**
     * @return array<string, RuleInterface|MultipleRuleViolationInterface|ProjectRuleInterface
     *     |MultipleProjectRuleViolationInterface|FileAnalysisRuleInterface|FunctionRuleInterface
     *     |AnonymousFunctionRuleInterface|AnonymousClassRuleInterface>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /** @return list<string> */
    public function getSkipPaths(): array
    {
        return array_merge($this->skipPaths, $this->pendingSkips);
    }

    /** @return array<string, list<string>> */
    public function getRuleSkipPaths(): array
    {
        return $this->ruleSkipPaths;
    }

    /** @return list<string> */
    public function getSkippedRuleKeys(): array
    {
        return $this->skippedRuleKeys;
    }

    public function getCacheDirectory(): ?string
    {
        return $this->cacheDirectory;
    }

    public function hasDocblockDependencies(): bool
    {
        return $this->hasDocblockDependencies;
    }

    public function isForbidCircularDependencies(): bool
    {
        return $this->forbidsCircularDependencies;
    }

    /**
     * Layer pairs whose mutual references are allowed, each sorted by name.
     *
     * @return list<array{string, string}>
     */
    public function getAllowedCircularDependencyPairs(): array
    {
        return $this->allowedCircularDependencyPairs;
    }

    public function getBaseline(): ?string
    {
        return $this->baseline;
    }

    /** @return list<string> */
    public function getImportedFiles(): array
    {
        return $this->importedFiles;
    }

    private function assertNotSourceLayerName(string $name, string $method): void
    {
        if (SourceLayerName::matches($name)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Layer name "%s" is reserved for the path-based Source layer registered via ->layer(). '
                    . 'Use ->layer() to define source paths, or choose a different name for your %s.',
                    $name,
                    $method
                )
            );
        }
    }

    private function registerPendingSkip(string $skip): void
    {
        if (isset($this->rules[$skip])) {
            $this->skippedRuleKeys[] = $skip;

            return;
        }

        $this->pendingSkips[] = $skip;
    }

    private function resolvePendingRuleSkip(string $ruleKey): void
    {
        $pendingSkips = [];

        foreach ($this->pendingSkips as $pendingSkip) {
            if ($pendingSkip === $ruleKey) {
                $this->skippedRuleKeys[] = $pendingSkip;

                continue;
            }

            $pendingSkips[] = $pendingSkip;
        }

        $this->pendingSkips = $pendingSkips;
    }
}
