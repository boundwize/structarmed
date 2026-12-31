---
title: Layers And Rulesets
layout: default
nav_order: 4
---

# Layers And Rulesets
{: .no_toc }

A layer is a named collection of code. The same class or function can belong to several layers. Rulesets tell StructArmed which layer dependencies are allowed.

A layer is defined by path, by name, or by a matcher that inspects a declaration:

| Defined by | Method | A class is in the layer when | Functions, closures, and anonymous classes |
|---|---|---|---|
| Path | `layer()` | its file is under one of the layer's paths | Included, by their file |
| Name | `layerPattern()` | its fully-qualified name matches one of the layer's regexes | Included, by [the name they are matched by](#functions-closures-and-anonymous-classes-in-layer-patterns) |
| Declaration | `layerMatcher()` | the layer's matcher accepts it, such as by a parent class or an attribute | Included when the matcher implements the corresponding [node interface](#matching-functions-and-anonymous-scopes) |

## Contents
{: .no_toc }

1. TOC
{:toc}

## Path-Based Layers

A class is in a path-based layer when its file falls under a path registered with `layer()`. Nothing has to be added to the class itself.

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

### Excluding Matched Classes From A Layer

A path layer can also leave out code by what it is. The `excludeMatcher` argument takes the same matchers as [`layerMatcher()`](#class-based-layers), and removes every class or function it matches from that path layer:

```php
<?php

use App\Support\Modules\Exported;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\LayerMatcher\Matchers\AttributeMatcher;

return Architecture::define()
    ->layerMatcher('Exports', new AttributeMatcher(Exported::class))
    ->layer('Course', 'app/Modules/Course/', excludeMatcher: new AttributeMatcher(Exported::class));
```

With the configuration above:

- `#[Exported] class CourseApi` under `app/Modules/Course/` is in `Exports` only, no longer in `Course`.
- `final class CourseService` under the same directory stays in `Course`.
- `class InternalCourseApi extends CourseApi` stays in `Course` too: PHP does not inherit attributes.

Only the membership of that one `layer()` is removed. The class or function keeps every other layer, including a `layerPattern()` or `layerMatcher()` registered under the same name, and its primary layer is worked out again among the layers that remain. When none remains, it resolves to no layer. The matcher is only asked about code that is in a layer of that name, and only about the node kinds it supports.

`excludeMatcher` combines with the exclude paths, and like them it is not supported for the `Source` layer:

```php
->layer(
    'Course',
    'app/Modules/Course/',
    excludePath: 'app/Modules/Course/Legacy/',
    excludeMatcher: new AttributeMatcher(Exported::class),
)
```

To exclude by more than one matcher, pass a list. A class or function leaves the layer as soon as one of the matchers matches it:

```php
->layer('Course', 'app/Modules/Course/', excludeMatcher: [
    new AttributeMatcher(Exported::class),
    new AncestorMatcher(ApiContract::class),
])
```

[`layerPattern()`](#excluding-from-layer-patterns) accepts `excludeMatcher` the same way, a single matcher or a list, and removes the pattern-based membership.

## Namespace-Based Layers

When your architecture is expressed through namespace conventions rather than directory structure, use `layerPattern()` to resolve layers by matching the fully-qualified name of a class or function against a regex.

```php
return Architecture::define()
    ->layerPattern('API',    '/^App\\\\API\\\\.*$/')
    ->layerPattern('HTTP',   '/^App\\\\HTTP\\\\.*$/')
    ->layerPattern('Router', '/^App\\\\Router\\\\.*$/');
```

### Functions, Closures, And Anonymous Classes In Layer Patterns

A layer pattern is not limited to classes. Each kind of code is matched by a name:

| Code | Name the regex is matched against |
|---|---|
| Class, interface, trait, or enum | Its fully-qualified name |
| Named function | Its fully-qualified name, such as `App\Billing\send_invoice` |
| Closure, arrow function, or anonymous class | The name of the class it is declared in, otherwise of the named function it is declared in |
| Closure, arrow function, or anonymous class at file level | An empty name, so it is in no pattern-based layer unless the regex matches an empty string |

With `->layerPattern('Billing', '/^App\\\\Billing\\\\.*$/')`:

```php
namespace App\Billing;

// In Billing, and so is the closure it returns.
function send_invoice(): callable
{
    return static function (): void {
    };
}

final class Invoice
{
    public function run(): callable
    {
        // In Billing: declared in App\Billing\Invoice.
        return static fn (): bool => true;
    }
}

// Not in Billing: declared at file level.
$callback = static function (): void {
};
```

A pattern written for a class suffix also matches a function whose name ends the same way: `'/Handler$/'` matches the class `App\InvoiceHandler` and the function `App\invoiceHandler`.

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

`layerPattern()` also takes `excludeMatcher`, which works as it does for a path layer: see [Excluding Matched Classes From A Layer](#excluding-matched-classes-from-a-layer).

```php
->layerPattern('HTTP', '/^App\\\\HTTP\\\\.*$/', excludeMatcher: new AttributeMatcher(Exported::class))
```

## Class-Based Layers

When a layer is defined by what a class is rather than where it lives, such as every Eloquent model or every console command spread across module directories, use `layerMatcher()`. For named class-likes, pass a layer name and a `Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface`; [other matcher interfaces](#matching-functions-and-anonymous-scopes) support functions and anonymous scopes.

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

The parent chain is read from the scanned files. No class is loaded and no Reflection is used, so `Model::class` in the config is only a name. A parent declared outside the scanned paths, such as a vendor class, is known by name, but what it extends in turn is not: `class Trend extends Laravel\Nova\Metrics\Trend` matches `new AncestorMatcher(Laravel\Nova\Metrics\Trend::class)`, but its unscanned parent does not establish a match for `new AncestorMatcher(Laravel\Nova\Metrics\Metric::class)`.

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

- `#[Exported] class CourseApi` under `app/Modules/Course/` resolves to `Exports`, so `Billing` may depend on it. It still is in `Course`, see [How Matched Layers Combine With Other Layers](#how-matched-layers-combine-with-other-layers).
- `final class CourseService` under the same directory stays in `Course`, and `Billing` may not depend on it.
- `class InternalCourseApi extends CourseApi` does not match: PHP does not inherit attributes. An attribute on a method, property, or constant does not count either.

Like `AncestorMatcher`, it takes several names and matches when the class-like carries any of them. The attributes are read from the scanned files as names, so the attribute class itself may live outside the scanned paths. `$classNode->hasAttribute(Exported::class)` gives the same check to a custom matcher or rule.

A matcher implementing only `LayerMatcherInterface` receives named class-likes: classes, interfaces, traits, and enums, each as a `ClassNode`. Other node kinds are passed only to matchers implementing their corresponding interfaces. Anonymous scopes are matched independently: a closure in `class User extends Model` does not join `Model` just because the enclosing class does. It can still belong to that layer through its own matcher, path, or pattern match.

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

Implement `LayerMatcherInterface` to match on anything a `ClassNode` records. `matches()` receives a `ClassNode` and nothing else:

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

### Matching Functions And Anonymous Scopes

`layerMatcher()` also accepts these interfaces from `Boundwize\StructArmed\LayerMatcher`:

| Interface | Node passed to `matches()` |
|---|---|
| `LayerMatcherInterface` | `ClassNode` (named classes, interfaces, traits, enums) |
| `FunctionLayerMatcherInterface` | `FunctionNode` |
| `AnonymousClassLayerMatcherInterface` | `AnonymousClassNode` |
| `AnonymousFunctionLayerMatcherInterface` | `AnonymousFunctionNode` (closures and arrow functions) |

Existing class-only matchers keep working. To handle several node kinds, implement their interfaces and widen `matches()` to a union of their node types. A matcher is only called for the interfaces it implements.

`AncestorMatcher` also matches anonymous classes, including transitive parents. `AttributeMatcher` supports every node kind above: an attribute must appear on that declaration itself. Attributes on parameters or members do not mark the enclosing declaration. Each node exposes `hasAttribute()` and its resolved `attributes` names.

For example, a matcher for named functions can use their name:

```php
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;

final class HelperMatcher implements FunctionLayerMatcherInterface
{
    public function matches(FunctionNode $node): bool
    {
        return $node->nameStartsWith('helper');
    }
}
```

Register it with `->layerMatcher('Helpers', new HelperMatcher())`. All node kinds use the same precedence: matcher layers in registration order, followed by their existing path and pattern layers without duplicates. Matcher layers are recalculated on every analysis, including cached and parallel runs. Anonymous scopes are matched independently; they do not inherit matcher-assigned layers from their enclosing declaration. Methods, properties, constants, and enum cases remain members of their class's layer rather than independent layer targets.

A custom [preset](../custom-rules-and-presets/#custom-presets) can register matchers through the same `layerMatcher()` call inside `apply()`.

## Declarative Rulesets

Once layers are defined, declare which layers each layer is allowed to depend on. A dependency is allowed when any of its resolved layers is the primary layer of the class or named function using it, or appears in that layer's allowed list. It is a violation when none of its resolved layers meets either condition.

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

Layers absent from the ruleset keys are not checked. Dependencies that resolve to no layer are allowed; an unscanned class can still resolve to a layer through `layerPattern()`.

Same-layer dependencies are always allowed regardless of the ruleset.

### What A Ruleset Checks

A ruleset checks the dependencies recorded for each named class-like (a class, interface, trait, or enum) and each named function. The ruleset entry for its primary layer determines which dependencies are allowed. This holds however the layer is defined: by path, by name, or by a matcher.

| Code whose primary layer the ruleset restricts | Checked |
|---|---|
| A class, interface, trait, or enum | Yes |
| A closure, arrow function, or anonymous class declared inside one of those | Its dependencies are checked as part of the enclosing class, using that class's primary layer |
| A named function | Yes, using its own primary layer; if declared inside a class method, its dependencies are also checked as part of the enclosing class |
| A closure, arrow function, or anonymous class declared inside a named function | Its dependencies are checked as part of the enclosing function, using that function's primary layer |
| A closure, arrow function, or anonymous class declared at file level | No |

Dependency targets do not have to be scanned class-likes. An unscanned dependency can resolve to a layer through `layerPattern()`. Recorded function calls and constant references, including imported functions and constants, can also break the ruleset when their names match a layer pattern. Their declaration files are not used to resolve path-based dependency layers. Dependencies that resolve to no layer are allowed.

A scanned class-like can share its name with a function or a constant. Inside one class or named function, a name that is only called or only fetched as a constant is not that class-like. A name that is also used as a class-like there, such as with `new`, is the class-like.

```php
namespace App\Domain;

use App\Infrastructure\Mailer;

use function App\Infrastructure\send_mail;

// With layerPattern() mapping App\Domain\ to Domain and
// App\Infrastructure\ to Infrastructure, and ->ruleset(['Domain' => []]):

final class Invoice
{
    public function send(): void
    {
        // Violation, reported for Invoice.
        $send = static fn () => new Mailer();

        // Also a violation: the imported function name matches Infrastructure.
        send_mail();
    }
}

// Violation, reported for send_invoice().
function send_invoice(): void
{
    new Mailer();
}
```

A class-like is also checked for the dependencies it inherits from its parents, interfaces, and traits. A named function is checked for its own dependencies only. Its violation names the function:

```text
ruleset.Domain
  Function [App\Domain\send_invoice()] in layer [Domain] must not depend on [App\Infrastructure\Mailer] which belongs to layer [Infrastructure]
```

To constrain closures and anonymous classes on their own, or functions beyond their layer dependencies, register a rule that receives them. See [Analysing Functions, Closures, And Anonymous Classes](../custom-rules-and-presets/#analysing-functions-closures-and-anonymous-classes).

### Dependencies Named Only In Docblocks

A class named only in a docblock is not a dependency by default, so a ruleset does not see it. With [`withDocblockDependencies()`](../configuration/#docblock-dependencies), fully qualified and relative class names in the docblock types of a class-like and its members are dependencies as well. Relative names resolve through `use` imports or against the current namespace:

```php
return Architecture::define()
    ->withDocblockDependencies()
    ->layerPattern('Domain', '/^App\\\\Domain\\\\/')
    ->layerPattern('Infrastructure', '/^App\\\\Infrastructure\\\\/')
    ->ruleset(['Domain' => []]);
```

```php
namespace App\Domain;

final class Invoice
{
    /**
     * Violation with the option: reported for Invoice.
     *
     * @param list<\App\Infrastructure\Mailer> $mailers
     */
    public function __construct(private array $mailers)
    {
    }
}
```

A class imported directly with `use` is a dependency without the option. A namespace import such as `use App\Infrastructure as Infra` records the imported namespace; the option is needed to also record `App\Infrastructure\Mailer` from a docblock type such as `Infra\Mailer`. See [Docblock Dependencies](../configuration/#docblock-dependencies) for what is and is not read.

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

When the allowed layers of `API` or `Controller` change, `RESTful` picks them up automatically. If the referenced layer has no ruleset entry, `+LayerName` still allows `LayerName` itself, but adds no further layers.

### Skipping Class-Level Violations

When a specific class-to-class dependency is a known exception, suppress it without disabling the whole layer rule.

```php
->skipClassViolation('App\\HTTP\\ResponseTrait', [
    'App\\Pager\\PagerInterface',
])
->skipClassViolation('App\\Log\\ChromeLoggerHandler', 'App\\HTTP\\ResponseInterface')
```

The first argument is the fully-qualified violating class name. The second argument is one or more dependency FQNs to ignore for that class. A scanned class-like is skipped by its name as declared, in whatever letter case the code refers to it: skipping `App\Pager\PagerInterface` also covers a reference written `App\Pager\PAGERINTERFACE`. The names of constants stay case-sensitive.

### Skipping Function-Level Violations

`skipFunctionViolation()` does the same for a named function:

```php
->skipFunctionViolation('App\\Domain\\send_invoice', [
    'App\\Infrastructure\\Mailer',
    'App\\Infrastructure\\send_mail',
])
```

The first argument is the fully-qualified name of the violating function, without parentheses. The second argument is one or more class, function, or constant FQNs to ignore for that function.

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

## Circular Dependencies

A ruleset blocks a circle between two layers only when it allows one direction and not the other. When it allows both directions, or does not list the layers at all, they can depend on each other unnoticed. `forbidCircularDependencies()` reports those circles. It works on top of `ruleset()`: a config that calls it without a ruleset is rejected with an error.

```php
return Architecture::define()
    ->layer('Core',       'src/Core/')
    ->layer('Storefront', 'src/Storefront/')
    ->ruleset([
        'Core'       => ['Storefront'],
        'Storefront' => ['Core'],
    ])
    ->forbidCircularDependencies();
```

```php
namespace App\Core;

use App\Storefront\Cart;

final class Product
{
    public function __construct(public ?Cart $cart = null)
    {
    }
}
```

```php
namespace App\Storefront;

use App\Core\Product;

final class Cart
{
    public function add(Product $product): void
    {
    }
}

final class Checkout
{
    public function __construct(public Product $product)
    {
    }
}
```

The ruleset allows both directions, so it reports nothing. The two layers still depend on each other: `Core` uses `Storefront` once, and `Storefront` uses `Core` twice. The circle is reported on the direction with fewer references:

```text
circular.Core  Layers [Core] and [Storefront] depend on each other: [App\Core\Product] uses [App\Storefront\Cart]. Allow with except: ['Core' => 'Storefront']
```

The check is off unless `forbidCircularDependencies()` is called, and needs a ruleset to be defined, in the config file or one it imports. Layers that are not keys of the ruleset still take part. It builds a graph of the layers from the same dependencies a ruleset reads, inherited ones included, and [docblock dependencies](#dependencies-named-only-in-docblocks) when they are turned on. Each class and each named function counts once for each class-like it depends on and for each named function it calls. So a circle can run through classes, through functions, or through both: a function that uses a class, a class that calls a function, or a function that calls another function. Unlike a ruleset check, a called function is looked up among the scanned functions, so its path-based layers count as well. This includes the calls a class inherits from its parents and traits.

An unqualified call such as `send_mail()` to a function of the same namespace declared in another file does not count. PHP falls back to the global function when the file of the namespaced one is not loaded, as with a test mock `App\strlen()` that replaces `strlen()` in the tests alone. Import the function with `use function` or call it by its fully qualified name to have it counted.

| Circle | Reported |
|---|---|
| Two layers that depend on each other | Always, on the direction with fewer references. With equal counts, on both directions. |
| A longer loop, such as `A → B → C → A` | On its link with the fewest references, unless it runs through a link that is reported already. Ties go to the layer name that sorts first. |

The direction with fewer references is the cheaper one to remove. Every reported link is set aside before the search goes on, until no circle is left. So removing the reported references leaves the layers free of circles, and a loop that shares a reported link with another circle is not reported a second time.

There is one violation for each class or named function → dependency reference on the reported direction. The rule key is `circular.<Layer>`, with the layer of the reported class or function. A named function is written with parentheses on either end, as in `[App\Core\make_cart()] uses [App\Storefront\Cart]` or `[App\Storefront\Cart] uses [App\Core\format_price()]`. A longer loop names its layers:

```text
circular.Billing  Layers form a circular dependency [Billing → Shipping → Warehouse → Billing]: [App\Billing\Invoice] uses [App\Shipping\Parcel]. Allow with except: ['Billing' => 'Shipping']
```

### What Counts As A Reference

Each class and named function is counted in its primary layer. A reference is left out when:

- both ends are in the same layer, or share any layer, as with nested and overlapping layers
- the dependency is not a scanned class-like or a scanned named function, or is in no layer
- the dependency is a constant, also when a scanned class or function has the same name
- either end is only in a scan-scope layer (`Source` or `Source[...]`)
- either end is under a path excluded by `skipPath()` or `skipPaths()`
- it comes from a file under a path excluded by [`skipPathsForRuleset()`](#excluding-paths-from-ruleset-checks-only)
- it is listed in [`skipClassViolation()`](#skipping-class-level-violations) or [`skipFunctionViolation()`](#skipping-function-level-violations)

As in a ruleset check, a file under `skipPathsForRuleset()` is still counted as a dependency of the other files. Only its own references are left out.

### Allowing A Circle

Each violation ends with the `except` entry that allows it, keyed by the layer name that sorts first so that the entries of one layer can share a key. A layer named `0` is always written as the other layer, because PHP reads `['0' => '1']` as a list. `except` maps a layer to the layers it may form a circle with. Either layer of a pair can be the key. All references between the two layers are then ignored, which also opens any longer loop that runs through them:

```php
->forbidCircularDependencies(except: [
    'Analyser' => ['Cache', 'Rule'],
    'Core'     => 'Preset',
])
```

A pair that `ruleset()` allows in both directions is still reported. `except` is the way to accept it. An entry that is not a layer name mapped to one or more other layer names throws `InvalidArgumentException`.

The `except` of the last `forbidCircularDependencies()` call replaces that of an earlier one, also across [imported config files](../configuration/#importing-config-files).

Single references can also be accepted with `skipClassViolation()`, `skipFunctionViolation()` or a [baseline](../baselines/).

A baseline only filters the listed violations from the report. A loop added later is still reported, unless it runs through a link the baseline already holds.

### Turning The Check Off Again

`allowCircularDependencies()` turns the check off. Of the two methods, the last call wins, so a config can override what a file it [imports](../configuration/#importing-config-files) has set up:

```php
// shared/structarmed.php
return static function (Architecture $architecture): void {
    $architecture
        ->ruleset([
            'Core'       => ['Storefront'],
            'Storefront' => ['Core'],
        ])
        ->forbidCircularDependencies();
};
```

```php
// structarmed.php
return Architecture::define()
    ->import(__DIR__ . '/shared/structarmed.php')
    ->allowCircularDependencies();
```

### Analysing Only Some Paths

The graph holds only the class-likes and named functions scanned in the current run. When analysing a subset of paths, a circle can be missed because one of its directions was not scanned, and the direction with fewer references can change. Run the check on the whole project.
