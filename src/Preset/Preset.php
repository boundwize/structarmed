<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Preset;

use Boundwize\StructArmed\Preset\Presets\CodeQualityPreset;
use Boundwize\StructArmed\Preset\Presets\DddPreset;
use Boundwize\StructArmed\Preset\Presets\EnumPreset;
use Boundwize\StructArmed\Preset\Presets\KissPreset;
use Boundwize\StructArmed\Preset\Presets\MvcPreset;
use Boundwize\StructArmed\Preset\Presets\PerPreset;
use Boundwize\StructArmed\Preset\Presets\Psr12Preset;
use Boundwize\StructArmed\Preset\Presets\Psr15Preset;
use Boundwize\StructArmed\Preset\Presets\Psr1Preset;
use Boundwize\StructArmed\Preset\Presets\Psr4Preset;
use Boundwize\StructArmed\Preset\Presets\SolidPreset;
use Boundwize\StructArmed\Preset\Presets\StabilityPreset;
use Boundwize\StructArmed\Preset\Presets\YagniPreset;

/**
 * Factory for built-in presets.
 *
 * Usage:
 *   ->withPreset(Preset::DDD())
 *   ->withPreset(Preset::DDD(maxComplexity: 3))
 *   ->withPreset(Preset::PSR4())
 *   ->withPreset(Preset::PSR1())
 *   ->withPreset(Preset::PSR12())
 *   ->withPreset(Preset::PER())
 *   ->withPreset(Preset::PSR15())
 *   ->withPreset(Preset::YAGNI())
 *   ->withPreset(Preset::CODEQUALITY())
 *   ->withPreset(Preset::STABILITY())
 *   ->withPreset(Preset::ENUM())
 *   ->withPreset(Preset::SOLID())
 *   ->withPreset(Preset::SOLID(maxExposedMethodCount: 30))
 *   ->withPreset(Preset::KISS())
 *   ->withPreset(Preset::KISS(maxNestingDepth: 4))
 *   ->withPresets(Preset::DDD(), Preset::MVC())
 */
final class Preset
{
    /**
     * @param list<string> $sourcePaths
     */
    public static function PSR4(
        ?array $sourcePaths = null,
    ): Psr4Preset {
        return new Psr4Preset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function PSR1(
        ?array $sourcePaths = null,
    ): Psr1Preset {
        return new Psr1Preset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function PSR12(
        ?array $sourcePaths = null,
    ): Psr12Preset {
        return new Psr12Preset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function PER(
        ?array $sourcePaths = null,
    ): PerPreset {
        return new PerPreset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function PSR15(
        ?array $sourcePaths = null,
    ): Psr15Preset {
        return new Psr15Preset(
            sourcePaths: $sourcePaths,
        );
    }

    public static function DDD(
        int $maxComplexity = 5,
        int $maxMethodLength = 20,
        bool $enforceFinalEntities = true,
        bool $enforceFinalValueObjects = true,
        bool $enforceFinalEvents = true,
    ): DddPreset {
        return new DddPreset(
            maxComplexity:           $maxComplexity,
            maxMethodLength:         $maxMethodLength,
            enforceFinalEntities:    $enforceFinalEntities,
            enforceFinalValueObjects: $enforceFinalValueObjects,
            enforceFinalEvents:      $enforceFinalEvents,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function YAGNI(
        ?array $sourcePaths = null,
    ): YagniPreset {
        return new YagniPreset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function CODEQUALITY(
        ?array $sourcePaths = null,
    ): CodeQualityPreset {
        return new CodeQualityPreset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function STABILITY(
        ?array $sourcePaths = null,
    ): StabilityPreset {
        return new StabilityPreset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function ENUM(
        ?array $sourcePaths = null,
    ): EnumPreset {
        return new EnumPreset(
            sourcePaths: $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function SOLID(
        int $maxExposedMethodCount = 20,
        int $maxInterfaceMethodCount = 5,
        int $maxDependencyCount = 5,
        ?array $sourcePaths = null,
    ): SolidPreset {
        return new SolidPreset(
            maxExposedMethodCount:   $maxExposedMethodCount,
            maxInterfaceMethodCount: $maxInterfaceMethodCount,
            maxDependencyCount:      $maxDependencyCount,
            sourcePaths:             $sourcePaths,
        );
    }

    /**
     * @param list<string>|null $sourcePaths
     */
    public static function KISS(
        int $maxCyclomaticComplexity = 10,
        int $maxMethodLength = 50,
        int $maxParameterCount = 5,
        int $maxNestingDepth = 3,
        ?array $sourcePaths = null,
    ): KissPreset {
        return new KissPreset(
            maxCyclomaticComplexity: $maxCyclomaticComplexity,
            maxMethodLength:         $maxMethodLength,
            maxParameterCount:       $maxParameterCount,
            maxNestingDepth:         $maxNestingDepth,
            sourcePaths:             $sourcePaths,
        );
    }

    public static function MVC(
        int $controllerMaxComplexity = 5,
        int $controllerMaxMethodLength = 20,
        int $controllerMaxDependencies = 5,
        int $viewMaxComplexity = 3,
    ): MvcPreset {
        return new MvcPreset(
            controllerMaxComplexity:   $controllerMaxComplexity,
            controllerMaxMethodLength: $controllerMaxMethodLength,
            controllerMaxDependencies: $controllerMaxDependencies,
            viewMaxComplexity:         $viewMaxComplexity,
        );
    }
}
