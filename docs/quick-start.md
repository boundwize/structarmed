---
title: Quick Start
layout: default
nav_order: 2
---

# Quick Start
{: .no_toc }

Install StructArmed as a development dependency, initialize a preset, then run the analyser.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Installation

```bash
composer require --dev boundwize/structarmed
```

## Initialize A Preset

```bash
# Defaults to --preset=psr4
vendor/bin/structarmed init

# Verify source paths match composer.json PSR-4 mappings
vendor/bin/structarmed init --preset=psr4

# Enforce basic coding standard rules
vendor/bin/structarmed init --preset=psr1

# PSR-12 extends PSR-1 with lowercase keyword constants and explicit member visibility checks
vendor/bin/structarmed init --preset=psr12

# PER Coding Style extends PSR-12 with enum, anonymous-class, and attribute checks
vendor/bin/structarmed init --preset=per

# PSR-15 middleware and request handler interface checks
vendor/bin/structarmed init --preset=psr15

# Thin controllers, model/view/service layer rules
vendor/bin/structarmed init --preset=mvc

# Layer isolation and DDD naming conventions
vendor/bin/structarmed init --preset=ddd

# Remove speculative abstractions: unimplemented interfaces, unextended abstract classes, unused traits
vendor/bin/structarmed init --preset=yagni

# Static closures and digit separators in large numeric literals
vendor/bin/structarmed init --preset=codequality

# @api class-likes kept apart from @internal ones
vendor/bin/structarmed init --preset=stability

# String-backed enum cases must not be backed by an empty string
# or a value with leading or trailing whitespace
vendor/bin/structarmed init --preset=enum

# One structural check per SOLID principle: class and interface size, final classes,
# parameter names kept by overriding methods, constructor dependency count
vendor/bin/structarmed init --preset=solid

# Measurable limits that keep methods simple: cyclomatic complexity, length,
# parameter count, nesting depth
vendor/bin/structarmed init --preset=kiss

# Enable every preset at once
vendor/bin/structarmed init --preset=all
```

The generated `structarmed.php` file lives in your project root.

To add another preset later, use `append` instead of `init`:

```bash
vendor/bin/structarmed append --preset=codequality
```

## Analyse The Project

```bash
vendor/bin/structarmed analyse
```

The American spelling is also supported:

```bash
vendor/bin/structarmed analyze
```

If violations are found, StructArmed reports each one:

<figure class="doc-screenshot">
    <img alt="StructArmed violation output" src="{{ '/assets/structarmed-showoff.svg' | relative_url }}">
</figure>

If a reported violation is marked as fixable, rerun the analyser with `--fix` to apply the available source changes automatically:

```bash
vendor/bin/structarmed analyse --fix
```

If everything passes, StructArmed prints a clean summary:

<figure class="doc-screenshot">
    <img alt="StructArmed clean analysis output" src="{{ '/assets/no-violation.svg' | relative_url }}">
</figure>

## Default Configuration

```php
<?php

// structarmed.php
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;

return Architecture::define()
    ->withPreset(Preset::PSR4());
```

## Multiple Presets

```php
->withPresets(
    Preset::PSR4(),
    Preset::PSR1(),
    Preset::PSR12(),
    Preset::PER(),
    Preset::PSR15(),
    Preset::MVC(),
    Preset::DDD(),
    Preset::CODEQUALITY(),
    Preset::YAGNI(),
    Preset::STABILITY(),
    Preset::ENUM(),
    Preset::SOLID(),
    Preset::KISS(),
)
```
