<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

final class Usage
{
    public static function render(): string
    {
        return <<<'TXT'
Usage:
  structarmed --version
  structarmed [command] -h|--help
  structarmed init [--preset=ddd|mvc|psr4|psr1|psr12|per|psr15|yagni|codequality|stability|enum|solid|kiss|all]
  structarmed append --preset=ddd|mvc|psr4|psr1|psr12|per|psr15|yagni|codequality|stability|enum|solid|kiss|all
    [--config=path/to/structarmed.php]
  structarmed analyse|analyze [path ...] [--config=path/to/structarmed.php]
    [-d|--basepath=path/to/project] [--report=console|json|github|summary] [--summary]
    [--no-progress] [--clear-cache] [--no-cache] [--disable-parallel] [--fix]
    [--generate-baseline[=structarmed-baseline.php]] [--baseline-info]
    [--fail-on-stale-baseline] [--prune-baseline] [--no-baseline]
  structarmed inspect-baseline [--config=path/to/structarmed.php] [-d|--basepath=path/to/project]
    [--group=file|layer|rule] [--verbose]
  structarmed graph [--config=path/to/structarmed.php] [-d|--basepath=path/to/project]
  structarmed clear-cache|--clear-cache [--config=path/to/structarmed.php] [-d|--basepath=path/to/project]

TXT;
    }
}
