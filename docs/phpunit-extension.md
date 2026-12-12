---
title: PHPUnit Extension
layout: default
nav_order: 9
---

# PHPUnit Extension
{: .no_toc }

Run architecture checks as part of your test suite.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Register The Extension

```xml
<!-- phpunit.xml -->
<extensions>
    <bootstrap class="Boundwize\StructArmed\PHPUnit\StructArmedExtension"/>
</extensions>
```

## Behavior

Violations cause the test run to fail before any tests execute. This makes architecture checks part of the same feedback loop as your normal PHPUnit suite.

The report printed before the PHPUnit output names the configuration file in effect as an absolute path, whether it was discovered or set with the `config` parameter:

```text
StructArmed {version} — Architecture Enforcement
================================================
Configuration: /path/to/project/structarmed.php

✅  No violations found. (0.39s)

PHPUnit 11.5.0 by Sebastian Bergmann and contributors.
```

## Disable For One Run

Set `STRUCTARMED_DISABLED` to `1` to run PHPUnit without the architecture checks:

```bash
STRUCTARMED_DISABLED=1 vendor/bin/phpunit
```

The extension remains configured in `phpunit.xml`, but it does not analyse anything for that run. Other values do not disable StructArmed.

## Colors

The report, warning lines and progress bar follow PHPUnit's own color setting: the `--colors` option, or the `colors` attribute of `phpunit.xml`:

```bash
# colors only when the terminal supports them, same as a bare --colors
vendor/bin/phpunit --colors=auto

# always colors, also when the output is piped or redirected
vendor/bin/phpunit --colors=always

# never colors
vendor/bin/phpunit --colors=never
```

In `phpunit.xml`, `colors="true"` means `auto` and `colors="false"` means `never`:

```xml
<phpunit colors="true">
```

The option wins over the attribute.

PHPUnit prints without colors by default. If you set neither the `--colors` option nor the `colors` attribute, StructArmed prints without colors too.

## Disable Progress Output

The extension shows the same progress bar as `structarmed analyse`. PHPUnit's own `--no-progress` flag hides it together with PHPUnit's test progress:

```bash
vendor/bin/phpunit --no-progress
```

To hide only the StructArmed progress bar while keeping PHPUnit's own progress output, set the `progress` parameter on the extension:

```xml
<extensions>
    <bootstrap class="Boundwize\StructArmed\PHPUnit\StructArmedExtension">
        <parameter name="progress" value="false"/>
    </bootstrap>
</extensions>
```

## Disable Cache

The extension uses the same [cache](../cache/) as `structarmed analyse`. To run the analysis without caching, like the `--no-cache` option, set the `no-cache` parameter on the extension:

```xml
<extensions>
    <bootstrap class="Boundwize\StructArmed\PHPUnit\StructArmedExtension">
        <parameter name="no-cache" value="true"/>
    </bootstrap>
</extensions>
```

StructArmed then skips file hashing and neither reads nor writes cache entries, so every PHPUnit run repeats the full analysis. The existing cache is left untouched.

## Baseline Info

To see how the configured [baseline](../baselines/#baseline-info) matches the analysis, like the `--baseline-info` option, set the `baseline-info` parameter on the extension:

```xml
<extensions>
    <bootstrap class="Boundwize\StructArmed\PHPUnit\StructArmedExtension">
        <parameter name="baseline-info" value="true"/>
    </bootstrap>
</extensions>
```

A line is printed after the report, before the PHPUnit output:

```text
Info: Baseline [structarmed-baseline.php]: 46 violations filtered out, 0 no longer found.
```

The `Info:` prefix turns into `Warning:` when `no longer found` is above `0`, and it is `Info: Baseline: not configured.` without a configured baseline. The parameter does not change whether the test run fails.

## Failing On A Stale Baseline

To fail the run when the configured [baseline](../baselines/#failing-on-a-stale-baseline) holds violations that are no longer found, like the `--fail-on-stale-baseline` option, set the `fail-on-stale-baseline` parameter on the extension:

```xml
<extensions>
    <bootstrap class="Boundwize\StructArmed\PHPUnit\StructArmedExtension">
        <parameter name="fail-on-stale-baseline" value="true"/>
    </bootstrap>
</extensions>
```

The parameter implies `baseline-info`. When `no longer found` is above `0`, the tests do not run:

```text
StructArmed found 1 baselined violation no longer found. Prune the baseline with "structarmed analyse --prune-baseline" before running tests.
```

## When To Use It

Use the extension when a project already treats PHPUnit as the main local or CI verification command. If your CI pipeline separates static analysis and tests, running `vendor/bin/structarmed analyse` as a dedicated step may be clearer.
