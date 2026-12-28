<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\CodeQualityPreset;
use Boundwize\StructArmed\Preset\Presets\Psr1Preset;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Analyser', 'src/Analyser/')
    ->layer('Baseline', 'src/Baseline/')
    ->layer('Cache', 'src/Cache/')
    ->layer('Cli', 'src/Cli/')
    ->layer('Composer', 'src/Composer/')
    ->layer('Config', 'src/Config/')
    ->layer('Core', [
        'src/Architecture.php',
        'src/Version.php',
    ])
    ->layer('Exception', 'src/Exception/')
    ->layer('File', 'src/File/')
    ->layer('LayerMatcher', 'src/LayerMatcher/')
    ->layer('LayerResolver', 'src/LayerResolver/')
    ->layer('PHPUnit', 'src/PHPUnit/')
    ->layer('Preset', 'src/Preset/')
    ->layer('Progress', 'src/Progress/')
    ->layer('Report', 'src/Report/')
    ->layer('Rule', 'src/Rule/')
    ->layer('Util', 'src/Util/')
    ->ruleset([
        'Analyser'      => ['+Cache', 'Composer', 'File', 'LayerResolver', 'Progress'],
        'Baseline'      => ['Core', 'Rule', 'Util'],
        'Cache'         => ['Analyser', 'Composer', 'Core', 'Rule', 'Util'],
        'Cli'           => ['Baseline', '+Cache', 'Config', 'Progress', 'Report', 'Util'],
        'Composer'      => ['Util'],
        'Config'        => ['Core'],
        'Core'          => ['Exception', 'LayerMatcher', 'Preset', 'Rule', 'Util'],
        'Exception'     => [],
        'File'          => ['Util'],
        'LayerMatcher'  => ['Analyser'],
        'LayerResolver' => ['Analyser', 'LayerMatcher', 'Util'],
        'PHPUnit'       => ['Analyser', 'Baseline', 'Cache', 'Config', 'Exception', 'Progress', 'Report', 'Rule'],
        'Preset'        => ['Core', 'Rule', 'Util'],
        'Progress'      => ['Cli'],
        'Report'        => ['Cli', 'Core', 'Rule', 'Util'],
        'Rule'          => ['Analyser', 'Composer', 'Core', 'File', 'Util'],
        'Util'          => [],
    ])
    ->forbidCircularDependencies(except: [
        'Analyser' => ['Cache', 'Core', 'LayerResolver', 'Rule'],
        'Cli'      => ['Progress', 'Report'],
        'Core'     => ['Preset', 'Rule'],
    ])
    ->skip([
        'tests/Fixtures/',
        Psr1Preset::METHODS_MUST_BE_CAMEL_CASE                       => [
            __DIR__ . '/src/Preset/Preset.php',
        ],
        Psr1Preset::FILES_SHOULD_DECLARE_SYMBOLS_OR_SIDE_EFFECTS     => [
            __DIR__ . '/tests/Analyser/Parallel/ParallelAnalysisNodeExtractorTest.php',
            __DIR__ . '/tests/Analyser/Parallel/MockFunctions.php',
        ],
        CodeQualityPreset::LARGE_NUMERIC_LITERALS_MUST_USE_SEPARATOR => [
            __DIR__ . '/tests',
        ],
    ])
    ->withPresets(Preset::PER(), Preset::YAGNI(), Preset::CODEQUALITY(), Preset::STABILITY())
    ->rule(
        'source.must_be_final',
        new MustBeFinalRule(layer: 'Source')
    );
