<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Rule\RuleViolation;

use function array_diff;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function ksort;
use function min;
use function sort;
use function sprintf;
use function strval;
use function var_export;

use const SORT_STRING;

/**
 * Builds the graph of layers from class or named function → dependency
 * references and reports the layers that depend on each other in a circle.
 *
 * Two layers that depend on each other are reported on the direction with
 * fewer references, or on both directions when the counts are equal. A longer
 * loop is reported on its link with the fewest references.
 *
 * Every reported link is set aside before the search goes on, until no circle
 * is left: removing the reported references leaves the layers free of
 * circles, and a loop that does not run through a reported link is always
 * reported on its own. A baseline holding earlier violations therefore never
 * hides a loop added later.
 *
 * @internal
 */
final class CircularDependencyDetector
{
    /**
     * Loops are searched once the reported direction of every pair is set
     * aside, which leaves none of two layers.
     */
    private const LAYERS_IN_SHORTEST_LOOP = 3;

    /**
     * Source layer → target layer → the references between them.
     *
     * @var array<string, array<string, list<array{ClassNode|FunctionNode, string}>>>
     */
    private array $references = [];

    /** @var array<string, array<string, true>> layer → the other layer of an allowed pair */
    private array $allowedPairs = [];

    /**
     * @param list<array{string, string}> $allowedPairs Layer pairs whose mutual references are ignored
     */
    public function __construct(array $allowedPairs = [])
    {
        foreach ($allowedPairs as [$first, $second]) {
            $this->allowedPairs[$first][$second] = true;
            $this->allowedPairs[$second][$first] = true;
        }
    }

    /**
     * Records that $node uses $dependency, a class-like or a named function
     * of another layer; the function is passed with parentheses.
     * The caller passes each distinct node → dependency reference once.
     */
    public function addReference(
        ClassNode|FunctionNode $node,
        string $dependency,
        string $dependencyLayer
    ): void {
        $layer = (string) $node->layer;

        if (isset($this->allowedPairs[$layer][$dependencyLayer])) {
            return;
        }

        $this->references[$layer][$dependencyLayer][] = [$node, $dependency];
    }

    /**
     * @return list<RuleViolation> One per reference on each reported direction
     */
    public function violations(): array
    {
        // Extraction order varies with cache state and parallel workers, so
        // the graph is walked by layer name.
        ksort($this->references, SORT_STRING);

        $targets = [];

        foreach ($this->references as $layer => $references) {
            ksort($references, SORT_STRING);

            // A numeric layer name is an integer as an array key.
            $targets[$layer] = array_map(strval(...), array_keys($references));
        }

        $violations = [];
        $reported   = [];

        foreach ($targets as $layer => $layerTargets) {
            $layer = (string) $layer;

            foreach ($layerTargets as $target) {
                if (! isset($this->references[$target][$layer])) {
                    continue;
                }

                // The weaker direction is the cheaper one to remove. Equal
                // counts leave no weaker side, so both are reported.
                if (count($this->references[$layer][$target]) > count($this->references[$target][$layer])) {
                    continue;
                }

                $reported[] = [$layer, $target];

                foreach ($this->references[$layer][$target] as [$node, $dependency]) {
                    $violations[] = $this->violation($node, $dependency, $target, sprintf(
                        'Layers [%s] and [%s] depend on each other',
                        $layer,
                        $target
                    ));
                }
            }
        }

        // With the reported direction of every pair set aside, what is left
        // are longer loops. One shortest loop per group of connected layers is
        // reported at a time, and its reported link set aside in turn, until
        // no loop is left.
        do {
            foreach ($reported as [$layer, $target]) {
                $targets[$layer] = array_values(array_diff($targets[$layer], [$target]));
            }

            $reported = [];

            foreach ($this->groups($targets) as $group) {
                $loop = $this->shortestLoop($group, $targets);

                if ($loop === []) {
                    continue;
                }

                $links = [];

                foreach ($loop as $index => $layer) {
                    $target  = $loop[$index + 1] ?? $loop[0];
                    $links[] = [count($this->references[$layer][$target]), $layer, $target];
                }

                // Fewest references first, then by layer name.
                sort($links);

                [, $layer, $target] = $links[0];

                $reported[] = [$layer, $target];

                foreach ($this->references[$layer][$target] as [$node, $dependency]) {
                    $violations[] = $this->violation($node, $dependency, $target, sprintf(
                        'Layers form a circular dependency [%s]',
                        implode(' → ', [...$loop, $loop[0]])
                    ));
                }
            }
        } while ($reported !== []);

        return $violations;
    }

    /**
     * The message ends with the `except` entry that allows the reported pair
     * of layers, so that it does not have to be worked out from the names. The
     * entry is keyed by the name that sorts first, whichever direction is
     * reported, so that the entries of one layer group under one key. A layer
     * named '0' is never the key: PHP turns it into the integer 0, and an
     * entry with that key alone is a list, which the configuration rejects. A
     * named function is written with parentheses, as in the ruleset violations.
     */
    private function violation(
        ClassNode|FunctionNode $node,
        string $dependency,
        string $dependencyLayer,
        string $summary,
    ): RuleViolation {
        $layers = [(string) $node->layer, $dependencyLayer];

        sort($layers, SORT_STRING);

        if ($layers[0] === '0') {
            $layers = [$layers[1], '0'];
        }

        $functionName = $node instanceof FunctionNode ? $node->functionName : null;
        $nodeName     = $functionName ?? $node->className;

        return new RuleViolation(
            message:      sprintf(
                '%s: [%s] uses [%s]. Allow with except: [%s => %s]',
                $summary,
                $functionName === null ? $nodeName : $nodeName . '()',
                $dependency,
                var_export($layers[0], true),
                var_export($layers[1], true)
            ),
            file:         $node->file,
            line:         $node->line,
            className:    $nodeName,
            layer:        $node->layer,
            ruleKey:      'circular.' . $node->layer,
            functionName: $functionName,
        );
    }

    /**
     * The groups of layers that all reach each other (strongly connected
     * components, by Tarjan's algorithm), each sorted by layer name. A layer
     * outside every loop forms a group of its own.
     *
     * @param array<string, list<string>> $targets Layer → the layers it depends on
     * @return list<list<string>>
     */
    private function groups(array $targets): array
    {
        $groups   = [];
        $indexes  = [];
        $lowLinks = [];
        $stack    = [];
        $onStack  = [];

        foreach (array_keys($targets) as $layer) {
            $layer = (string) $layer;

            if (! isset($indexes[$layer])) {
                $this->connect($layer, $targets, $indexes, $lowLinks, $stack, $onStack, $groups);
            }
        }

        return $groups;
    }

    /**
     * @param array<string, list<string>> $targets
     * @param array<string, int>          $indexes  Layer → order of its first visit
     * @param array<string, int>          $lowLinks Layer → earliest visited layer it reaches
     * @param list<string>                $stack
     * @param array<string, true>         $onStack
     * @param list<list<string>>          $groups
     */
    private function connect(
        string $layer,
        array $targets,
        array &$indexes,
        array &$lowLinks,
        array &$stack,
        array &$onStack,
        array &$groups,
    ): void {
        $indexes[$layer]  = count($indexes);
        $lowLinks[$layer] = $indexes[$layer];
        $stack[]          = $layer;
        $onStack[$layer]  = true;

        foreach ($targets[$layer] ?? [] as $target) {
            if (! isset($indexes[$target])) {
                $this->connect($target, $targets, $indexes, $lowLinks, $stack, $onStack, $groups);

                $lowLinks[$layer] = min($lowLinks[$layer], $lowLinks[$target]);

                continue;
            }

            if (isset($onStack[$target])) {
                $lowLinks[$layer] = min($lowLinks[$layer], $indexes[$target]);
            }
        }

        if ($lowLinks[$layer] !== $indexes[$layer]) {
            return;
        }

        // Every layer above this one on the stack reaches it and is reached
        // by it: together they are one group.
        $position = count($stack) - 1;

        while ($stack[$position] !== $layer) {
            --$position;
        }

        $group = array_slice($stack, $position);
        $stack = array_slice($stack, 0, $position);

        foreach ($group as $member) {
            unset($onStack[$member]);
        }

        sort($group, SORT_STRING);

        $groups[] = $group;
    }

    /**
     * The shortest loop of the group, starting at its first layer by name;
     * among loops of one length, the one whose layer names sort first.
     *
     * Every loop has one first layer by name, so each is found from that
     * layer by a search limited to the layers after it.
     *
     * @param list<string>                $group   Sorted by layer name
     * @param array<string, list<string>> $targets Each list sorted by layer name
     * @return list<string> Empty when the group holds no loop
     */
    private function shortestLoop(array $group, array $targets): array
    {
        $shortest = [];

        foreach ($group as $index => $start) {
            $loop = $this->shortestLoopFrom($start, array_fill_keys(array_slice($group, $index), true), $targets);

            if ($loop !== [] && ($shortest === [] || count($loop) < count($shortest))) {
                $shortest = $loop;
            }

            // No later layer can start a shorter loop, and one of the same
            // length would sort after this one.
            if (count($shortest) === self::LAYERS_IN_SHORTEST_LOOP) {
                break;
            }
        }

        return $shortest;
    }

    /**
     * Breadth-first from $start: the first layer found to lead back to it
     * closes the shortest loop, on the path whose names sort first.
     *
     * @param array<string, true>         $allowedLayerMap
     * @param array<string, list<string>> $targets
     * @return list<string>
     */
    private function shortestLoopFrom(string $start, array $allowedLayerMap, array $targets): array
    {
        $paths = [$start => [$start]];
        $queue = [$start];

        for ($position = 0; $position < count($queue); ++$position) {
            $layer = $queue[$position];

            foreach ($targets[$layer] ?? [] as $target) {
                if ($target === $start) {
                    return $paths[$layer];
                }

                if (! isset($allowedLayerMap[$target]) || isset($paths[$target])) {
                    continue;
                }

                $paths[$target] = [...$paths[$layer], $target];
                $queue[]        = $target;
            }
        }

        return [];
    }
}
