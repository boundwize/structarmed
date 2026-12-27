<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

use Boundwize\StructArmed\Config\ConfigLoader;
use Boundwize\StructArmed\Report\ErrorLine;
use Boundwize\StructArmed\Report\WarningLine;
use Boundwize\StructArmed\Util\Path;
use RuntimeException;

use function count;
use function explode;
use function file_exists;
use function in_array;
use function is_array;
use function is_dir;
use function sprintf;

use const PHP_EOL;

final readonly class InspectBaselineCommand
{
    private const VALUE_OPTIONS = [
        '--config'   => 'config',
        '--basepath' => 'basepath',
        '-d'         => 'basepath',
        '--group'    => 'group',
    ];

    private const FLAG_OPTIONS = [
        '--verbose' => 'verbose',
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

            if (isset(self::FLAG_OPTIONS[$argument])) {
                $options[self::FLAG_OPTIONS[$argument]] = true;
                continue;
            }

            echo ErrorLine::render(sprintf('Unknown option: %s', $argument), printHelp: true);

            return 1;
        }

        $workingDirectory = $basePath;

        if (isset($options['basepath'])) {
            $basePath = Path::normalise(Path::resolve($options['basepath'], $workingDirectory), canonicalise: true);

            if (! is_dir($basePath)) {
                echo ErrorLine::render(sprintf('base path [%s] not found.', $options['basepath']));

                return 1;
            }
        }

        $configFile = $options['config'] ?? null;

        if ($configFile === null) {
            try {
                $configFile = ConfigLoader::discover($workingDirectory, $basePath);
            } catch (RuntimeException) {
                // error found when resolving config file
                return 1;
            }
        }

        $architecture = ConfigLoader::load($configFile);

        $baseline = $architecture->getBaseline();

        if (null === $baseline) {
            echo ErrorLine::render("No baseline configured.");

            return 1;
        }

        if (! file_exists($baseline)) {
            echo ErrorLine::render(sprintf("Baseline path [%s] not found.", $baseline));

            return 1;
        }

        $violations = $this->getViolations($baseline, $basePath);

        if (count($violations) === 0) {
            echo WarningLine::render(sprintf('No violations found into baseline path [%s]', $baseline));

            return 0;
        }

        $group    = $options['group'] ?? 'rule';
        $verbose  = $options['verbose'] ?? false;
        $useColor = ColorSupport::detect();

        $groupAllowed = ['rule', 'file', 'layer'];
        if (! in_array($group, $groupAllowed, true)) {
            echo ErrorLine::render(sprintf("Unknown group [%s]. Cannot render baseline file contents.", $group));

            return 1;
        }

        $results = [];

        $level1 = $group;

        $level2 = match ($group) {
            'rule' => 'file',
            default => 'rule',
        };

        foreach ($violations as $violation) {
            if (! isset($results[$violation[$level1]])) {
                $results[$violation[$level1]] = [];
            }
            if (! isset($results[$violation[$level1]][$violation[$level2]])) {
                $results[$violation[$level1]][$violation[$level2]] = [];
            }

            $results[$violation[$level1]][$violation[$level2]][] = $verbose ? $violation['message'] : 1;
        }

        foreach ($results as $key => $values) {
            $pluralSuffix = count($values) === 1 ? '' : 's';

            echo sprintf(
                '%s %s',
                ColorSupport::wrap($key, '36', $useColor),
                ColorSupport::wrap(sprintf('(%s %s%s)', count($values), $level2, $pluralSuffix), '32', $useColor),
            );
            echo PHP_EOL;

            foreach ($values as $id => $messages) {
                $pluralSuffix = count($messages) === 1 ? '' : 's';

                echo sprintf(
                    '  %s [%s] %s',
                    ColorSupport::wrap('✗', '91', $useColor),
                    ColorSupport::wrap($id, '36', $useColor),
                    ColorSupport::wrap(sprintf('(%s message%s)', count($messages), $pluralSuffix), '32', $useColor),
                );
                echo PHP_EOL;

                if ($verbose) {
                    /** @var string[] $messages */
                    foreach ($messages as $message) {
                        echo '    → ' . ColorSupport::wrap($message, '33', $useColor);
                        echo PHP_EOL;
                    }
                }
            }
        }

        return 0;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function getViolations(string $baselinePath, string $basePath): array
    {
        $path = Path::resolve($baselinePath, $basePath);

        if (! file_exists($path)) {
            throw new RuntimeException(sprintf('Baseline file [%s] does not exist.', $baselinePath));
        }

        /** @var array<int, array<string, string>> $violations */
        $violations = require $path;

        if (! is_array($violations)) {  // @phpstan-ignore function.alreadyNarrowedType
            throw new RuntimeException(sprintf('Baseline file [%s] must return an array.', $baselinePath));
        }

        foreach ($violations as $position => $violation) {
            foreach (['rule', 'layer', 'file', 'message'] as $key) {
                if (! isset($violation[$key])) {
                    throw new RuntimeException(
                        sprintf(
                            'Baseline file [%s] has invalid content on violation position [#%d].',
                            $baselinePath,
                            $position
                        )
                    );
                }
            }
        }

        return $violations;
    }
}
