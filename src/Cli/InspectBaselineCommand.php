<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Config\ConfigLoader;
use Boundwize\StructArmed\Report\ErrorLine;
use Boundwize\StructArmed\Report\InfoLine;
use Boundwize\StructArmed\Report\WarningLine;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Util\Path;
use InvalidArgumentException;
use RuntimeException;

use function count;
use function explode;
use function file_exists;
use function is_dir;
use function sprintf;

use const PHP_EOL;

final readonly class InspectBaselineCommand
{
    private const VALUE_OPTIONS = [
        '--config'   => 'config',
        '--basepath' => 'basepath',
        '--group'    => 'group',
    ];

    private const FLAG_OPTIONS = [
        '--verbose' => 'verbose',
    ];

    /**
     * @param list<string> $arguments
     */
    public function run(array $arguments, string $workingDirectory): int
    {
        $options = $this->resolveArguments($arguments);
        if (null === $options) {
            // error found when trying to resolve command arguments
            return 1;
        }

        $basePath = $this->resolveBasePath($workingDirectory, $options['basepath'] ?? null);
        if (null === $basePath) {
            // error found with base path
            return 1;
        }

        $architecture = $this->resolveConfiguration($workingDirectory, $basePath, $options['config'] ?? null);
        if (null === $architecture) {
            // error found when resolving config file
            return 1;
        }

        $baseline = $this->resolveBaseline($architecture);
        if (null === $baseline) {
            // error found with baseline file
            return 1;
        }

        $ruleViolationCollection = $this->getViolations($baseline);
        if ($ruleViolationCollection->isEmpty()) {
            // no violations found
            return 2;
        }

        $group    = $options['group'] ?? 'rule';
        $verbose  = $options['verbose'] ?? false;
        $useColor = ColorSupport::detect();

        $groupBy = [];

        if ('rule' === $group) {
            // summary by rule
            foreach ($ruleViolationCollection as $ruleViolation) {
                $groupBy[$ruleViolation->ruleKey][$ruleViolation->file][] = $ruleViolation->message;
            }
            $this->renderByRule($groupBy, $verbose, $useColor);

            return 0;
        }

        if ('file' === $group) {
            foreach ($ruleViolationCollection as $ruleViolation) {
                $groupBy[$ruleViolation->file][$ruleViolation->ruleKey][] = $ruleViolation->message;
            }
            $this->renderByGroup($groupBy, $verbose, $useColor);

            return 0;
        }

        if ('layer' === $group) {
            foreach ($ruleViolationCollection as $ruleViolation) {
                $groupBy[$ruleViolation->layer][$ruleViolation->ruleKey][] = $ruleViolation->message;
            }
            $this->renderByGroup($groupBy, $verbose);

            return 0;
        }

        echo ErrorLine::render(sprintf("Unknown group [%s]. Cannot render baseline file contents.", $group));
        return 1;
    }

    private function resolveArguments(array $arguments): ?array
    {
        $options = [];

        for ($i = 0; $i < count($arguments); $i++) {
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

            echo ErrorLine::render(sprintf("Unknown option: %s", $argument));
            echo PHP_EOL, PHP_EOL;
            echo Usage::render();

            return null;
        }

        return $options;
    }

    private function resolveBasePath(
        string $workingDirectory,
        ?string $basePath = null
    ): ?string {
        if (null === $basePath) {
            return $workingDirectory;
        }

        $basePath = Path::normalise(Path::resolve($basePath, $workingDirectory), canonicalise: true);

        if (! is_dir($basePath)) {
            echo ErrorLine::render(sprintf("base path [%s] not found.", $basePath));
            echo PHP_EOL;
            return null;
        }

        return $basePath;
    }

    private function resolveConfiguration(
        string $workingDirectory,
        string $basePath,
        ?string $configFile
    ): ?Architecture {
        try {
            $configFile ??= ConfigLoader::discover($workingDirectory, $basePath);
            return ConfigLoader::load($configFile);
        } catch (RuntimeException | InvalidArgumentException $exception) {
            echo ErrorLine::render($exception->getMessage());
            echo PHP_EOL;
            return null;
        }
    }

    private function resolveBaseline(Architecture $architecture): ?string
    {
        $baseline = $architecture->getBaseline();

        if (null === $baseline) {
            echo ErrorLine::render("No baseline configured.");
            echo PHP_EOL;
            return null;
        }

        if (! file_exists($baseline)) {
            echo ErrorLine::render(sprintf("Baseline path [%s] not found.", $baseline));
            echo PHP_EOL;
            return null;
        }

        return $baseline;
    }

    private function getViolations(string $baseline): RuleViolationCollection
    {
        $ruleViolationCollection = new RuleViolationCollection();

        $violations = require $baseline;

        foreach ($violations as $violation) {
            $ruleViolationCollection->add(new RuleViolation(
                message: $violation['message'],
                file: $violation['file'],
                line: $violation['line'] ?? 0,
                className: $violation['class'] ?? '',
                layer: $violation['layer'] ?? 'UNKNOWN',
                ruleKey: $violation['rule'] ?? '',
            ));
        }

        echo PHP_EOL;

        if ($ruleViolationCollection->isEmpty()) {
            echo WarningLine::render(sprintf('No violations found into baseline path [%s]', $baseline));
        } else {
            echo InfoLine::render(
                sprintf('Found %d violations into baseline path [%s]', $ruleViolationCollection->count(), $baseline)
            );
        }

        echo PHP_EOL;

        return $ruleViolationCollection;
    }

    private function renderByRule(
        array $groupBy,
        bool $verbose,
        bool $useColor
    ): void {
        foreach ($groupBy as $ruleKey => $files) {
            echo PHP_EOL;
            echo sprintf(
                '%s %s',
                ColorSupport::wrap($ruleKey, '36', $useColor),
                ColorSupport::wrap(sprintf('(%s)', count($files)), '32', $useColor),
            );
            echo PHP_EOL;

            foreach ($files as $file => $ruleMessages) {
                echo sprintf(
                    '%d %s',
                    count($ruleMessages),
                    ColorSupport::wrap($file, '32', $useColor),
                );
                echo PHP_EOL;

                if ($verbose) {
                    foreach ($ruleMessages as $ruleMessage) {
                        echo '    - ' . ColorSupport::wrap($ruleMessage, '33', $useColor);
                        echo PHP_EOL;
                    }
                }
            }
        }
    }

    private function renderByGroup(
        array $groupBy,
        bool $verbose,
        bool $useColor
    ): void {
        foreach ($groupBy as $kind => $rules) {
            echo PHP_EOL;
            echo sprintf(
                '%s %s',
                ColorSupport::wrap($kind, '36', $useColor),
                ColorSupport::wrap(sprintf('(%s)', count($rules)), '32', $useColor),
            );
            echo PHP_EOL;

            foreach ($rules as $ruleKey => $ruleMessages) {
                echo sprintf(
                    '%d %s',
                    count($ruleMessages),
                    ColorSupport::wrap($ruleKey, '32', $useColor),
                );
                echo PHP_EOL;

                if ($verbose) {
                    foreach ($ruleMessages as $ruleMessage) {
                        echo '    - ' . ColorSupport::wrap($ruleMessage, '33', $useColor);
                        echo PHP_EOL;
                    }
                }
            }
        }
    }
}
