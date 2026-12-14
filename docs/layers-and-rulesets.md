---
title: Layers And Rulesets
layout: default
nav_order: 4
---

# Layers And Rulesets
{: .no_toc }

Layers tell StructArmed where classes belong. Rulesets tell StructArmed which layer dependencies are allowed.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Path-Based Layers

Each class is assigned a layer based on which registered `layer()` path its file falls under. No class attributes are needed.

```php
// Files under src/Domain/ resolve to layer 'Domain'.
->layer('Domain', 'src/Domain/')

// Files under src/Application/ resolve to layer 'Application'.
->layer('Application', 'src/Application/')

// Files under src/Infrastructure/ resolve to layer 'Infrastructure'.
->layer('Infrastructure', 'src/Infrastructure/')
```

### Multiple Layer Paths

You can assign a layer using multiple paths.

```php
return Architecture::define()
    ->layer('Service', [
        'src/Service/',
        'src/Application/Service/',
    ]);
```

### Excluding A Nested Path From A Layer

A path layer owns everything under its path. When a nested directory is registered as its own layer, its classes belong to **both** layers: rules targeting the parent layer still apply to them, and the ruleset treats parent-to-child dependencies as same-layer.

An optional third argument carves the nested directory out of the parent layer:

```php
// Files under src/Logger/Factory/ resolve to 'Factory' only, not 'Logger'.
->layer('Logger',  'src/Logger/', 'src/Logger/Factory/')
->layer('Factory', 'src/Logger/Factory/')
```

Use an array of exclude paths when several nested directories should be omitted from the same parent layer.

```php
->layer('Logger', 'src/Logger/', [
    'src/Logger/Factory/',
    'src/Logger/Formatter/',
])
```

With the configuration above, files such as `src/Logger/FileLogger.php` still resolve to `Logger`, while files under `src/Logger/Factory/` and `src/Logger/Formatter/` do not.

Excluding only removes the files from that one layer: they still resolve to any other `layer()` whose path covers them (including `Source`) and to any matching `layerPattern()` or `layerMatcher()`. When nothing else matches, they resolve to no layer.

## Namespace-Based Layers

When your architecture is expressed through namespace conventions rather than directory structure, use `layerPattern()` to resolve layers by matching the fully-qualified class name against a regex.

```php
return Architecture::define()
    ->layerPattern('API',    '/^App\\\\API\\\\.*$/')
    ->layerPattern('HTTP',   '/^App\\\\HTTP\\\\.*$/')
    ->layerPattern('Router', '/^App\\\\Router\\\\.*$/');
```

### Multiple Layer Patterns

You can assign a layer using multiple regexes.

```php
return Architecture::define()
    ->layerPattern('Service', [
        '/^App\\\\Service\\\\.*$/',
        '/^App\\\\Application\\\\.*Service$/',
    ]);
```

### Excluding From Layer Patterns

An optional third argument excludes classes whose FQN matches one or more regexes, even when the layer pattern matches.

Use a single exclude regex when one class or namespace branch should not belong to a broader layer. In this example, `App\HTTP\URI` matches the broad HTTP pattern, but it is excluded from `HTTP` and then registered as its own `URI` layer.

```php
// HTTP layer: includes everything under App\HTTP\, except App\HTTP\URI.
->layerPattern('HTTP', '/^App\\\\HTTP\\\\.*$/', '/^App\\\\HTTP\\\\URI$/')
->layerPattern('URI',  '/^App\\\\HTTP\\\\URI$/')
```

Use an array of exclude regexes when several class-name patterns should be omitted from the same broad layer.

```php
->layerPattern('HTTP', '/^App\\\\HTTP\\\\.*$/', [
    '/Exception$/',
    '/^App\\\\HTTP\\\\URI$/',
])
```

With the configuration above, classes such as `App\HTTP\Request` still resolve to `HTTP`, while `App\HTTP\RequestException` and `App\HTTP\URI` do not.

## Class-Based Layers

When a layer is defined by what a class is rather than where it lives, such as every Eloquent model or every console command spread across module directories, use `layerMatcher()`. It takes a layer name and a `Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface`.

`AncestorMatcher` matches every class-like that extends the given class or implements the given interface, directly or through its parents:

```php
<?php

use App\Repository\RepositoryInterface;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\LayerMatcher\Matchers\AncestorMatcher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

return Architecture::define()
    ->layer('Source', 'app/')
    ->layerMatcher('Model', new AncestorMatcher(Model::class))
    ->layerMatcher('Command', new AncestorMatcher(Command::class))
    ->layerMatcher('Repository', new AncestorMatcher(RepositoryInterface::class));
```

With the configuration above:

- `class User extends Model` resolves to `Model`, and so does `class Admin extends User`.
- `class UserRepository implements RepositoryInterface` resolves to `Repository`, and so do a class extending `UserRepository` and an interface extending `RepositoryInterface`.
- `RepositoryInterface` itself does not: the ancestor is not its own descendant. To put it in the layer too, register the same layer name with `layerPattern('Repository', '/^App\\\\Repository\\\\RepositoryInterface$/')`.

Pass several names when one layer has more than one base class or interface. A class-like matches when it descends from any of them:

```php
->layerMatcher('Model', new AncestorMatcher(Model::class, Pivot::class))
```

The parent chain is read from the scanned files. No class is loaded and no Reflection is used, so `Model::class` in the config is only a name. A parent declared outside the scanned paths, such as a vendor class, is known by name, but what it extends in turn is not: `class Trend extends Laravel\Nova\Metrics\Trend` matches `new AncestorMatcher(Trend::class)`, not `new AncestorMatcher(Metric::class)`.

`AttributeMatcher` matches every class-like whose declaration carries the given attribute. It suits a marker such as `#[Exported]`, where a class carrying it joins a shared "public API" layer every module may depend on:

```php
<?php

use App\Support\Modules\Exported;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\LayerMatcher\Matchers\AttributeMatcher;

return Architecture::define()
    ->layer('Course', 'app/Modules/Course/')
    ->layer('Billing', 'app/Modules/Billing/')
    ->layerMatcher('Exports', new AttributeMatcher(Exported::class))
    ->ruleset([
        'Exports' => ['Course', 'Billing'],
        'Course'  => ['Exports'],
        'Billing' => ['Exports'],
    ]);
```

With the configuration above:

- `#[Exported] final class CourseApi` under `app/Modules/Course/` resolves to `Exports`, so `Billing` may depend on it. It still is in `Course`, see [How Matched Layers Combine With Other Layers](#how-matched-layers-combine-with-other-layers).
- `final class CourseService` under the same directory stays in `Course`, and `Billing` may not depend on it.
- `class InternalCourseApi extends CourseApi` does not match: PHP does not inherit attributes. An attribute on a method, property, or constant does not count either.

Like `AncestorMatcher`, it takes several names and matches when the class-like carries any of them. The attributes are read from the scanned files as names, so the attribute class itself may live outside the scanned paths. `$classNode->hasAttribute(Exported::class)` gives the same check to a custom matcher or rule.

Matchers see named classes, interfaces, traits, and enums. Functions, closures, and anonymous classes keep their path-based layers.

### How Matched Layers Combine With Other Layers

A class keeps the path-based and pattern-based layers it already has, and a matched layer is added in front of them:

- The matched layer becomes the primary layer, the one a ruleset and `$classNode->layer` use. A class under `->layer('Billing', 'app/Billing/')` that extends `Model` has the primary layer `Model` and still is in `Billing`.
- When several matchers match, the one registered first gives the primary layer.
- Registering a name again replaces its matcher. A name may be shared with `layer()` or `layerPattern()`; the class is then in the layer when any of them matches.
- `Source` is reserved for the path-based source layer and cannot be used as a matcher layer name.

### Inheritance-Based Constraints

Matched layers work with rulesets and layer rules like any other layer:

```php
return Architecture::define()
    ->layerMatcher('Model', new AncestorMatcher(Model::class))
    ->layerMatcher('Command', new AncestorMatcher(Command::class))
    ->layerMatcher('Repository', new AncestorMatcher(RepositoryInterface::class))
    ->ruleset([
        'Model'      => [],             // Models may not depend on commands or repositories.
        'Repository' => ['Model'],      // Repositories may only depend on models.
        'Command'    => ['Repository'], // Commands go through repositories.
    ]);
```

Here the `Source` layer is left to the `composer.json` PSR-4 paths, so a class no matcher matches stays outside the ruleset and may be depended on freely. With an explicit `->layer('Source', 'app/')`, `Source` is a layer of the ruleset like any other: a model depending on a plain class under `app/` is then a violation unless `Model` allows `Source`.

### Writing A Custom Matcher

Implement `LayerMatcherInterface` to match on anything a `ClassNode` records:

```php
<?php

namespace App\Architecture;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;

final class FinalHandlerMatcher implements LayerMatcherInterface
{
    public function matches(ClassNode $classNode): bool
    {
        return $classNode->isFinal && $classNode->nameEndsWith('Handler');
    }
}
```

```php
->layerMatcher('Handler', new FinalHandlerMatcher())
```

A matcher runs once per class whenever the analysis runs, after the parent chain of every scanned class is resolved, so `extendsClass()` and `implementsInterface()` see transitive parents. Matched layers are never stored with the cached classes: when an ancestor changes, its unchanged descendants move to the right layer on the next analysis. See [Class-Based Layers And The Cache](../cache/#class-based-layers-and-the-cache).

A matcher can rely on what is read from the class's own file, plus the parent chain:

- its name, file, and kind (`isInterface`, `isTrait`, `isEnum`, `isAbstract`, `isFinal`, `isReadonly`);
- `extends`, `implements`, `interfaceExtends`, `traits`, and the transitive `parentClasses` and `parentInterfaces`;
- its methods, constants, properties, enum cases, and dependencies;
- `isApi` and `isInternal`;
- its path-based and pattern-based layers. Layers from other matchers are not assigned yet.

It must not rely on what is worked out later or only for certain rules: the usage flags (`isExtended`, `isImplemented`, `isReferenced`, `isInstantiated`) are still `false`, `signatures` is filled only when a signature-aware rule is registered, and `functionCalls` may still hold unresolved namespace fallbacks.

A custom [preset](../custom-rules-and-presets/#custom-presets) can register matchers through the same `layerMatcher()` call inside `apply()`.

## Declarative Rulesets

Once layers are defined, declare which layers each layer is allowed to depend on. Any dependency that resolves to a layer outside the allowed list is a violation.

```php
return Architecture::define()
    ->layerPattern('API',      '/^App\\\\API\\\\.*$/')
    ->layerPattern('HTTP',     '/^App\\\\HTTP\\\\.*$/')
    ->layerPattern('Database', '/^App\\\\Database\\\\.*$/')
    ->ruleset([
        'API'      => ['HTTP'],     // API may only depend on HTTP.
        'HTTP'     => ['Database'], // HTTP may only depend on Database.
        'Database' => [],           // Database may not depend on any layer.
    ]);
```

Layers absent from the ruleset keys are not checked. Dependencies on external, non-registered classes are always allowed.

Same-layer dependencies are always allowed regardless of the ruleset.

### Inheriting Allowed Layers

Use the `+` prefix to merge a layer's allowed dependencies into another layer's allowed list.

```php
->ruleset([
    'API'        => ['Format'],
    'Controller' => ['Validation'],
    'RESTful'    => ['+API', '+Controller'],
])
```

Each `+LayerName` entry expands to that layer itself plus all layers it is allowed to depend on.

```diff
-'RESTful' => ['API', 'Format', 'Controller', 'Validation'],
+'RESTful' => ['+API', '+Controller'],
```

When the allowed layers of `API` or `Controller` change, `RESTful` picks them up automatically. Unknown `+` references expand to nothing silently.

### Skipping Class-Level Violations

When a specific class-to-class dependency is a known exception, suppress it without disabling the whole layer rule.

```php
->skipClassViolation('App\\HTTP\\ResponseTrait', [
    'App\\Pager\\PagerInterface',
])
->skipClassViolation('App\\Log\\ChromeLoggerHandler', 'App\\HTTP\\ResponseInterface')
```

The first argument is the fully-qualified violating class name. The second argument is one or more dependency FQNs to ignore for that class.

### Excluding Paths From Ruleset Checks Only

Test files often cross layer boundaries by design. Use `skipPathsForRuleset()` to exclude paths from ruleset evaluation while still scanning them for all other rules, such as PSR-4 namespace checks.

```php
return Architecture::define()
    ->withPresets(Preset::PSR4())
    ->layerPattern('HTTP',     '/^App\\\\HTTP\\\\.*$/')
    ->layerPattern('Database', '/^App\\\\Database\\\\.*$/')
    ->ruleset(['HTTP' => [], 'Database' => ['HTTP']])
    ->skipPathsForRuleset(['*tests*', '*fixtures*']);
```

This is different from `skipPaths()` and `skipPath()`, which exclude files from all analysis.
