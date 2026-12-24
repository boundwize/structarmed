---
title: Cache
layout: default
nav_order: 10
---

# Cache
{: .no_toc }

Configure where StructArmed stores analysis cache data.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Cache Directory

StructArmed stores its analysis cache in the system temp directory by default. You can configure a project cache directory.

```php
<?php

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
    ->cacheDirectory('var/cache/structarmed')
    ->withPreset(Preset::PSR4());
```

Relative cache directories are resolved from the project root.

## Config-Specific Cache

When a config file passed with `--config` defines its own cache directory, `analyse` stores its cache in that directory:

```bash
vendor/bin/structarmed analyse --config=path/to/structarmed.php
```

To clear that cache, pass the same `--config` to the `clear-cache` command:

```bash
vendor/bin/structarmed clear-cache --config=path/to/structarmed.php
```

## Class-Based Layers And The Cache

StructArmed keeps two caches: the classes read from each file, and the final result of a run.

Layers assigned by `layerMatcher()`, and layers removed by the `excludeMatcher` of `layer()` or `layerPattern()`, are not stored with cached nodes (named classes, functions, anonymous classes, closures, and arrow functions). Whenever the analysis runs, they are worked out again, so a change to a parent class or interface is picked up even when the classes extending it are unchanged and come from the cache.

When neither the config nor any analysed file has changed, the final result is returned from the cache and the analysis, matchers included, does not run at all. As with a custom rule class, when the code of a custom matcher class changes and its file is outside the analysed paths, clear the cache once.

## Clearing Cache

There are two ways to discard cached analysis data.

The `clear-cache` command, or its `--clear-cache` alias, clears the cache and exits, without running an analysis:

```bash
vendor/bin/structarmed clear-cache
vendor/bin/structarmed --clear-cache
```

The `--clear-cache` option of `analyse` clears the cache first, then runs the analysis:

```bash
vendor/bin/structarmed analyse --clear-cache
```

## Disabling Cache

Use `--no-cache` to run analysis without caching. StructArmed skips file hashing and neither reads nor writes cache entries. Skipping this work can make analysis faster on very huge codebases.

```bash
vendor/bin/structarmed analyse --no-cache
```

{: .important }
Keep in mind that every run with `--no-cache` repeats the full analysis, so similar runs will take roughly the same amount of time. With caching enabled, later runs can reuse cached results and finish faster.

The existing cache is left untouched. `--no-cache` cannot be combined with the `--clear-cache` option of `analyse`; to clear the cache, run the `clear-cache` command separately: `vendor/bin/structarmed clear-cache`.

The [PHPUnit extension](../phpunit-extension/) supports the same behaviour through its `no-cache` parameter.
