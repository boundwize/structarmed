---
title: CLI
layout: default
nav_order: 8
---

# CLI
{: .no_toc }

StructArmed provides commands for initialization, analysis, reports, the layer dependency graph, baselines and their inspection, help, and version output.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Init Commands

```bash
vendor/bin/structarmed init
vendor/bin/structarmed init --preset=psr4
vendor/bin/structarmed init --preset=psr1
vendor/bin/structarmed init --preset=psr12
vendor/bin/structarmed init --preset=per
vendor/bin/structarmed init --preset=psr15
vendor/bin/structarmed init --preset=mvc
vendor/bin/structarmed init --preset=ddd
vendor/bin/structarmed init --preset=yagni
vendor/bin/structarmed init --preset=codequality
vendor/bin/structarmed init --preset=stability
vendor/bin/structarmed init --preset=enum
vendor/bin/structarmed init --preset=solid
vendor/bin/structarmed init --preset=kiss
vendor/bin/structarmed init --preset=all
```

`init` only creates a new config file. When `structarmed.php` or `structarmed.dist.php` already exists, it leaves the file untouched and points to `append`.

## Append Commands

Add a preset to the existing config file:

```bash
vendor/bin/structarmed append --preset=codequality
vendor/bin/structarmed append --preset=solid
vendor/bin/structarmed append --preset=kiss
vendor/bin/structarmed append --preset=all
```

`append` adds a `->withPreset(...)` call at the end of the returned `Architecture` chain and leaves the rest of the file as is. Presets that the config already enables are skipped, so `--preset=all` adds only the missing ones.

`append` looks for `structarmed.php` or `structarmed.dist.php` in the current directory. Use `--config` when the config file lives elsewhere:

```bash
vendor/bin/structarmed append --preset=solid --config=.github/linters/structarmed.dist.php
```

## Analyse Commands

```bash
# Analyse with default config discovery.
vendor/bin/structarmed analyse
vendor/bin/structarmed analyze

# Analyse only specific paths.
vendor/bin/structarmed analyse src
vendor/bin/structarmed analyze src tests

# Custom config path.
vendor/bin/structarmed analyse --config=path/to/structarmed.php
vendor/bin/structarmed analyze --config=path/to/structarmed.php
```

## Base Path

The project root defaults to the directory the command runs in. Pass `--basepath` when StructArmed is installed somewhere else, for example in a `tools/structarmed` directory with its own `composer.json`:

```text
composer.json
src/
tests/
tools/
└── structarmed/
    ├── composer.json
    ├── structarmed.php
    └── vendor/
```

```bash
cd tools/structarmed
vendor/bin/structarmed analyse --basepath=../../
```

`-d` is a short alias for `--basepath`:

```bash
vendor/bin/structarmed analyse -d ../../
```

Everything relative to the project root now resolves against the base path: layer paths such as `->layer('Config', 'src/ConfigProvider.php')`, scan paths given on the command line, the `composer.json` read by the composer rules and PSR-4 layers, the cache directory, and baseline paths. The config file is discovered in the current directory first, then in the base path; `--config` keeps pointing to a path relative to the current directory.

The `clear-cache` command accepts the same option, so the cache of a project analysed through `--basepath` is cleared with:

```bash
vendor/bin/structarmed clear-cache --basepath=../../
```

Options may be given before or after the command.

## Auto-Fix Violations

Use `--fix` to automatically apply fixes for violations produced by rules that implement `Boundwize\StructArmed\Rule\FixableInterface`.

```bash
# Apply available fixes, then print the updated report.
vendor/bin/structarmed analyse --fix

# Fix only a subset of paths.
vendor/bin/structarmed analyze src --fix
```

When a violation is fixable, the console report adds a hint telling you to rerun the command with `--fix`. Rules that do not implement `FixableInterface` are still reported, but are skipped by the fixer pass.

## Reports

The `console`, `summary`, and `github` reports print the configuration file in effect as an absolute path below the heading, so a discovered config or a relative `--config` value is easy to verify:

```text
StructArmed {version} — Architecture Enforcement
================================================
Configuration: /path/to/project/structarmed.php
```

```bash
# Console output is the default.
vendor/bin/structarmed analyse

# JSON output for CI tools.
vendor/bin/structarmed analyse --report=json
vendor/bin/structarmed analyze --report=json

# GitHub Actions annotations.
vendor/bin/structarmed analyse --report=github

# Number of violations per rule.
vendor/bin/structarmed analyse --report=summary
```

The `github` report prints one `::error file=...,line=...,title=...::message` workflow command per violation, so GitHub Actions shows each violation inline on the pull request. File paths are relative to `GITHUB_WORKSPACE` (the repository root) when it is set, so annotations still attach when `--basepath` points at a sub directory; otherwise they are relative to the project root. The console report follows the workflow commands, so an annotation's "View details" link lands on a readable job log.

The `github` report exits with `0` for reported violations: they surface as annotations instead of failing the job. Command errors and [`--fail-on-stale-baseline`](../baselines/#failing-on-a-stale-baseline) can still produce exit code `1`. Use the `console`, `summary`, or `json` report when violations must fail the job.

The `summary` report prints the number of violations per rule instead of every violation, most violated rule first:

```text
Rule                                   Count
────────────────────────────────────────────
source.must_declare_method_visibility     12
layer.may_not_depend_on                    3
────────────────────────────────────────────
15 violations found in 2 rules  •  0.34s
```

It exits with `1` when violations are found, like the `console` report. Without violations the table holds a single `(none)` row with a count of `0`.

Pass `--summary` to keep the full report and add the counts to it:

```bash
vendor/bin/structarmed analyse --summary
vendor/bin/structarmed analyse --report=github --summary
vendor/bin/structarmed analyse --report=json --summary
```

The `console` and `github` reports then end with the same table, after the list of violations. The `json` report carries the counts under a `summary` key:

```json
{
    "violations": [
        {
            "rule": "source.must_declare_method_visibility",
            "message": "Method [App\\Service::run()] must declare an explicit visibility (public, protected, or private)",
            "file": "/project/src/Service.php",
            "line": 8,
            "class": "App\\Service",
            "layer": "Source",
            "fixable": true,
            "method": "run"
        }
    ],
    "summary": {
        "source.must_declare_method_visibility": 1
    },
    "total": 1,
    "passed": false,
    "elapsed": 0.34
}
```

## Graph Command

`graph` prints the layers of the config and what the [ruleset](../layers-and-rulesets/#declarative-rulesets) allows between them, as a [Mermaid](https://mermaid.js.org/) flowchart ready for an architecture document or a pull request description:

```bash
vendor/bin/structarmed graph
vendor/bin/structarmed graph > layers.mmd

# With an explicit config file or project root.
vendor/bin/structarmed graph --config=path/to/structarmed.php
vendor/bin/structarmed graph --basepath=path/to/project
```

For this config:

```php
return Architecture::define()
    ->layer('Http', 'src/Http/')
    ->layer('Application', 'src/Application/')
    ->layer('Domain', 'src/Domain/')
    ->layer('Shared', 'src/Shared/')
    ->ruleset([
        'Http'        => ['+Application'],
        'Application' => ['Domain'],
        'Domain'      => [],
    ]);
```

it prints:

```text
flowchart LR
    %% Box: a layer. A rounded box is a layer the ruleset does not restrict.
    %% Link: the layer may depend on the other one.
    %% Thick link: it may also depend on everything the other one may depend on.
    Http["Http"]
    Application["Application"]
    Domain["Domain"]
    Shared(["Shared"])
    Http ==> Application
    Application --> Domain
```

- **Boxes** are the layers of the config, followed by the layers only the ruleset names. A layer the ruleset does not list may depend on anything, and is drawn rounded. The `Source` layers are left out, as they are scan scopes and not layers of the architecture, unless the ruleset names them.
- **Links** are the dependencies the ruleset allows. A `+Layer` entry, which also allows [everything that layer may depend on](../layers-and-rulesets/#inheriting-allowed-layers), is a thick link.
- A layer name that Mermaid cannot take as an id, such as one with a space or the keyword `end`, gets a generated id (`layer_3`) and keeps its name as the label.

The command reads the config only: it scans no file, evaluates no rule, and does not tell which dependencies the code really has. Use `analyse` to find the ones that break the ruleset.

## Baseline Commands

```bash
# Record the current violations in a baseline file.
vendor/bin/structarmed analyse --generate-baseline=structarmed-baseline.php

# Regenerate the baseline file configured with ->baseline().
vendor/bin/structarmed analyse --generate-baseline

# Show how the configured baseline matches the current analysis.
vendor/bin/structarmed analyse --baseline-info

# Fail the run when baselined violations are no longer found.
vendor/bin/structarmed analyse --fail-on-stale-baseline

# Drop the baselined violations that are no longer found, without adding new ones.
vendor/bin/structarmed analyse --prune-baseline

# Report every violation, leaving the configured baseline out for this run.
vendor/bin/structarmed analyse --no-baseline

# List what the configured baseline holds, by rule (the default), file, or layer.
vendor/bin/structarmed inspect-baseline
vendor/bin/structarmed inspect-baseline --group=file
vendor/bin/structarmed inspect-baseline --group=layer

# List the messages too.
vendor/bin/structarmed inspect-baseline --verbose
```

`inspect-baseline` reads the baseline configured with `->baseline()` without running an analysis or writing the file:

```text
source.must_be_final (5 violations, 2 files)
  ✗ [src/Foo.php] (2 violations)
  ✗ [src/Bar.php] (3 violations)
```

| Option | Description |
|---|---|
| `--group=rule\|file\|layer` | What the violations are grouped by: `rule` (the default) lists the files of each rule, `file` the rules of each file, and `layer` the rules of each layer. `--group layer` works too. |
| `--verbose` | Lists the messages under each line, a repeated one once with its number of occurrences, as in `(x3)`. |
| `--config=path/to/structarmed.php` | The config file to read the baseline path from. |
| `-d`, `--basepath=path/to/project` | The project root a relative baseline path is resolved against. |

See [Baselines](../baselines/#inspecting-the-baseline) for details.

## Progress Output

The `console` and `summary` reports show a progress bar on stderr while files are parsed. Disable it for CI logs or when piping output:

```bash
vendor/bin/structarmed analyse --no-progress
```

The `json` and `github` reports never show a progress bar.

## Parallel Processing

Parallel processing is enabled by default when more than one worker is available and PHP provides `proc_open`; otherwise analysis runs sequentially. Disable parallel processing when debugging worker issues.

```bash
vendor/bin/structarmed analyse --disable-parallel
```

## Help Commands

```bash
vendor/bin/structarmed --help
vendor/bin/structarmed -h
```

`--help` and `-h` print the usage after a command as well:

```bash
vendor/bin/structarmed analyse --help
vendor/bin/structarmed init -h
```

A file or directory named `-h` or `--help` in the current directory is a path to analyse, so `analyse -h` takes it as a scan path instead of printing the usage.

## Version Commands

```bash
vendor/bin/structarmed --version
vendor/bin/structarmed -V
```
