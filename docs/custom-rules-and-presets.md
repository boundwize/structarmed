---
title: Custom Rules And Presets
layout: default
nav_order: 6
---

# Custom Rules And Presets
{: .no_toc }

Use custom rules when a project needs an architecture check that is not covered by a preset. Use custom presets when you want to package layers and rules so they can be reused across projects.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Adding A Rule From Configuration

Use `rule()` to add a project-specific rule under your own rule key.

```php
<?php

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Layer\MayNotDependOnRule;
use Boundwize\StructArmed\Rule\Rules\Method\MustHaveReturnTypeRule;

return Architecture::define()
    ->layer('Domain', 'src/Domain/')
    ->layer('Infrastructure', 'src/Infrastructure/')
    ->rule(
        'domain.must_not_depend_on_infrastructure',
        new MayNotDependOnRule(from: 'Domain', to: 'Infrastructure', toPath: 'Infrastructure')
    )
    ->rule(
        'domain.public_methods_must_have_return_types',
        new MustHaveReturnTypeRule(layer: 'Domain')
    );
```

`rule()` can overwrite an existing key silently. Use `replaceRule()` when you want StructArmed to verify that the target rule already exists.

See [Available Rules](../available-rules/) when you want to reuse one of StructArmed's built-in rule classes before writing your own.

## Rule Keys

Use stable, descriptive rule keys. A common pattern is:

```text
area.subject_constraint
```

For example:

```php
'domain.public_methods_must_have_return_types'
```

Rule keys are used in reports, skips, baselines, and preset constants, so avoid changing them casually after they are published.

## Writing A Custom Rule Class

A custom rule class implements `Boundwize\StructArmed\Rule\RuleInterface`.

```php
<?php

namespace App\Architecture\Rules;

use App\Http\Controller\AbstractController;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class ControllerMustExtendBaseControllerRule implements RuleInterface
{
    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isClass()
            && ! $classNode->isAbstract
            && $classNode->isInLayer('Controller');
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        if ($classNode->extendsClass(AbstractController::class)) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf(
                'Controller [%s] must extend [%s]',
                $classNode->className,
                AbstractController::class,
            ),
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
        );
    }
}
```

Register the rule in `structarmed.php`:

```php
<?php

use App\Architecture\Rules\ControllerMustExtendBaseControllerRule;
use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->layer('Controller', 'src/Http/Controller/')
    ->rule(
        'controller.classes_must_extend_base_controller',
        new ControllerMustExtendBaseControllerRule()
    );
```

## Reading Overridable Method Parameter Names In A Custom Rule

Every `MethodNode` in `$classNode->methods` carries `$overridableParameterNames`: the names a child method has to keep when it overrides the method, without the `$`, in declaration order.

The list has data only for a public or protected method that is not a constructor:

| Method | `$overridableParameterNames` |
| --- | --- |
| Public or protected method, static or not, abstract or not, `final` or not | the parameter names |
| Private method | always `[]`: a child class cannot override it |
| Constructor (`__construct`), whatever its visibility | always `[]`: a child constructor may declare its own parameters |
| Any method of a `final` class that has no parent class and implements no interface | always `[]`: nothing overrides it and it overrides nothing |

A `final` method keeps its names: it cannot be overridden, but it may itself override a parent method or implement an interface method.

A variadic parameter is left out, because it collects named arguments instead of being addressed by one, while `$paramCount` still counts it.

```php
foreach ($classNode->methods as $method) {
    // public function find(int $id, bool $lock = false, string ...$with) gives ['id', 'lock']
    // private function load(int $id) gives []
    // public function __construct(private int $id) gives []
    $method->overridableParameterNames;
}
```

The built-in [`OverriddenMethodMustPreserveParameterNamesRule`](../available-rules/#OverriddenMethodMustPreserveParameterNamesRule) compares these names with the ones of the parent method.

## Reading Method Metrics In A Custom Rule

Every `MethodNode` also carries the metrics the [KISS preset](../presets/#kiss-preset) limits, so a custom rule can combine them or apply them to selected methods only:

| Property | Value |
| --- | --- |
| `$paramCount` | Declared parameters; promoted, optional, and variadic ones each count once |
| `$cyclomaticComplexity` | 1 plus the branches of the method body |
| `$lineCount` | Lines from the first statement of the body to the last one; 0 for an empty or abstract method |
| `$nestingDepth` | Deepest level of `if`, loops, `switch`, and `try` nested in the body; 0 without any. See [how nesting depth is counted](../presets/#how-nesting-depth-is-counted) |

`FunctionNode` and `AnonymousFunctionNode` carry the same `$nestingDepth`, each for its own body.

```php
foreach ($classNode->methods as $method) {
    if ($method->isPublic() && $method->nestingDepth > 2) {
        // report the public method
    }
}
```

## Reading @api And @internal Tags In A Custom Rule

Each `ClassNode` records whether the docblock of its class, interface, trait, or enum declaration carries an `@api` or `@internal` tag:

| Flag | Meaning |
| --- | --- |
| `$classNode->isApi` | The class-like docblock has an `@api` tag |
| `$classNode->isInternal` | The class-like docblock has an `@internal` tag |

A tag counts when it starts a docblock line, also when a description follows, such as `@internal only used by the analyser`. A tag name mentioned within the description does not count, and neither do longer tag names such as `@apiVersion` and `@api-version` or the phpDocumentor inline `{@internal ...}` form, which marks part of the description as internal rather than the class-like itself. Member docblocks do not contribute to these flags.

The built-in `ApiMayNotBeInternalRule`, `ApiMayNotExtendInternalRule`, and `ApiMayNotExposeInternalRule` read these flags. The example below enforces that every class-like in a layer declares one of the two tags:

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class ClassMustDeclareApiOrInternalRule implements RuleInterface
{
    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInLayer('Core');
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        if ($classNode->isApi || $classNode->isInternal) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf('%s [%s] must be annotated @api or @internal', $classNode->getType(), $classNode->className),
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
        );
    }
}
```

## Reading Signature Types In A Custom Rule

Signatures are opt-in because collecting them costs extra analysis time and cache space. A rule that reads them implements `Boundwize\StructArmed\Rule\SignatureTypesAwareRuleInterface` instead of the plain `RuleInterface`; without an active rule implementing it, `$classNode->signatures` stays empty.

`$classNode->signatures` holds one `ClassSignature` per class-like type a member's signature names, each with these properties:

| Property | Meaning |
| --- | --- |
| `$signature->type` | The fully-qualified type name |
| `$signature->name` | The name of the property, parameter (without `$`), method, or constant |
| `$signature->kind` | `ClassSignature::PROPERTY`, `ClassSignature::PARAM`, `ClassSignature::METHOD`, or `ClassSignature::CONSTANT`; a `METHOD` signature is the method's return type, a `CONSTANT` signature the type of a typed class constant |
| `$signature->visibility` | `public`, `protected`, or `private`; a parameter has its method's visibility |
| `$signature->line` | The line the type name is written on |
| `$signature->isPromoted` | `true` for a signature declared by constructor promotion: the `PROPERTY`, and the `PARAM` a private one is also recorded as; `false` for a property declaration, plain parameter, method, or constant |

`$signature->isExposed()` is true for a public or protected signature. Members of every visibility are recorded, so a rule decides which ones matter by reading these properties:

```php
// the return type of any public method
$signature->kind === ClassSignature::METHOD && $signature->visibility === 'public'

// the type of a property named $connection, whatever its visibility
$signature->kind === ClassSignature::PROPERTY && $signature->name === 'connection'

// the type of a property declared in the class body, not by constructor promotion
$signature->kind === ClassSignature::PROPERTY && ! $signature->isPromoted

// the constructor parameter a private promoted property is also recorded as
$signature->kind === ClassSignature::PARAM && $signature->isPromoted
```

For `public function find(Criteria $criteria): Result`, the signatures read as follows:

| `type` | `name` | `kind` | `visibility` |
| --- | --- | --- | --- |
| `App\Criteria` | `criteria` | `ClassSignature::PARAM` | `public` |
| `App\Result` | `find` | `ClassSignature::METHOD` | `public` |

A parameter's signature holds the parameter's name, not its method's; use `$signature->line` to point at where it is written.

Nullable, union, intersection, and DNF types are flattened into one `ClassSignature` per type name, and the same type is recorded again in every signature that names it, including each property of `public Pool $a, $b;` and each constant of `public const Status A = Status::On, B = Status::Off;`. A promoted constructor parameter is recorded as a property with its own visibility and `isPromoted` set to `true`. A private one is also recorded as a parameter with the constructor's visibility and `isPromoted` set to `true`, so `public function __construct(private Pool $pool)` is exposed through the parameter, as callers must pass a `Pool`. `parent` is recorded as the direct parent class it names. Built-in types, `self`, and `static` are left out, as are the bodies of methods, inherited members, and members coming from a used trait. Docblock types do not populate `signatures`, even when [docblock dependencies](../configuration/#docblock-dependencies) are enabled.

The example below keeps database details inside repositories. A repository may build queries with Doctrine's `QueryBuilder`, but no public or protected method may return one, or callers could keep changing the query outside the repository:

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ClassSignature;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\SignatureTypesAwareRuleInterface;
use Doctrine\ORM\QueryBuilder;

use function sprintf;

final readonly class RepositoryMayNotReturnQueryBuilderRule implements SignatureTypesAwareRuleInterface
{
    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->nameEndsWith('Repository');
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        foreach ($classNode->signatures as $signature) {
            if (
                ! $signature->isExposed()
                || $signature->kind !== ClassSignature::METHOD
                || $signature->type !== QueryBuilder::class
            ) {
                continue;
            }

            return new RuleViolation(
                message:   sprintf(
                    '[%s::%s()] must not return a QueryBuilder',
                    $classNode->className,
                    $signature->name
                ),
                file:      $classNode->file,
                line:      $signature->line,
                className: $classNode->className,
                layer:     $classNode->layer,
            );
        }

        return null;
    }
}
```

With this rule active, the first method below is reported and the second is allowed:

```php
final class UserRepository
{
    // Reported: the query leaves the repository
    public function activeUsers(): QueryBuilder
    {
        return $this->baseQuery()->where('u.active = true');
    }

    // Allowed: the query stays inside the repository
    private function baseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder();
    }
}
```

## Reading Usage Flags In A Custom Rule

Usage flags are opt-in because collecting them costs extra analysis time. Before reading a usage flag, a custom rule must declare that it needs the data by implementing the corresponding marker interface instead of the plain `Boundwize\StructArmed\Rule\RuleInterface`. Each marker extends `RuleInterface`, so no other change is needed:

| Marker interface | Flags populated |
| --- | --- |
| `Boundwize\StructArmed\Rule\ExtendedClassAwareRuleInterface` | `$isExtended`, `$isReferenced`, `$isInstantiated` |
| `Boundwize\StructArmed\Rule\UsedInterfaceAwareRuleInterface` | `$isImplemented`, `$isReferenced` |
| `Boundwize\StructArmed\Rule\UsedTraitAwareRuleInterface` | `$isReferenced` |

The usage flags describe how each `ClassNode` is used elsewhere in the scanned paths:

| Flag | Meaning |
| --- | --- |
| `$classNode->isExtended` | Another scanned class (or anonymous class) extends this class, directly or through inheritance |
| `$classNode->isImplemented` | A scanned class implements this interface (directly or through inheritance), or another scanned interface extends it |
| `$classNode->isReferenced` | Another scanned scope references it as a dependency: a type hint, an `instanceof` check, a `::class` constant, a static call, a trait use, a class-name string, and so on |
| `$classNode->isInstantiated` | Another scanned scope instantiates it: `new X`, `new self`/`static`/`parent`, a constant class expression such as `new (X::class)`, or a resolvable `ReflectionClass` construction |

Without a matching marker on at least one active rule, the corresponding flags keep their default `false` — reading them from a rule that only implements `RuleInterface` reports every class-like as unused.

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\ExtendedClassAwareRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class ServiceClassMustBeFinalRule implements ExtendedClassAwareRuleInterface
{
    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isClass()
            && ! $classNode->isAbstract
            && $classNode->isInLayer('Application')
            && $classNode->nameEndsWith('Service');
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        if ($classNode->isFinal) {
            return null;
        }

        if ($classNode->isExtended) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf('Service class [%s] must be final', $classNode->className),
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
        );
    }
}
```

`ServiceClassMustBeFinalRule` uses `ExtendedClassAwareRuleInterface`, so the analyser populates `$isExtended` before evaluation. The rule leaves an extended service non-final because making it final would break its scanned child class.

Named functions follow the same opt-in. A function rule implements the marker instead of the plain `Boundwize\StructArmed\Rule\FunctionRuleInterface`; the marker extends `FunctionRuleInterface`, so no other change is needed:

| Marker interface | Flags populated |
| --- | --- |
| `Boundwize\StructArmed\Rule\UsedFunctionAwareRuleInterface` | `$isReferenced` |

The usage flag describes how each `FunctionNode` is used elsewhere in the scanned paths:

| Flag | Meaning |
| --- | --- |
| `$functionNode->isReferenced` | Another scanned scope calls it (including as a first-class callable such as `helper(...)`) or references it by a function-name string such as `'App\helper'`; a function calling only itself does not count |

Without the marker on at least one active rule, `$isReferenced` keeps its default `false`, so a rule that only implements `FunctionRuleInterface` reports every function as unused.

The built-in [YAGNI preset](../presets/) rules follow this pattern: `MustBeUsedInterfaceRule` implements `UsedInterfaceAwareRuleInterface`, `MustBeUsedTraitRule` implements `UsedTraitAwareRuleInterface`, `MustBeUsedAbstractClassRule` and `ExtendedClassMustBeAbstractOrInstantiatedRule` implement `ExtendedClassAwareRuleInterface`, and `MustBeUsedFunctionRule` implements `UsedFunctionAwareRuleInterface`.

Trade-off: only usage within the scanned paths is known. A class-like used solely by a consumer outside the scan — a vendor package, an unscanned directory, runtime-fed dynamic construction — is reported as if unused. Widen the scan, or use `skipRule()` and skip paths where such consumers exist.

## Reading Other Classes' Layers In A Custom Rule

A rule only receives the node it is evaluating. When a check depends on the layer of *another* class — the layer a dependency belongs to, for instance — extend `Boundwize\StructArmed\Rule\AbstractLayerAwareRule`. Before any class is evaluated, the analyser injects the map of every scanned class into its protected `$classNodeMap` property, keyed by fully qualified class name, and `getDependencyNode()` looks a class up in it, ignoring case as PHP does for class names:

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\AbstractLayerAwareRule;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final class ControllerMayOnlyDependOnApplicationRule extends AbstractLayerAwareRule implements RuleInterface
{
    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInLayer('Controller');
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        foreach ($classNode->dependencies as $dependency) {
            $dependencyNode = $this->getDependencyNode($dependency);

            if (! $dependencyNode instanceof ClassNode || $dependencyNode->isInLayer('Application')) {
                continue;
            }

            return new RuleViolation(
                message:   sprintf('Controller [%s] must not depend on [%s]', $classNode->className, $dependency),
                file:      $classNode->file,
                line:      $classNode->line,
                className: $classNode->className,
                layer:     $classNode->layer,
            );
        }

        return null;
    }
}
```

The base class holds the property, its `injectClassNodeMap()` setter, and the `getDependencyNode()` lookup, so the rule adds nothing but the check itself. A dependency outside the scanned paths — a vendor class, a PHP built-in — has no entry in the map, so `getDependencyNode()` returns null for it; fall back to path or namespace matching for those, or skip them as above. The built-in `MayNotDependOnRule` follows this pattern: it reads the dependency's layers from the map first. When the dependency was not scanned or has no layers, it falls back to matching `toPath` against namespace segments, case-insensitively.


## Analysing Functions, Closures, And Anonymous Classes

Named functions, closures, arrow functions, and anonymous classes are collected alongside named classes:

| Node | Represents | Identified by |
| --- | --- | --- |
| `Boundwize\StructArmed\Analyser\FunctionNode` | A named function declaration (`function foo() {}`), global or namespaced | `$functionName` (fully qualified) |
| `Boundwize\StructArmed\Analyser\AnonymousFunctionNode` | A closure (`function () {}`) or arrow function (`fn () => ...`) | `$file` and `$line`, plus `$enclosingClassName` / `$enclosingFunctionName` |
| `Boundwize\StructArmed\Analyser\AnonymousClassNode` | An anonymous class declaration (`new class ... {}`) | `$file` and `$line`, plus `$enclosingClassName` / `$enclosingFunctionName` |

`FunctionNode` and `AnonymousFunctionNode` both carry the body-level facts a `ClassNode` has — `$dependencies`, `$functionCalls`, `$superglobals`, `$languageConstructs`, `$layer` / `$layers` — plus `$paramCount`, `$hasReturnType`, `$cyclomaticComplexity`, `$lineCount`, and `$nestingDepth`. The same query helpers are available: `isInLayer()`, `dependsOn()`, `dependsOnNamespace()`, `callsFunction()`, `usesLanguageConstruct()`, and `accessesSuperglobals()`. A `FunctionNode` also has `shortName()`, `nameStartsWith()`, `nameEndsWith()`, and `nameMatches()`; an `AnonymousFunctionNode` has `$isArrowFunction`, `$isStatic`, `$usesThis`, `$requiresObjectBinding`, `getType()`, and `enclosingScopeName()`.

An anonymous function declared inside a class or a named function is counted on both nodes: the enclosing `ClassNode` (or `FunctionNode`) keeps seeing everything the anonymous function does, exactly as it sees its own method bodies, and the `AnonymousFunctionNode` reports the anonymous function body on its own. `$nestingDepth` is the exception: it is each body's own, so the levels of an anonymous function are not added to the method or function it is written in.

Anonymous classes (`new class ... {}`) are collected the same way, as `Boundwize\StructArmed\Analyser\AnonymousClassNode`: identified by `$file` and `$line` plus `$enclosingClassName` / `$enclosingFunctionName` (with `enclosingScopeName()` and `AnonymousClassNode::FILE_SCOPE`), and carrying `$extends`, `$implements`, `$traits`, `$isReadonly`, `$layer` / `$layers`, and `$hasEmptyParentheses` — whether the declaration spells `new class () {}` although it passes no constructor argument. It carries the same body-level facts and query helpers as a `ClassNode` — `$dependencies`, `$functionCalls`, `$superglobals`, and `$languageConstructs`, with `isInLayer()`, `dependsOn()`, `dependsOnNamespace()`, `callsFunction()`, `usesLanguageConstruct()`, and `accessesSuperglobals()` — and its own members: `$methods`, `$constants`, `$properties`, and `constructorParamCount()`. Its parent chain is resolved like a named class's: `$parentClasses` and `$parentInterfaces` hold the direct and transitive parents found in the scanned paths, and `extendsClass()` / `implementsInterface()` answer case-insensitively through that chain, exactly as on a `ClassNode`. An anonymous class never becomes a `ClassNode`; the named class-like or function declaring it keeps seeing its body, exactly as it sees a closure's, while the members belong to the anonymous class alone.

Rules opt in to these nodes by implementing `Boundwize\StructArmed\Rule\FunctionRuleInterface`, `Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface`, and/or `Boundwize\StructArmed\Rule\AnonymousClassRuleInterface`. All share the `appliesTo()` / `evaluate()` method names with `RuleInterface`, each typed against its own node kind. Global skip paths, rule-scoped `skip()` paths, and `skipRule()` apply the same way. A named function is checked by the declarative `ruleset()` on its own, like a named class-like. Closures, arrow functions, and anonymous classes are not: their dependencies count for the named class-like or named function they are declared in, while a rule implementing their interface still evaluates each of them on its own. See [What A Ruleset Checks](../layers-and-rulesets/#what-a-ruleset-checks).

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Rule\FunctionRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class FunctionsMustNotAccessSuperglobalsRule implements FunctionRuleInterface
{
    public function __construct(private string $layer)
    {
    }

    public function appliesTo(FunctionNode $functionNode): bool
    {
        return $functionNode->isInLayer($this->layer);
    }

    public function evaluate(FunctionNode $functionNode): ?RuleViolation
    {
        if (! $functionNode->accessesSuperglobals()) {
            return null;
        }

        return new RuleViolation(
            message:      sprintf('Function [%s()] must not access superglobals', $functionNode->functionName),
            file:         $functionNode->file,
            line:         $functionNode->line,
            className:    $functionNode->functionName,
            layer:        $functionNode->layer,
            functionName: $functionNode->functionName,
        );
    }
}
```

An anonymous-function rule looks the same with `AnonymousFunctionNode` in the signatures:

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Rule\AnonymousFunctionRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class ClosuresMustNotAccessSuperglobalsRule implements AnonymousFunctionRuleInterface
{
    public function __construct(private string $layer)
    {
    }

    public function appliesTo(AnonymousFunctionNode $anonymousFunctionNode): bool
    {
        return $anonymousFunctionNode->isInLayer($this->layer);
    }

    public function evaluate(AnonymousFunctionNode $anonymousFunctionNode): ?RuleViolation
    {
        if (! $anonymousFunctionNode->accessesSuperglobals()) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf(
                '%s in [%s] must not access superglobals',
                $anonymousFunctionNode->getType(),
                $anonymousFunctionNode->enclosingScopeName()
            ),
            file:      $anonymousFunctionNode->file,
            line:      $anonymousFunctionNode->line,
            className: $anonymousFunctionNode->enclosingScopeName(),
            layer:     $anonymousFunctionNode->layer,
        );
    }
}
```

An anonymous-class rule receives an `AnonymousClassNode` for every anonymous class in the scanned paths. For example, this rule requires anonymous classes in one layer to implement a project-specific marker interface, directly or through the class they extend (`implementsInterface()` walks the resolved parent chain, so `new class extends BaseHandler {}` passes when `BaseHandler` implements the interface):

```php
<?php

namespace App\Architecture\Rules;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Rule\AnonymousClassRuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;

final readonly class AnonymousClassesMustImplementRule implements AnonymousClassRuleInterface
{
    public function __construct(
        private string $layer,
        private string $interface,
    ) {
    }

    public function appliesTo(AnonymousClassNode $anonymousClassNode): bool
    {
        return $anonymousClassNode->isInLayer($this->layer);
    }

    public function evaluate(AnonymousClassNode $anonymousClassNode): ?RuleViolation
    {
        if ($anonymousClassNode->implementsInterface($this->interface)) {
            return null;
        }

        return new RuleViolation(
            message:   sprintf(
                'Anonymous class in [%s] must implement [%s]',
                $anonymousClassNode->enclosingScopeName(),
                $this->interface,
            ),
            file:      $anonymousClassNode->file,
            line:      $anonymousClassNode->line,
            className: $anonymousClassNode->enclosingScopeName(),
            layer:     $anonymousClassNode->layer,
        );
    }
}
```

Register it through `Architecture::rule()` like any other custom rule. The analyser invokes it only for anonymous classes because it implements `AnonymousClassRuleInterface`.

One rule class can also implement several of these interfaces at once; PHP then requires the shared methods to widen the parameter to a union type (for example `appliesTo(FunctionNode|AnonymousFunctionNode|AnonymousClassNode $node): bool`) and the rule branches on the node type inside.

`RuleViolation::$className` is required, so a function rule passes the function name there (and, optionally, in the dedicated `functionName` field, which the JSON report emits as `"function"`); an anonymous-function or anonymous-class rule passes `enclosingScopeName()`, which is the enclosing class-like or named function, or `FILE_SCOPE` (`'file scope'`) for one in top-level procedural code.

## Checking Nested composer.json Files

`Boundwize\StructArmed\Rule\ComposerBasePathsAwareRuleInterface` extends `ComposerJsonRuleInterface` for rules that check the project's `composer.json` and nested ones. Its `composerBasePaths(string $basePath): array` method lists their directories, project first, so StructArmed can count the analysed files.

Extend `AbstractComposerBasePathsRule` to resolve and iterate these directories automatically. It already implements the interface:

```php
use Boundwize\StructArmed\Rule\Rules\Composer\AbstractComposerBasePathsRule;
use Boundwize\StructArmed\Rule\RuleViolation;

final readonly class ComposerMustDeclarePackageNameRule extends AbstractComposerBasePathsRule
{
    /** @return list<RuleViolation> */
    protected function evaluateComposerJson(string $basePath): array
    {
        $composer = $this->psr4PathResolver->composerConfig($basePath);

        if ($composer === null || ! empty($composer['name'])) {
            return [];
        }

        return [new RuleViolation(
            message: 'composer.json must declare a package name.',
            file: $basePath . '/composer.json',
            line: 1,
            className: '',
        )];
    }
}
```

Pass `sourcePaths` when creating your rule:

```php
new ComposerMustDeclarePackageNameRule(sourcePaths: ['packages/Billing/src/']);
```

This checks the project file and the nearest nested `composer.json` for each source path. Without `sourcePaths`, it checks only the project file.

## Making A Custom Rule Fixable

Use `Boundwize\StructArmed\Rule\FixableInterface` when a custom rule can safely rewrite the offending source file.

`Boundwize\StructArmed\Rule\FixableInterface` is the only contract required by `vendor/bin/structarmed analyse --fix`.

Implement `Boundwize\StructArmed\Rule\FixableInterface` directly when the rule owns the complete fix logic. Add fix support only when the rule can make a deterministic change on disk.

```diff
+ use Boundwize\StructArmed\Rule\FixableInterface;
  use Boundwize\StructArmed\Rule\RuleInterface;
  use Boundwize\StructArmed\Rule\RuleViolation;

- final readonly class SomeRule implements RuleInterface
+ final readonly class SomeRule implements RuleInterface, FixableInterface
    {
+     public function fix(RuleViolation $ruleViolation): bool
+     {
+         return $this->rewriteSourceFile($ruleViolation);
+     }
    }
```

`rewriteSourceFile()` represents your own custom fixer implementation. `fix()` receives the selected `RuleViolation`; use the violation data, such as `file`, `line`, `className`, `methodName`, `constantName`, or `propertyName`, to target the rewrite. Return `true` only when the source file was actually changed; return `false` when the rule cannot safely apply a fix.

For PHP-Parser based rewrites, extend `Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractPhpParserFixableRule`.
`AbstractPhpParserFixableRule` implements `FixableInterface`, owns a shared cached `PhpParserFixerProcessor`, and lets the rule provide only the `PhpParser\NodeVisitor` for the selected violation.

```diff
+ use Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractPhpParserFixableRule;
+ use Boundwize\StructArmed\Rule\Fixer\PhpParser\Class_\AddFinalClassVisitor;

- final readonly class ServiceClassMustBeFinalRule implements ExtendedClassAwareRuleInterface
+ final readonly class ServiceClassMustBeFinalRule extends AbstractPhpParserFixableRule implements ExtendedClassAwareRuleInterface
    {
+     protected function createFixerVisitor(RuleViolation $ruleViolation): AddFinalClassVisitor
+     {
+         return new AddFinalClassVisitor($ruleViolation->className);
+     }
    }
```

StructArmed ships `Boundwize\StructArmed\Rule\Fixer\PhpParser\Class_\AddFinalClassVisitor` for this final-class fixer shape. It is a small `PhpParser\NodeVisitor` that targets one class and adds the `final` modifier.

`AbstractPhpParserFixableRule` provides a shared cached `PhpParserFixerProcessor` instance, and `PhpParserFixerProcessor` handles parsing, format-preserving printing, and writing the updated file back to disk.

Built-in rules follow the same pattern: `MustBeFinalRule` returns `AddFinalClassVisitor`, `MustDeclareConstantVisibilityRule` returns `AddPublicConstantVisibilityVisitor`, `MustDeclareMethodVisibilityRule` returns `AddPublicMethodVisibilityVisitor`, and `MustDeclarePropertyVisibilityRule` returns `AddPublicPropertyVisibilityVisitor` from `createFixerVisitor()` rather than introducing extra wrapper fixer classes.

- Direct `Boundwize\StructArmed\Rule\FixableInterface` implementations should keep all file changes inside `fix()`.
- `createFixerVisitor()` should return a `PhpParser\NodeVisitor` that safely no-ops when the violation does not contain enough data to fix.
- Return `true` only when the source file was actually changed.
- The console report marks those violations as fixable and shows a `--fix` hint.

{: .warning }
> When a rule has more than one violation in a file, they are fixed in a single traversal shared by their visitors. A fixer visitor **must not** return:
>
> - `NodeVisitor::DONT_TRAVERSE_CHILDREN`
> - `NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN`
> - `NodeVisitor::STOP_TRAVERSAL`
>
> The other visitors would never reach the skipped nodes, so the fix throws a `RuntimeException`. Check inside the visitor which nodes to leave alone instead; returning a changed node, or `null` for an untouched one, is still fine. A visitor also sees the tree before the other visitors' `leaveNode()` changes, not after.

Keep fixers deterministic and narrowly scoped. A failed or skipped fix should return `false` so StructArmed can leave the violation in the report.

## Fixing Syntax The AST Does Not Record

Some facts a rule reports exist only in the source text, not in any PHP-Parser node. The empty `()` of `new class () {}` is one: both `new class {}` and `new class () {}` parse to the same node with an empty argument list. A visitor that only edits nodes cannot remove those parentheses, and re-printing the whole class to drop them would reformat its body.

Extend `Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractTokenAwareVisitor` for such cases. It is a `PhpParser\NodeVisitorAbstract` that holds the tokens the file was parsed into in a protected `$tokens` property:

```php
/** @var array<PhpParser\Token> */
protected array $tokens = [];

/** @param array<PhpParser\Token> $tokens */
public function setTokens(array $tokens): void;
```

`PhpParserFixerProcessor` calls `setTokens()` before traversing with that visitor. The tokens are the same objects the format-preserving printer copies unchanged code from, so editing a `Token` object's `text` changes the printed file without any node being re-printed.

```diff
+ use Boundwize\StructArmed\Rule\Fixer\PhpParser\AbstractTokenAwareVisitor;
  use PhpParser\Node;
- use PhpParser\NodeVisitorAbstract;

- final class RemoveSomethingVisitor extends NodeVisitorAbstract
+ final class RemoveSomethingVisitor extends AbstractTokenAwareVisitor
  {
      public function enterNode(Node $node): ?Node
      {
          // ... locate the target node ...

+         for ($index = $node->getStartTokenPos(); $index <= $node->getEndTokenPos(); $index++) {
+             if ($this->tokens[$index]->text === '(' || $this->tokens[$index]->text === ')') {
+                 $this->tokens[$index]->text = '';
+             }
+         }

          return $node;
      }
  }
```

Use `getStartTokenPos()` and `getEndTokenPos()` on the node to find the token range it spans, then walk that range and edit only the tokens the fix targets. Return the node from `enterNode()` unchanged; the fix lives in the tokens, not in the node.

The built-in `AnonymousClassMayNotHaveEmptyParenthesesRule` follows this shape. It returns `Boundwize\StructArmed\Rule\Fixer\PhpParser\Class_\RemoveAnonymousClassParenthesesVisitor` from `createFixerVisitor()`, and that visitor uses `Boundwize\StructArmed\Util\PhpParser\AnonymousClassParentheses::emptyTokenRange()` to locate the `()` tokens and blank them.

- Edit token `text` in place; do not replace, add, or remove entries in the token array, since the printer matches tokens to nodes by index.
- Keep the whitespace PHP needs. Blanking a token that separated two words may require leaving a single space in its place.
- Leave a comment inside the edited range alone, or skip the fix when removing the tokens would delete it.
- A rule may still combine a token edit with a node edit in the same visitor; the token edit reaches the output only for nodes the printer keeps unchanged.

## Custom Presets

A custom preset is a class that implements `Boundwize\StructArmed\Preset\PresetInterface`. Inside `apply()`, add the layers and rules you want to reuse.

```php
<?php

namespace App\Architecture;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\PresetInterface;
use Boundwize\StructArmed\Rule\Rules\Method\MustHaveReturnTypeRule;

final class MyPreset implements PresetInterface
{
    public const METHODS_MUST_HAVE_RETURN_TYPES = 'source.methods_must_have_return_types';

    public function apply(Architecture $architecture): void
    {
        $architecture
            ->layer('Source', 'src/')
            ->rule(
                self::METHODS_MUST_HAVE_RETURN_TYPES,
                new MustHaveReturnTypeRule(layer: 'Source')
            );
    }
}
```

Register it in `structarmed.php`:

```php
<?php

use App\Architecture\MyPreset;
use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->withPreset(new MyPreset());
```

## Skipping Custom Rules

Custom rules use the same skip APIs as preset rules.

```php
return Architecture::define()
    ->skipRule(MyPreset::METHODS_MUST_HAVE_RETURN_TYPES)
    ->skip([
        MyPreset::METHODS_MUST_HAVE_RETURN_TYPES => ['src/Legacy/'],
    ])
    ->withPreset(new MyPreset());
```

## When To Use Each Extension Point

Use `rule()` when one project needs one extra check.

Use a custom `RuleInterface` class when the check itself is new behavior; add `FunctionRuleInterface` / `AnonymousFunctionRuleInterface` / `AnonymousClassRuleInterface` when it must also cover named functions, closures, or anonymous classes.

Extend `AbstractLayerAwareRule` when a rule must know the layer of a class other than the one under evaluation, such as the layer a dependency belongs to.

Use a custom `PresetInterface` class when several layers and rules should be applied together or reused across repositories.

Use a custom `LayerMatcherInterface` class when a layer is defined by what a class is, such as its parent class, rather than by its path or name. See [Class-Based Layers](../layers-and-rulesets/#class-based-layers).

Use `AbstractPhpParserFixableRule` with a `PhpParser\NodeVisitor` when a rule can rewrite the offending file; extend `AbstractTokenAwareVisitor` for that visitor when the fix targets punctuation or whitespace PHP-Parser records in no node.
