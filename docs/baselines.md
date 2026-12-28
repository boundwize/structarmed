---
title: Baselines
layout: default
nav_order: 11
---

# Baselines
{: .no_toc }

Use a baseline to adopt StructArmed gradually in an existing project without hiding new violations.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Adopting Existing Projects

Fix reported violations where practical before reaching for a baseline. If the remaining findings are too large to resolve in one pass, generate a baseline to record the known violations.

```bash
vendor/bin/structarmed analyse --generate-baseline=structarmed-baseline.php
```

Then reference it from your config:

```php
return Architecture::define()
    ->baseline('structarmed-baseline.php')
    ->withPreset(Preset::PSR4());
```

Once the baseline is configured, the path can be left out to regenerate that file from the current run:

```bash
vendor/bin/structarmed analyse --generate-baseline
```

Without a value and without a configured baseline, the command stops with `Error: Baseline path cannot be empty.`

A baseline file that exists already keeps what it holds above its `return`, like a license header or a note on the baseline. The entries themselves are written again, so a comment placed inside the array is not kept.

Running `vendor/bin/structarmed analyse` will now pass as long as no new violations are introduced.

```bash
vendor/bin/structarmed analyse

StructArmed {version} - Architecture Enforcement
================================================
Configuration: /path/to/project/structarmed.php

No violations found. (0.01s)
```

{: .important }
Baseline entries are matched against future analysis results, so existing violations stay quiet while new ones still fail the run. Treat the baseline as a migration aid for legacy findings, not as a way to silence issues you can fix now.

## Missing Baseline File

A configured baseline file that does not exist does not block the analysis for non-`json` reports. Violations are reported without baseline filtering, followed by a warning:

```text
Warning: Baseline file [structarmed-baseline.php] does not exist, violations are reported without baseline filtering.
```

The missing file alone does not change the exit code; the selected report keeps its usual exit behavior.

The `json` report cannot carry a warning without breaking its output, so with `--report=json` a missing baseline file still stops the run:

```text
Error: Baseline file [structarmed-baseline.php] does not exist.
```

## Baseline Info

A baseline goes stale once baselined violations are fixed: their entries stay in the file. StructArmed does not warn about that by default, because a baseline can be kept as is on purpose, for example when it is shared between branches. Pass `--baseline-info` to see how the configured baseline matches the current analysis:

```bash
vendor/bin/structarmed analyse --baseline-info
```

A line is printed after the report:

```text
Info: Baseline [structarmed-baseline.php]: 46 violations filtered out, 0 no longer found.
```

- `filtered out` is the number of violations the baseline kept out of the report.
- `no longer found` is the number of baselined violations the analysis did not produce anymore.

When `no longer found` is above `0`, the `Info:` prefix turns into `Warning:`, and [pruning the baseline](#pruning-a-stale-baseline) drops those entries:

```text
Warning: Baseline [structarmed-baseline.php]: 46 violations filtered out, 2 no longer found.
```

The `no longer found` count needs a full analysis. When paths are passed, as in `analyse src --baseline-info`, baselined violations of the files left out cannot be told from fixed ones, so only the `filtered out` count is printed.

Without a configured baseline the line is `Info: Baseline: not configured.`. The option does not change the exit code; [`--fail-on-stale-baseline`](#failing-on-a-stale-baseline) does.

The line is printed for the `console`, `summary`, and `github` reports. The `json` report cannot carry an extra line without breaking its output, so it carries the same numbers under a `baseline` key:

```bash
vendor/bin/structarmed analyse --report=json --baseline-info
```

```json
{
    "violations": [],
    "baseline": {
        "file": "structarmed-baseline.php",
        "filtered_out": 46,
        "no_longer_found": 2
    },
    "total": 0,
    "passed": true,
    "elapsed": 0.34
}
```

`no_longer_found` is `null` when paths are passed or no baseline is configured. `file` is also `null` without a configured baseline. The `baseline` key is included only with `--baseline-info` or `--fail-on-stale-baseline`.

The [PHPUnit extension](../phpunit-extension/#baseline-info) prints the same line through its `baseline-info` parameter.

## Failing On A Stale Baseline

To keep a baseline from filling with entries of violations that are fixed already, pass `--fail-on-stale-baseline`, for example in CI:

```bash
vendor/bin/structarmed analyse --fail-on-stale-baseline
```

The run then exits with code `1` when `no longer found` is above `0`, even without any reported violation. The option implies `--baseline-info`, so the line, or the `baseline` key of the `json` report, tells why the run failed:

```text
No violations found. (0.02s)

Warning: Baseline [structarmed-baseline.php]: 1 violation filtered out, 1 no longer found.
```

- It applies to every report type, the `github` one included, as a stale baseline has no violation to annotate.
- It needs a full analysis. When paths are passed, the `no longer found` count is unknown, and the option does not fail the run.
- A missing baseline file, or no configured baseline, has nothing stale, and the option does not fail the run. A missing baseline file still stops the `json` report with [its own error](#missing-baseline-file).
- With `--generate-baseline`, the baseline is written from the current run and nothing can be stale, so the option is ignored, like `--baseline-info`.

The [PHPUnit extension](../phpunit-extension/#failing-on-a-stale-baseline) does the same through its `fail-on-stale-baseline` parameter.

## Pruning A Stale Baseline

`--generate-baseline` rewrites the file from the current run, which also accepts every new violation into the baseline. To only drop the entries that are no longer found, pass `--prune-baseline`:

```bash
vendor/bin/structarmed analyse --prune-baseline
```

The configured baseline file is rewritten with the baselined violations the analysis still produces, and a line is printed after the report:

```text
Info: Pruned baseline [structarmed-baseline.php]: 2 violations no longer found removed.
```

- New violations are never added: they are reported, and fail the run, as usual.
- An entry with a `count` only loses the violations that are gone, for example from `'count' => 3` to `'count' => 2`.
- What the file holds above its `return`, like a license header or a note on the baseline, is kept. The entries themselves are written again, so a comment placed inside the array is not.
- A baseline with nothing to drop is left as it is written.
- The line is left out of the `json` report.
- With `--baseline-info`, the baseline line tells what the baseline held before the prune, so its `no longer found` count matches the removed one.
- With `--fail-on-stale-baseline`, a pruned baseline does not fail the run.

The option needs a baseline configured with `->baseline()` whose file exists, and a full analysis. It stops with an error when paths are passed, as baselined violations of the files left out would be dropped too, and when combined with `--generate-baseline`.

## Ignoring The Baseline

To see every violation the baseline holds back, without touching the config or the baseline file, pass `--no-baseline`:

```bash
vendor/bin/structarmed analyse --no-baseline
```

The run behaves as if no baseline was configured:

- Baselined violations are reported like any other.
- The exit code follows the [report](../cli/#reports) as usual: with violations, the `console`, `summary`, and `json` reports exit with `1`, while the `github` report still exits with `0`.
- The baseline file is neither read nor written, so a [missing baseline file](#missing-baseline-file) gives no warning, and no error with the `json` report.
- `--fix` can be combined with it.

The option stops with an error when combined with `--generate-baseline`, `--prune-baseline`, `--baseline-info`, or `--fail-on-stale-baseline`, which all need the baseline.

## Inspecting The Baseline

A baseline file grows long quickly. To see what it holds without opening it, run `inspect-baseline`:

```bash
vendor/bin/structarmed inspect-baseline
```

The command reads the baseline configured with `->baseline()` only: it runs no analysis, so it does not tell which entries are [no longer found](#baseline-info), and it never writes the baseline file.

By default the violations are grouped by rule, with the files of each rule:

```text
source.must_be_final (5 violations, 2 files)
  ✗ [src/Foo.php] (2 violations)
  ✗ [src/Bar.php] (3 violations)
ruleset.Domain (2 violations, 1 file)
  ✗ [src/Domain/Order.php] (2 violations)
```

Pass `--group` to group them another way, as `--group=file` or `--group file`:

| Group | Heading | Lines under it |
|---|---|---|
| `rule` (default) | Each rule key | The files the rule is baselined in |
| `file` | Each file | The rules baselined in the file |
| `layer` | Each layer | The rules baselined in the layer |

```bash
vendor/bin/structarmed inspect-baseline --group=layer
```

```text
Source (5 violations, 1 rule)
  ✗ [source.must_be_final] (5 violations)
(no layer) (2 violations, 1 rule)
  ✗ [source.must_be_namespaced] (2 violations)
```

- Violations are counted as the analysis counts them: an entry with a `count` stands for that many, so the headings add up to the `filtered out` plus `no longer found` counts of [`--baseline-info`](#baseline-info).
- A violation baselined without a layer is listed under `(no layer)`.

Pass `--verbose` to list the messages as well. A message that occurs several times, through a `count` or through identical entries, is printed once with its number of occurrences:

```bash
vendor/bin/structarmed inspect-baseline --verbose
```

```text
source.must_be_final (5 violations, 2 files)
  ✗ [src/Foo.php] (2 violations)
    → Class [App\Foo] must be declared final
    → Class [App\Baz] must be declared final
  ✗ [src/Bar.php] (3 violations)
    → Class [App\Bar] must be declared final (x3)
```

A relative baseline path is resolved against the project root, which `--basepath`, or `-d`, sets when the command runs from another directory. `--config` picks the config file, as for `analyse`:

```bash
vendor/bin/structarmed inspect-baseline --basepath=path/to/project
vendor/bin/structarmed inspect-baseline -d path/to/project --config=path/to/structarmed.php
```

The command exits with code `0` once the baseline is listed. A baseline without any entry is not an error either, and prints a warning:

```text
Warning: Baseline [structarmed-baseline.php] holds no violations.
```

It exits with code `1` and an `Error:` line when there is nothing it can list: no config file, no baseline configured, a baseline file that does not exist or does not return an array, an entry whose `rule`, `file` or `message` is not a string, or an unknown `--group`.

## When To Use A Baseline

Use a baseline when a legacy project has known architecture violations that cannot be fixed in one pass.

Do not use a baseline to silence new problems that can be fixed immediately.
