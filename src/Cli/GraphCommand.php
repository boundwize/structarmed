<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Config\ConfigLoader;
use Boundwize\StructArmed\Report\ErrorLine;
use Boundwize\StructArmed\Util\Path;
use Boundwize\StructArmed\Util\SourceLayerName;
use InvalidArgumentException;
use RuntimeException;

use function array_keys;
use function count;
use function explode;
use function implode;
use function is_dir;
use function preg_match;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function substr;

/**
 * Prints the layers of the config and what the ruleset allows between them
 * as a Mermaid flowchart. It reads the config only: no file is scanned and no
 * rule is evaluated.
 */
final readonly class GraphCommand
{
    private const VALUE_OPTIONS = [
        '--config'   => 'config',
        '--basepath' => 'basepath',
        '-d'         => 'basepath',
    ];

    /**
     * @param list<string> $arguments
     */
    public function run(array $arguments, string $basePath): int
    {
        $options = [];
        $counter = count($arguments);

        for ($i = 0; $i < $counter; $i++) {
            $argument       = $arguments[$i];
            $optionAndValue = explode('=', $argument, 2);
            $option         = $optionAndValue[0];

            if (isset(self::VALUE_OPTIONS[$option])) {
                $options[self::VALUE_OPTIONS[$option]] = $optionAndValue[1] ?? $arguments[++$i] ?? '';
                continue;
            }

            echo ErrorLine::render(
                message: sprintf("Unknown option: %s", $argument),
                printHelp: true,
                newLine: true,
            );

            return 1;
        }

        $workingDirectory = $basePath;

        if (isset($options['basepath'])) {
            $basePath = Path::normalise(Path::resolve($options['basepath'], $workingDirectory), canonicalise: true);

            if (! is_dir($basePath)) {
                echo ErrorLine::render(
                    message: sprintf("base path [%s] not found.", $options['basepath']),
                    newLine: true,
                );

                return 1;
            }
        }

        try {
            $architecture = ConfigLoader::load(
                $options['config'] ?? ConfigLoader::discover($workingDirectory, $basePath)
            );
        } catch (RuntimeException | InvalidArgumentException $exception) {
            echo ErrorLine::render(
                message: $exception->getMessage(),
                newLine: true,
            );

            return 1;
        }

        echo $this->render($architecture);

        return 0;
    }

    private function render(Architecture $architecture): string
    {
        $ruleset  = $architecture->getRuleset();
        $layerIds = [];
        $lines    = [
            'flowchart LR',
            '    %% Box: a layer. A rounded box is a layer the ruleset does not restrict.',
            '    %% Link: the layer may depend on the other one.',
            '    %% Thick link: it may also depend on everything the other one may depend on.',
        ];

        // Each link of the ruleset: [layer, allowed layer, whether it is a `+Layer` reference].
        $links        = [];
        $rulesetNames = [];

        foreach ($ruleset as $layerName => $allowedLayers) {
            $layerName                = (string) $layerName;
            $rulesetNames[$layerName] = true;

            foreach ($allowedLayers as $allowedLayer) {
                // Only the first `+` is the reference marker, as in the analyser.
                $isReference      = str_starts_with($allowedLayer, '+');
                $allowedLayerName = $isReference ? substr($allowedLayer, 1) : $allowedLayer;

                $links[]                         = [$layerName, $allowedLayerName, $isReference];
                $rulesetNames[$allowedLayerName] = true;
            }
        }

        // Layers the ruleset names without a definition are drawn too, after the defined ones.
        $layerNames = [
            ...array_keys($architecture->getLayers()),
            ...array_keys($architecture->getLayerPatterns()),
            ...array_keys($architecture->getLayerMatchers()),
            ...array_keys($rulesetNames),
        ];

        foreach ($layerNames as $layerName) {
            // A numeric layer name is an int as an array key.
            $layerName = (string) $layerName;

            if (isset($layerIds[$layerName])) {
                continue;
            }

            // A 'Source' layer is a scan scope, not a layer of the architecture,
            // unless the ruleset names it: it is then a layer the ruleset is about.
            if (SourceLayerName::matches($layerName) && ! isset($rulesetNames[$layerName])) {
                continue;
            }

            // The name itself keeps the links readable. Anything else, a
            // lowercase Mermaid keyword such as `end` included, gets a generated id.
            $layerIds[$layerName] = preg_match('/^[A-Z][A-Za-z0-9_]*$/', $layerName) === 1
                ? $layerName
                : 'layer_' . count($layerIds);

            $lines[] = sprintf(
                isset($ruleset[$layerName]) ? '    %s["%s"]' : '    %s(["%s"])',
                $layerIds[$layerName],
                str_replace('"', '#quot;', $layerName)
            );
        }

        foreach ($links as [$layerName, $allowedLayerName, $isReference]) {
            $lines[] = sprintf(
                '    %s %s %s',
                $layerIds[$layerName],
                $isReference ? '==>' : '-->',
                $layerIds[$allowedLayerName]
            );
        }

        return implode("\n", $lines) . "\n";
    }
}
