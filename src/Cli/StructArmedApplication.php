<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

use Boundwize\StructArmed\Analyser\Parallel\AnalysisNodeWorker;
use Boundwize\StructArmed\Report\ErrorLine;
use Boundwize\StructArmed\Util\Path;
use Boundwize\StructArmed\Version;

use function array_slice;
use function array_values;
use function file_exists;
use function file_get_contents;
use function getcwd;
use function in_array;
use function sprintf;
use function unserialize;

final readonly class StructArmedApplication
{
    private const COMMANDS = [
        'init',
        'append',
        'analyse',
        'analyze',
        'inspect-baseline',
        'graph',
        'clear-cache',
        '--clear-cache',
        '--version',
        '-V',
        '--help',
        '-h',
    ];

    /**
     * @param list<string> $argv
     */
    public function run(array $argv, ?string $basePath = null): int
    {
        $basePath ??= (string) getcwd();
        $arguments = array_slice($argv, 1);
        $command   = $arguments[0] ?? null;

        if ($command === '--internal-worker') {
            return AnalysisNodeWorker::run(unserialize((string) file_get_contents($argv[2] ?? '')), $argv[3] ?? '');
        }

        // Options may precede the command: `structarmed --basepath=../../ clear-cache`.
        foreach ($arguments as $index => $argument) {
            if (in_array($argument, self::COMMANDS, true)) {
                $command = $argument;
                unset($arguments[$index]);
                break;
            }
        }

        $arguments = array_values($arguments);

        if (in_array($command, ['--version', '-V'], true)) {
            echo sprintf("StructArmed %s\n", Version::current());

            return 0;
        }

        // A help option may follow the command: `structarmed analyse --help`. A file or directory
        // named `-h` or `--help` is a path to analyse instead of a request for help.
        foreach ($arguments as $argument) {
            if (in_array($argument, ['--help', '-h'], true) && ! file_exists(Path::resolve($argument, $basePath))) {
                $command = $argument;
                break;
            }
        }

        if (in_array($command, [null, '--help', '-h'], true)) {
            return (new HelpCommand())->run();
        }

        if ($command === 'init') {
            return (new InitCommand())->run($arguments, $basePath);
        }

        if ($command === 'append') {
            return (new AppendCommand())->run($arguments, $basePath);
        }

        if (in_array($command, ['clear-cache', '--clear-cache'], true)) {
            return (new ClearCacheCommand())->run($arguments, $basePath);
        }

        if ($command === 'inspect-baseline') {
            return (new InspectBaselineCommand())->run($arguments, $basePath);
        }

        if ($command === 'graph') {
            return (new GraphCommand())->run($arguments, $basePath);
        }

        if (in_array($command, ['analyse', 'analyze'], true)) {
            return (new AnalyseCommand())->run($arguments, $basePath);
        }

        echo ErrorLine::render(sprintf('Unknown command: %s', $command), printHelp: true);

        return 1;
    }
}
