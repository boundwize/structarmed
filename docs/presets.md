---
title: Presets
layout: default
nav_order: 7
---

# Presets
{: .no_toc }

StructArmed ships with presets for common PHP standards and architecture styles.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Available Presets

| Preset | Rules |
|---|---|
| `Preset::PSR4()` | Verifies configured source paths exist in composer.json `autoload` or `autoload-dev` PSR-4 mappings |
| `Preset::PSR1()` | Basic Coding Standard checks: PHP tags, valid UTF-8, UTF-8 without BOM, symbols vs side effects, PSR-4 class placement, StudlyCaps class names, upper-case class constants, camelCase methods |
| `Preset::PSR12()` | Extends PSR-1: PHP keyword constants (`true`, `false`, and `null`) must be lowercase, and all methods, constants, and properties must declare explicit visibility |
| `Preset::PER()` | [PER Coding Style](https://www.php-fig.org/per/coding-style/): extends PSR-12 (and, through it, PSR-1) and adds PascalCase enum case names, no `protected` enum methods or constants, one enum case per line, no empty `()` on anonymous classes that pass no constructor argument (`new class {}`, not `new class () {}`), and no empty `()` on attributes that pass no argument (`#[Foo]`, not `#[Foo()]`); the enum-case-line, anonymous-class, attribute, and `protected` rules support `--fix` |
| `Preset::PSR15()` | `*Middleware` classes must implement PSR-15 `MiddlewareInterface`; `*Handler` classes must implement PSR-15 `RequestHandlerInterface`; StructArmed also enforces matching `Middleware`/`Handler` suffixes for implementations of those interfaces |
| `Preset::DDD()` | Layer isolation, entity/VO/repository/event/service conventions, including keeping Doctrine ORM repository inheritance out of the Domain layer |
| `Preset::MVC()` | Layer isolation, thin controllers, model/view/service rules, return types for helper functions |
| `Preset::YAGNI()` | Speculative-abstraction cleanup: interfaces must be implemented by a class or extended by another interface, abstract classes must be extended, traits must be used, extended classes that are never instantiated must be abstract, and named functions must be called or referenced by a function-name string — a dependency reference (type hint, `instanceof`, `::class`, static call, a class-name string, ...) also counts as usage within the scanned paths, while only instantiation (`new X`, `new self`/`static`/`parent`, or a constant class expression such as `new (X::class)`) keeps an extended class concrete. All rules support `--fix`, removing the unused declaration or adding the `abstract` modifier |
| `Preset::CODEQUALITY()` | General readability conventions independent of any architecture style: closures and arrow functions that neither read `$this` nor require object binding must be declared `static`, and plain decimal numeric literals of `1_000_000` or more must group their digits with `_` separators (`1000500` becomes `1_000_500`). Both rules support `--fix`. Tune the literal threshold with `replaceRule(CodeQualityPreset::LARGE_NUMERIC_LITERALS_MUST_USE_SEPARATOR, new LargeNumericLiteralMustUseSeparatorRule(minimum: 1_000))` |
| `Preset::STABILITY()` | Keeps the stable `@api` surface apart from `@internal` code: a class-like must not be tagged both `@api` and `@internal`, an `@api` class or interface must not extend a scanned `@internal` one, directly or through any parent, and an `@api` class-like must not name a scanned `@internal` type in a public or protected signature. Class-likes without either tag are not checked |
| `Preset::ENUM()` | Enum declaration conventions for string-backed enums: a case must not be backed by an empty string (`case Pending = '';`), nor by a value with leading or trailing whitespace (`case Pending = ' pending';`, `"active\t"`, `' '`). Whitespace is what PHP's native `trim()` strips; whitespace inside a value (`'in progress'`) stays valid, and an empty string is reported only by the empty-value rule. `'0'`, int-backed and pure enums are accepted, and cases whose backing value the analyser cannot resolve statically are skipped. No `--fix`: changing a backing value may break APIs or persisted data |
| `Preset::SOLID()` | Encourages focused classes, controlled extensibility, substitutable method contracts, smaller interfaces, and manageable constructor dependencies, with one structural check per principle. See [SOLID Preset](#solid-preset) |
| `Preset::KISS()` | Encourages simple, readable methods with four measurable limits: cyclomatic complexity (10), method length (50 lines), parameter count (5), and nesting depth of control structures (3). The nesting depth limit also covers named functions and anonymous functions. See [KISS Preset](#kiss-preset) |

## Initialize Presets

```bash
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

## Combining Presets

```php
return Architecture::define()
    ->withPresets(
        Preset::PSR4(),
        Preset::PSR1(),
        Preset::PSR12(),
        Preset::PER(),
        Preset::PSR15(),
        Preset::MVC(),
        Preset::DDD(),
        Preset::YAGNI(),
        Preset::CODEQUALITY(),
        Preset::STABILITY(),
        Preset::ENUM(),
        Preset::SOLID(),
        Preset::KISS(),
    );
```

## SOLID Preset

`Preset::SOLID()` registers one rule per SOLID principle. They are practical structural checks inspired by SOLID: they encourage the design each principle describes, and do not verify that code complies with the five principles.

| Principle | Key constant | Rule | Check |
|---|---|---|---|
| Single responsibility | `SolidPreset::CLASS_MAX_EXPOSED_METHOD_COUNT` | [`MaxExposedMethodCountRule`](../available-rules/#MaxExposedMethodCountRule) | A class declares at most 20 public and protected methods; private methods are not counted. A size heuristic, not proof of several responsibilities. |
| Open/closed | `SolidPreset::CLASS_MUST_BE_FINAL` | [`MustBeFinalRule`](../available-rules/#MustBeFinalRule) | A concrete class no scanned class extends is `final`, so extension points are deliberate and composition is preferred over unrestricted inheritance. An opinionated policy, not a direct verification of the principle. Supports `--fix`. |
| Liskov substitution | `SolidPreset::OVERRIDDEN_METHOD_MUST_PRESERVE_PARAMETER_NAMES` | [`OverriddenMethodMustPreserveParameterNamesRule`](../available-rules/#OverriddenMethodMustPreserveParameterNamesRule) | An overriding or implementing method keeps the parameter names of its contract, so callers using named arguments keep working. |
| Interface segregation | `SolidPreset::INTERFACE_MAX_METHOD_COUNT` | [`MaxInterfaceMethodCountRule`](../available-rules/#MaxInterfaceMethodCountRule) | An interface declares at most 5 methods; methods of the interfaces it extends are not counted. |
| Dependency inversion | `SolidPreset::CLASS_MAX_DEPENDENCY_COUNT` | [`MaxDependencyCountRule`](../available-rules/#MaxDependencyCountRule) | A constructor takes at most 5 parameters. A coupling heuristic: dependencies do not have to be interfaces, and dependency direction itself is enforced with [layer rules](../layers-and-rulesets/). |

All arguments are optional:

```php
return Architecture::define()
    ->withPreset(
        Preset::SOLID(
            maxExposedMethodCount: 20,
            maxInterfaceMethodCount: 5,
            maxDependencyCount: 5,
            sourcePaths: ['src/'],
        )
    );
```

Without `sourcePaths`, the rules apply to the PSR-4 paths of `composer.json`. A count equal to its limit is accepted.

Tune or drop a single rule with its key constant. Classes that are public extension points can be excluded from the `final` rule with `skipRule()` or [skip paths](../configuration/):

```php
use Boundwize\StructArmed\Preset\Presets\SolidPreset;
use Boundwize\StructArmed\Rule\Rules\Class_\MaxExposedMethodCountRule;

return Architecture::define()
    ->withPreset(Preset::SOLID())
    ->replaceRule(
        SolidPreset::CLASS_MAX_EXPOSED_METHOD_COUNT,
        new MaxExposedMethodCountRule(layer: 'Source', maxCount: 30),
    )
    ->skipRule(SolidPreset::CLASS_MUST_BE_FINAL);
```

## KISS Preset

`Preset::KISS()` ("Keep It Simple, Stupid") puts four measurable limits on every method; the nesting depth limit also applies to named functions and anonymous functions. The limits are heuristics: they flag the methods that are most likely hard to read, and encourage simpler ones. They do not prove that a method within all four is simple, and a method above one is not always wrong.

| Limit | Key constant | Rule | Default | Check |
|---|---|---|---:|---|
| Cyclomatic complexity | `KissPreset::METHOD_MAX_CYCLOMATIC_COMPLEXITY` | [`MaxCyclomaticComplexityRule`](../available-rules/#MaxCyclomaticComplexityRule) | 10 | 1, plus 1 for each `if`, `elseif`, loop, `case` (including `default`), `catch`, `match` arm, ternary, `&&`, <code>&#124;&#124;</code>, `and`, `or`, `??`, `??=` and `?->`. Branches of an anonymous function written in the method count for the method too. |
| Length | `KissPreset::METHOD_MAX_LENGTH` | [`MaxMethodLengthRule`](../available-rules/#MaxMethodLengthRule) | 50 | Lines from the first statement of the body to the last one, blank and comment lines between them included. The signature and the braces are not counted. |
| Parameter count | `KissPreset::METHOD_MAX_PARAMETER_COUNT` | [`MaxMethodParameterCountRule`](../available-rules/#MaxMethodParameterCountRule) | 5 | Declared parameters, each counted once: promoted, optional, and variadic ones included. Constructors and interface methods are checked too. |
| Nesting depth | `KissPreset::METHOD_MAX_NESTING_DEPTH` | [`MaxMethodNestingDepthRule`](../available-rules/#MaxMethodNestingDepthRule) | 3 | Levels of `if`, `for`, `foreach`, `while`, `do`, `switch`, and `try` written inside each other, in a method, a named function, a closure, or an arrow function. See [how nesting depth is counted](#how-nesting-depth-is-counted). |

All arguments are optional:

```php
return Architecture::define()
    ->withPreset(
        Preset::KISS(
            maxCyclomaticComplexity: 10,
            maxMethodLength: 50,
            maxParameterCount: 5,
            maxNestingDepth: 3,
            sourcePaths: ['src/'],
        )
    );
```

Without `sourcePaths`, the rules apply to the PSR-4 paths of `composer.json`. A value equal to its limit is accepted. Each violation is reported at the line of the method, function, or anonymous function declaration:

```text
kiss.method.max_cyclomatic_complexity  Method [App\Checkout::total()] has cyclomatic complexity of 12, maximum allowed is 10
kiss.method.max_length                 Method [App\Checkout::total()] is 64 lines long, maximum allowed is 50
kiss.method.max_parameter_count        Method [App\Checkout::__construct()] has 6 parameters, maximum allowed is 5
kiss.method.max_nesting_depth          Method [App\Importer::import()] has nesting depth of 4, maximum allowed is 3
kiss.method.max_nesting_depth          Function [App\import_rows()] has nesting depth of 4, maximum allowed is 3
kiss.method.max_nesting_depth          Closure in [App\Importer] has nesting depth of 4, maximum allowed is 3
```

The rules check the methods of classes, interfaces, traits, and enums. Methods of anonymous classes are not checked. The nesting depth rule also checks named functions, closures, and arrow functions; an anonymous function is reported with the class or function it is written in, or `file scope` outside both.

### How Nesting Depth Is Counted

The body of a method, a named function, or an anonymous function is level 0. Each `if`, loop, `switch`, and `try` opens one level for the statements inside it:

- `elseif`, `else`, `case`, `catch`, and `finally` are branches of the structure they belong to, at its level. `else if` counts like `elseif`.
- An `if` written inside the braces of an `else` (`else { if (...) { ... } }`) is one level deeper.
- The body of an anonymous function, arrow function, or anonymous class written in a method or function is not part of that method's or function's depth. An anonymous function starts at level 0 again and is checked on its own; so does a named function declared inside another body.
- An arrow function is a single expression, so its own depth is always 0.
- `match`, the ternary operator, and boolean operators are expressions and open no level.

```php
public function import(array $rows): int
{
    $imported = 0;

    foreach ($rows as $row) {                        // level 1
        if ($row['active']) {                        // level 2
            try {                                    // level 3
                if ($this->store($row)) {            // level 4: reported
                    $imported++;
                }
            } catch (StorageException $exception) {  // a branch of the try, still level 3
                $this->logger->warning($exception->getMessage());
            }
        }
    }

    return $imported;
}
```

Guard clauses and one extracted method bring it down to two levels:

```php
public function import(array $rows): int
{
    $imported = 0;

    foreach ($rows as $row) {                        // level 1
        if (! $row['active']) {                      // level 2
            continue;
        }

        $imported += $this->importRow($row) ? 1 : 0;
    }

    return $imported;
}

private function importRow(array $row): bool
{
    try {                                            // level 1
        return $this->store($row);
    } catch (StorageException $exception) {
        $this->logger->warning($exception->getMessage());

        return false;
    }
}
```

### Refactoring A Reported Method

| Reported | What usually helps |
|---|---|
| Cyclomatic complexity | Move a branch that has a name of its own into a private method. Return early instead of carrying a flag through the method. Replace a chain of conditions on one value with a lookup array or with one class per case. |
| Length | Extract the steps the method goes through (validate, load, compute, store) into methods named after them. Code that only prepares data for another object often belongs to that object. |
| Parameter count | Pass parameters that always travel together as one value object. Split a method that a boolean parameter switches between two behaviours. For a constructor, ask whether the class has more than one job. |
| Nesting depth | Use guard clauses: `continue` or `return` on the uninteresting case first, so the main path is not indented. Extract the body of a loop or of a `try` into a method. |

When a method is long or branchy for a good reason, such as a parser's dispatch table, raise the limit for the project, [skip the path](../configuration/) for that rule, or record the method in a [baseline](../baselines/) instead of reshaping the code to fit a number.

### Tuning And Overlap With Other Presets

Tune or drop a single rule with its key constant:

```php
use Boundwize\StructArmed\Preset\Presets\KissPreset;
use Boundwize\StructArmed\Rule\Rules\Method\MaxMethodNestingDepthRule;

return Architecture::define()
    ->withPreset(Preset::KISS())
    ->replaceRule(
        KissPreset::METHOD_MAX_NESTING_DEPTH,
        new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 4),
    )
    ->skipRule(KissPreset::METHOD_MAX_LENGTH);
```

The KISS rules have keys of their own, so they never replace a rule of another preset. Two overlaps are worth knowing:

- `Preset::SOLID()` limits constructor parameters with `SolidPreset::CLASS_MAX_DEPENDENCY_COUNT` (5 by default), and the KISS parameter count checks constructors as well. With both presets enabled, a constructor over both limits is reported under both keys; skip one of the two if that is noise for you.
- `Preset::DDD()` and `Preset::MVC()` set tighter complexity and length limits for their own layers. A method in those layers is checked against both limits.

## Rule Key Constants

Use a preset's public rule key constant when one is available, so IDEs and static analysis can catch misspelled constant names. Some DDD and MVC keys are generated without constants; use their string keys from [Preset Rule Keys](../available-rules/#preset-rule-keys), where they are marked `—` in the Constant column.

Load the preset before replacing one of its rules:

```php
<?php

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\DddPreset;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;

return Architecture::define()
    ->withPreset(Preset::DDD())
    ->skipRule(DddPreset::DOMAIN_NO_BASE_EXCEPTION)
    ->replaceRule(
        DddPreset::ENTITY_MUST_BE_FINAL,
        new MustBeFinalRule(layer: 'Domain', classNamePattern: '/(?:Entity|Aggregate)$/')
    );
```

`DddPreset::ENTITY_MUST_BE_FINAL` is the string `'ddd.entity.must_be_final'`. Referencing the constant alone does not load the preset or register a rule. `replaceRule()` requires an existing key and throws `RuleNotFoundException` if it is missing; `rule()` registers a rule and overwrites any existing rule with the same key.

Every key a built-in preset registers is listed under [Preset Rule Keys](../available-rules/#preset-rule-keys), where each key is also a link target, such as `available-rules/#ddd.entity.must_be_final`.

When [using built-in rules directly](../available-rules/#using-built-in-rules-directly) without a preset, choose your own stable keys, such as `'domain.entities_must_be_final'`. String keys are valid for these registrations. If you package them in a [custom preset](../custom-rules-and-presets/#custom-presets), expose your own public constants and use those when skipping or replacing its rules.
