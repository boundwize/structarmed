<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

use Boundwize\StructArmed\Baseline\Baseline;
use Boundwize\StructArmed\Config\ConfigLoader;
use Boundwize\StructArmed\Report\ErrorLine;
use Boundwize\StructArmed\Report\WarningLine;
use Boundwize\StructArmed\Util\Path;
use InvalidArgumentException;
use RuntimeException;

use function array_keys;
use function array_sum;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_dir;
use function is_string;
use function sprintf;

use const PHP_EOL;

/**
 * Prints what the configured baseline holds, grouped by rule, file or layer.
 * It reads the config and the baseline file only: no file is scanned, no rule
 * is evaluated, and the baseline is not written.
 */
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
     * Each group, and what its violations are listed by.
     */
    private const SUBGROUPS = [
        'rule'  => 'file',
        'file'  => 'rule',
        'layer' => 'rule',
    ];

    private const NO_LAYER = '(no layer)';

    public function __construct(
        private Baseline $baseline = new Baseline()
    ) {
    }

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
                $value = $optionAndValue[1] ?? $arguments[++$i] ?? '';

                // Without `=`, an option that follows is not the value: `--group --verbose`.
                if ($value === '' || (! isset($optionAndValue[1]) && $this->isOption($value))) {
                    echo ErrorLine::render(sprintf('Option %s needs a value.', $option));

                    return 1;
                }

                $options[self::VALUE_OPTIONS[$option]] = $value;
                continue;
            }

            if (isset(self::FLAG_OPTIONS[$argument])) {
                $options[self::FLAG_OPTIONS[$argument]] = true;
                continue;
            }

            echo ErrorLine::render(sprintf('Unknown option: %s', $argument), printHelp: true);

            return 1;
        }

        $group = $options['group'] ?? 'rule';

        if (! isset(self::SUBGROUPS[$group])) {
            echo ErrorLine::render(sprintf(
                'Unknown group [%s], expected one of: %s.',
                $group,
                implode(', ', array_keys(self::SUBGROUPS))
            ));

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

        $verbose = isset($options['verbose']);

        try {
            $baselinePath = ConfigLoader::load(
                $options['config'] ?? ConfigLoader::discover($workingDirectory, $basePath)
            )->getBaseline();

            if ($baselinePath === null) {
                throw new RuntimeException('No baseline configured, set one with ->baseline().');
            }

            [$counts, $messages] = $this->aggregate(
                $this->baseline->entries($baselinePath, $basePath),
                $baselinePath,
                $group,
                $verbose
            );
        } catch (RuntimeException | InvalidArgumentException $exception) {
            echo ErrorLine::render($exception->getMessage());

            return 1;
        }

        if ($counts === []) {
            echo WarningLine::render(sprintf('Baseline [%s] holds no violations.', $baselinePath)) . PHP_EOL;

            return 0;
        }

        $this->render($counts, $messages, self::SUBGROUPS[$group], $verbose);

        return 0;
    }

    private function isOption(string $argument): bool
    {
        return isset(self::FLAG_OPTIONS[$argument]) || isset(self::VALUE_OPTIONS[explode('=', $argument, 2)[0]]);
    }

    /**
     * Counts the violations of each group and subgroup, an entry with a `count`
     * standing for that many. The messages are kept for the verbose output only,
     * once each with its number of occurrences.
     *
     * @param array<mixed, mixed> $entries
     * @param key-of<self::SUBGROUPS> $group
     * @return array{
     *     array<array-key, array<array-key, positive-int>>,
     *     array<array-key, array<array-key, array<array-key, positive-int>>>
     * }
     */
    private function aggregate(array $entries, string $baselinePath, string $group, bool $verbose): array
    {
        $counts   = [];
        $messages = [];

        foreach ($entries as $position => $entry) {
            $entry   = is_array($entry) ? $entry : [];
            $rule    = $entry['rule'] ?? null;
            $file    = $entry['file'] ?? null;
            $message = $entry['message'] ?? null;
            // A violation outside of any layer is baselined with a null layer.
            $layer = $entry['layer'] ?? self::NO_LAYER;

            if (! is_string($rule) || ! is_string($file) || ! is_string($message) || ! is_string($layer)) {
                throw new RuntimeException(sprintf(
                    'Baseline file [%s] has an invalid entry at position [#%s]: '
                    . 'rule, file and message must be strings, and layer a string or null.',
                    $baselinePath,
                    $position
                ));
            }

            $subKey = $group === 'rule' ? $file : $rule;
            $count  = $this->baseline->entryCount($entry);
            $key    = match ($group) {
                'rule'  => $rule,
                'file'  => $file,
                'layer' => $layer,
            };

            $counts[$key][$subKey] = ($counts[$key][$subKey] ?? 0) + $count;

            if ($verbose) {
                $messages[$key][$subKey][$message] = ($messages[$key][$subKey][$message] ?? 0) + $count;
            }
        }

        return [$counts, $messages];
    }

    /**
     * @param array<array-key, array<array-key, positive-int>> $counts
     * @param array<array-key, array<array-key, array<array-key, positive-int>>> $messages
     */
    private function render(array $counts, array $messages, string $subgroup, bool $verbose): void
    {
        $useColor = ColorSupport::detect();

        // A numeric rule, file, layer or message is an int as an array key.
        foreach ($counts as $key => $subCounts) {
            echo sprintf(
                '%s %s',
                ColorSupport::wrap((string) $key, '36', $useColor),
                ColorSupport::wrap(sprintf(
                    '(%s, %s)',
                    $this->quantity(array_sum($subCounts), 'violation'),
                    $this->quantity(count($subCounts), $subgroup)
                ), '32', $useColor),
            ) . PHP_EOL;

            foreach ($subCounts as $subKey => $count) {
                echo sprintf(
                    '  %s [%s] %s',
                    ColorSupport::wrap('✗', '91', $useColor),
                    ColorSupport::wrap((string) $subKey, '36', $useColor),
                    ColorSupport::wrap(sprintf('(%s)', $this->quantity($count, 'violation')), '32', $useColor),
                ) . PHP_EOL;

                if (! $verbose) {
                    continue;
                }

                foreach ($messages[$key][$subKey] as $message => $occurrences) {
                    echo '    → ' . ColorSupport::wrap((string) $message, '33', $useColor)
                        . ($occurrences > 1 ? sprintf(' (x%d)', $occurrences) : '') . PHP_EOL;
                }
            }
        }
    }

    private function quantity(int $count, string $noun): string
    {
        return sprintf('%d %s%s', $count, $noun, $count === 1 ? '' : 's');
    }
}
