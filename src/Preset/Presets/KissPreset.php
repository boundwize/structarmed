<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Preset\Presets;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\PresetInterface;
use Boundwize\StructArmed\Rule\Rules\Method\MaxCyclomaticComplexityRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodLengthRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodNestingDepthRule;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodParameterCountRule;

/**
 * KISS ("Keep It Simple, Stupid") preset: four measurable limits on a
 * method, so a method stays short enough to read in one go. The limits are
 * heuristics that encourage simple code; a method within all four is not
 * guaranteed to be simple, and one above a limit is not always wrong.
 *
 * - Cyclomatic complexity: a method has a limited number of branches.
 * - Length: a method spans a limited number of lines.
 * - Parameter count: a method declares a limited number of parameters,
 *   constructors included.
 * - Nesting depth: control structures nest only a few levels deep. This
 *   limit also applies to named functions and anonymous functions.
 */
final readonly class KissPreset implements PresetInterface
{
    use ResolvesSourceLayerNameTrait;

    public const METHOD_MAX_CYCLOMATIC_COMPLEXITY = 'kiss.method.max_cyclomatic_complexity';

    public const METHOD_MAX_LENGTH = 'kiss.method.max_length';

    public const METHOD_MAX_PARAMETER_COUNT = 'kiss.method.max_parameter_count';

    public const METHOD_MAX_NESTING_DEPTH = 'kiss.method.max_nesting_depth';

    /**
     * @param list<string>|null $sourcePaths
     */
    public function __construct(
        private int $maxCyclomaticComplexity = 10,
        private int $maxMethodLength = 50,
        private int $maxParameterCount = 5,
        private int $maxNestingDepth = 3,
        private ?array $sourcePaths = null,
    ) {
    }

    public function apply(Architecture $architecture): void
    {
        $layerName = $this->resolveLayerName($architecture);
        $architecture->layer($layerName, $this->sourcePaths ?? []);

        $architecture->rule(
            self::METHOD_MAX_CYCLOMATIC_COMPLEXITY,
            new MaxCyclomaticComplexityRule($layerName, $this->maxCyclomaticComplexity)
        );
        $architecture->rule(
            self::METHOD_MAX_LENGTH,
            new MaxMethodLengthRule($layerName, $this->maxMethodLength)
        );
        $architecture->rule(
            self::METHOD_MAX_PARAMETER_COUNT,
            new MaxMethodParameterCountRule($layerName, $this->maxParameterCount)
        );
        $architecture->rule(
            self::METHOD_MAX_NESTING_DEPTH,
            new MaxMethodNestingDepthRule($layerName, $this->maxNestingDepth)
        );
    }
}
