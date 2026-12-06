<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Preset\Presets;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\PresetInterface;
use Boundwize\StructArmed\Rule\Rules\Class_\MaxDependencyCountRule;
use Boundwize\StructArmed\Rule\Rules\Class_\MaxExposedMethodCountRule;
use Boundwize\StructArmed\Rule\Rules\Class_\MaxInterfaceMethodCountRule;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;
use Boundwize\StructArmed\Rule\Rules\Class_\OverriddenMethodMustPreserveParameterNamesRule;

/**
 * SOLID preset: one practical structural check per principle, in principle
 * order. The checks are inspired by SOLID and encourage it; they do not
 * verify that a design complies with the five principles.
 *
 * - Single responsibility: a class declares a limited number of public and
 *   protected methods.
 * - Open/closed: a concrete class no scanned class extends is final, so
 *   extension points are deliberate. An opinionated policy; exclude public
 *   extension points via skipRule() or skip paths.
 * - Liskov substitution: an overriding or implementing method keeps the
 *   parameter names of its contract, so named arguments keep working.
 * - Interface segregation: an interface declares a limited number of methods.
 * - Dependency inversion: a constructor takes a limited number of
 *   dependencies. A coupling heuristic; dependency direction itself is
 *   enforced with layer rules.
 */
final readonly class SolidPreset implements PresetInterface
{
    use ResolvesSourceLayerNameTrait;

    public const CLASS_MAX_EXPOSED_METHOD_COUNT = 'solid.class.max_exposed_method_count';

    public const CLASS_MUST_BE_FINAL = 'solid.class.must_be_final';

    public const OVERRIDDEN_METHOD_MUST_PRESERVE_PARAMETER_NAMES = 'solid.method.must_preserve_parameter_names';

    public const INTERFACE_MAX_METHOD_COUNT = 'solid.interface.max_method_count';

    public const CLASS_MAX_DEPENDENCY_COUNT = 'solid.class.max_dependency_count';

    /**
     * @param list<string>|null $sourcePaths
     */
    public function __construct(
        private int $maxExposedMethodCount = 20,
        private int $maxInterfaceMethodCount = 5,
        private int $maxDependencyCount = 5,
        private ?array $sourcePaths = null,
    ) {
    }

    public function apply(Architecture $architecture): void
    {
        $layerName = $this->resolveLayerName($architecture);
        $architecture->layer($layerName, $this->sourcePaths ?? []);

        $architecture->rule(
            self::CLASS_MAX_EXPOSED_METHOD_COUNT,
            new MaxExposedMethodCountRule($layerName, $this->maxExposedMethodCount)
        );
        $architecture->rule(
            self::CLASS_MUST_BE_FINAL,
            new MustBeFinalRule($layerName)
        );
        $architecture->rule(
            self::OVERRIDDEN_METHOD_MUST_PRESERVE_PARAMETER_NAMES,
            new OverriddenMethodMustPreserveParameterNamesRule($layerName)
        );
        $architecture->rule(
            self::INTERFACE_MAX_METHOD_COUNT,
            new MaxInterfaceMethodCountRule($layerName, $this->maxInterfaceMethodCount)
        );
        $architecture->rule(
            self::CLASS_MAX_DEPENDENCY_COUNT,
            new MaxDependencyCountRule($layerName, $this->maxDependencyCount)
        );
    }
}
