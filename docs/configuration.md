---
title: Configuration
layout: default
nav_order: 3
---

# Configuration
{: .no_toc }

StructArmed configuration is PHP code. Define layers, apply presets, skip known exceptions, and tune preset rules.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Custom Layers And Preset Overrides

```php
<?php

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\DddPreset;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->layer('Domain', 'src/Domain/')
    ->layer('Application', 'src/Application/')
    ->layer('Infrastructure', 'src/Infrastructure/')
    ->skip([
        'tests/Fixtures/',
        'var/cache/*',
        DddPreset::DOMAIN_NO_DATETIME,
        DddPreset::ENTITY_MUST_BE_FINAL => ['src/Legacy/'],
    ])
    ->withPreset(Preset::DDD())

    // Replace a rule with a different configuration.
    ->replaceRule(
        DddPreset::ENTITY_MUST_BE_FINAL,
        new MustBeFinalRule(layer: 'Domain', classNamePattern: '/Entity$|Aggregate$/')
    );
```

## Skipping Paths And Rules

Inside `skip()`, string entries skip files or directories unless they match a registered rule key.

Keyed entries skip paths for a specific rule:

```php
->skip([
    DddPreset::ENTITY_MUST_BE_FINAL => ['src/Legacy/'],
])
```

Rule key constants skip that rule entirely:

```php
->skip([
    DddPreset::DOMAIN_NO_DATETIME,
])
```

Use `skipPath()` / `skipPaths()` and `skipRule()` / `skipRules()` when you prefer explicit method names.

## Replacing Preset Rules

Use `replaceRule()` to swap a preset rule's configuration:

```php
->replaceRule(
    DddPreset::ENTITY_MUST_BE_FINAL,
    new MustBeFinalRule(layer: 'Domain', classNamePattern: '/Entity$|Aggregate$/')
)
```

`replaceRule()` throws `RuleNotFoundException` if the target key does not exist, so typos are caught immediately.

## Docblock Dependencies

By default, a class name that appears only in a docblock is not a dependency. `withDocblockDependencies()` makes StructArmed also read the class-like names in docblock types:

```php
return Architecture::define()
    ->withDocblockDependencies()
    ->layer('Application', 'src/Application/')
    ->layer('Infrastructure', 'src/Infrastructure/')
    ->ruleset([
        'Application' => [],
    ]);
```

```php
namespace App\Application;

final class ListUsers
{
    /** @return list<\App\Infrastructure\UserRecord> */
    public function __invoke(): array
    {
        return [];
    }
}
```

With the option, `ListUsers` depends on `App\Infrastructure\UserRecord` and breaks the ruleset. The name is an ordinary dependency: rulesets, dependency rules, skips, and baselines treat it like one written in code, and the violation is reported on the class as usual.

The option is off by default. `withDocblockDependencies(false)` turns it off again, and the last call wins, also across [imported config files](#importing-config-files).

**A name without a leading backslash is resolved like a class name in code**: through the `use` statement its first segment is the alias of, otherwise against the current namespace.

```php
namespace App\Application;

use App\Infrastructure\UserRecord;
use Doctrine\ORM\Mapping as ORM;

/**
 * @var UserRecord       App\Infrastructure\UserRecord
 * @var ORM\Entity       Doctrine\ORM\Mapping\Entity
 * @var Query            App\Application\Query
 * @var Query\Filter     App\Application\Query\Filter
 * @var \App\Query       App\Query
 */
```

In a file without a namespace, `Query` is the global class `Query`.

Type keywords (`int`, `list`, `class-string`, `self`, ...) are not names, and neither are the templates and type aliases declared by `@template`, `@phpstan-type`, `@phpstan-import-type`, and their `@psalm-` and variance forms in the same docblock or in the docblock of the class-like. The name is not checked for existence: a docblock that starts a description where a type belongs (`@return The user`) makes `The` a dependency in the current namespace.

**Nine type keywords are also valid class names in PHP**: `integer`, `boolean`, `double`, `resource`, `noreturn`, `scalar`, `number`, `numeric`, and `not`. How the word is written decides how it is read:

| Written as | `use` statement for a class of that name | Read as |
|---|---|---|
| `resource` (all lowercase) | none | the type keyword, not a dependency |
| `resource` (all lowercase) | `use App\Http\Resource;` | the class `App\Http\Resource` |
| `Resource`, `RESOURCE` (any uppercase letter) | none | a class in the current namespace |
| `Resource`, `RESOURCE` (any uppercase letter) | `use App\Http\Resource;` | the class `App\Http\Resource` |

`min` and `max` are read as bounds only directly inside an integer range (`int<min, max>`). Anywhere else they are class names, in any spelling: `@return Max` and `list<max>` both name a class.

**Where docblocks are read**

| Docblock of | Read |
|---|---|
| A class, interface, trait, or enum | Yes |
| A method, property, class constant, enum case, or trait `use` | Yes |
| A promoted constructor parameter | Yes |
| The members of an anonymous class | Yes |
| A named function, closure, or arrow function | No |
| A statement inside a method or function body, such as an inline `@var` | No |
| A file-level or other top-level docblock | No |

**Which annotations are read**

`@param`, `@return`, `@var`, `@property`, `@property-read`, `@property-write`, `@mixin`, `@throws`, `@extends`, `@implements`, `@use`, their `@template-extends`, `@template-implements`, and `@template-use` aliases, and these tool-specific forms:

- `@phpstan-param`, `@phpstan-return`, `@phpstan-var`, `@phpstan-property`, `@phpstan-property-read`, `@phpstan-property-write`, `@phpstan-throws`, `@phpstan-extends`, `@phpstan-implements`, `@phpstan-use`
- `@psalm-param`, `@psalm-return`, `@psalm-var`, `@psalm-property`, `@psalm-property-read`, `@psalm-property-write`

Template and type-alias declarations are read to exclude their declared names from dependencies. Their bounds, definitions, and import sources do not contribute dependencies. Every other annotation is ignored, including `@see`, `@deprecated`, and `@method`. An annotation counts only when it starts a docblock line, so one quoted in a sentence, or an inline `{@see \App\User}`, is not read.

**Which types are read**

Names are found in nullable, array, union, intersection, parenthesized, generic, `class-string`, array-shape, object-shape, callable, and conditional types, and in class-constant references (`\App\Status::ACTIVE`), on one line or several. Only the type is read, never the description after it:

```php
/**
 * @param \App\Entity\User $user Replaces \App\Legacy\User
 * @return array{'\App\Key': \App\Entity\User}|'\App\Literal'
 */
```

Both annotations yield `App\Entity\User` only: the description, the shape key, and the string literal are not types.

This dependency scanner resolves class names against the namespace and `use` imports. It does not expand templates or type aliases, or validate types. An annotation it cannot read safely, such as one with an unclosed `<` or `{`, is skipped as a whole, without a warning, and the annotations after it are still read.

**What a docblock dependency is not**

It is a dependency and a reference, nothing more. `@extends`, `@implements`, and `@use` do not make the class extend, implement, or use anything, a documented type is not a native type, and a name in a docblock never counts as an instantiation. A referenced interface or trait does count as used for [YAGNI](../presets/) rules, as a native type hint would.

Reading docblocks adds a little work to each parsed file. Unchanged files can reuse cached parsing results, although cache validation still reads their contents to compute hashes. Changing the option causes those files to be parsed again.

## Importing Config Files

Use `import()` to split a large config into per-module files:

```php
<?php

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->import(__DIR__ . '/module/Foo/structarmed.php')
    ->import(__DIR__ . '/module/Bar/structarmed.php');
```

Each imported file returns a callable that receives the root `Architecture`:

```php
<?php

// module/Foo/structarmed.php
use Boundwize\StructArmed\Architecture;

return static function (Architecture $architecture): void {
    $architecture->layer('Foo', 'module/Foo/src/');
};
```

Layer paths configured in imported files are still resolved from the project root. Imported files can import other files. Changing any imported file invalidates the analysis cache, just like changing the main config.

A file that returns a callable can also be used as the main config, for example with `--config`. It is then applied to a fresh `Architecture::define()`:

```bash
vendor/bin/structarmed analyse --config=module/Foo/structarmed.php
```

## Custom Extensions

Use [Custom Rules And Presets](../custom-rules-and-presets/) when you want to add project-specific rules or package reusable rule sets.

## Preset Constructor Parameters

```php
->withPreset(Preset::DDD(
    maxComplexity:        3,     // default: 5
    maxMethodLength:      15,    // default: 20
    enforceFinalEntities: false, // default: true
))

->withPreset(Preset::MVC(
    controllerMaxComplexity:   3,  // default: 5
    controllerMaxDependencies: 4,  // default: 5
    viewMaxComplexity:         2,  // default: 3
))

->withPreset(Preset::PSR1(
    sourcePaths: ['src/', 'tests/'], // default: read composer.json PSR-4 paths
))

->withPreset(Preset::PSR12(
    sourcePaths: ['src/', 'tests/'], // default: read composer.json PSR-4 paths
))

->withPreset(Preset::PSR15(
    sourcePaths: ['src/', 'tests/'], // default: read composer.json PSR-4 paths
))

->withPreset(Preset::PSR4(
    sourcePaths: ['src/', 'tests/'], // default: read composer.json PSR-4 paths
))

->withPreset(Preset::CODEQUALITY(
    sourcePaths: ['src/', 'tests/'], // default: read composer.json PSR-4 paths
))
```
