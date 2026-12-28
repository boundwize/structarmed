---
title: Available Rules
layout: default
nav_order: 5
---

# Available Rules
{: .no_toc }

StructArmed ships rule classes you can register directly in `structarmed.php`, replace inside presets, or reuse from custom presets.

## Contents
{: .no_toc }

1. TOC
{:toc}

## Using Built-In Rules Directly

Register built-in rules with `rule()` and give each rule a stable project-specific key.
No preset is loaded in this example, so the keys are defined by your configuration:

```php
<?php

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeFinalRule;
use Boundwize\StructArmed\Rule\Rules\Usage\MayNotUseClassRule;

return Architecture::define()
    ->layer('Domain', 'src/Domain/')
    ->rule(
        'domain.entities_must_be_final',
        new MustBeFinalRule(layer: 'Domain', classNamePattern: '/Entity$/')
    )
    ->rule(
        'domain.must_not_use_datetime',
        new MayNotUseClassRule(layer: 'Domain', forbiddenClass: DateTime::class)
    );
```

Rules can inspect named classes, interfaces, traits, and enums, including their members and dependencies. Each rule decides which kinds and layers it checks. Function rules and anonymous-class rules receive their corresponding node kinds. Composer and file rules evaluate project structure, such as `composer.json` PSR-4 mappings or source file contents.

The key identifies a registered rule in reports, skips, and baselines; it is separate from the rule class and its `layer` argument. Using `MustBeFinalRule` in the `Domain` layer does not require a `DddPreset` constant. The `domain.*` keys above belong to this configuration and do not imply missing built-in constants.

When you load a preset with `withPreset()` or `withPresets()`, use its [rule key constants](../presets/#rule-key-constants) to skip or replace the rules it registers. For reusable project rules, you can [create a custom preset](../custom-rules-and-presets/#custom-presets) and expose your own constants.

## Composer And PSR-4 Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\Composer`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="Psr4DirectoryExistsRule"></a>`Psr4DirectoryExistsRule` | `new Psr4DirectoryExistsRule()` | `composer.json` exists, is valid JSON, and every PSR-4 source path exists on disk. Supports `--fix` by removing mappings for missing directories. |
| <a id="Psr4EmptyNamespacePrefixRule"></a>`Psr4EmptyNamespacePrefixRule` | `new Psr4EmptyNamespacePrefixRule()` | `autoload` and `autoload-dev` PSR-4 mappings do not use an empty namespace prefix. |
| <a id="Psr4NamespaceRule"></a>`Psr4NamespaceRule` | `new Psr4NamespaceRule(layer: 'Source')` | A class name matches the namespace expected from its PSR-4 path. |
| <a id="Psr4RootPathRule"></a>`Psr4RootPathRule` | `new Psr4RootPathRule()` | PSR-4 mappings do not point directly to the project root. |
| <a id="Psr4SourcePathsRule"></a>`Psr4SourcePathsRule` | `new Psr4SourcePathsRule(sourcePaths: ['src/', 'tests/'])` | Configured source paths are present in `composer.json` PSR-4 mappings, either as a mapped path or as a directory under one (`src/Domain/` is covered by `src/`). |
{: .rule-table }

## File Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\File`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="Psr1PhpTagsRule"></a>`Psr1PhpTagsRule` | `new Psr1PhpTagsRule(sourcePaths: ['src/'])` | PHP files use only `<?php` and `<?=` tags. Supports `--fix`. |
| <a id="Psr1SymbolsOrSideEffectsRule"></a>`Psr1SymbolsOrSideEffectsRule` | `new Psr1SymbolsOrSideEffectsRule(sourcePaths: ['src/'])` | A file declares symbols or causes side effects, but does not do both. |
| <a id="Psr1ValidUtf8Rule"></a>`Psr1ValidUtf8Rule` | `new Psr1ValidUtf8Rule(sourcePaths: ['src/'])` | PHP files use valid UTF-8 encoding. |
| <a id="Psr1Utf8WithoutBomRule"></a>`Psr1Utf8WithoutBomRule` | `new Psr1Utf8WithoutBomRule(sourcePaths: ['src/'])` | PHP files do not start with a byte order mark. Supports `--fix`. |
| <a id="MustUseLowercaseKeywordConstantRule"></a>`MustUseLowercaseKeywordConstantRule` | `new MustUseLowercaseKeywordConstantRule(sourcePaths: ['src/'])` | PHP's special keyword constants `true`, `false`, and `null` use their canonical lowercase spelling. Fully qualified forms such as `\TRUE` are preserved as `\true`. Supports `--fix`. |
| <a id="AttributeMayNotHaveEmptyParenthesesRule"></a>`AttributeMayNotHaveEmptyParenthesesRule` | `new AttributeMayNotHaveEmptyParenthesesRule(sourcePaths: ['src/'])` | Attributes that pass no argument omit the parentheses after their name (`#[Foo]`, not `#[Foo()]`), per [PER Coding Style](https://www.php-fig.org/per/coding-style/#12-attributes). Parentheses holding a comment are left alone. Supports `--fix` by removing the empty parentheses. |
| <a id="LargeNumericLiteralMustUseSeparatorRule"></a>`LargeNumericLiteralMustUseSeparatorRule` | `new LargeNumericLiteralMustUseSeparatorRule(minimum: 1_000_000, sourcePaths: ['src/'])` | Plain decimal integer and float literals whose magnitude is at least `minimum` (default `1_000_000`, never below `1_000`) group their integer digits in threes with `_` separators, so `1000500.001` becomes `1_000_500.001`. Hexadecimal, octal, binary, exponent, and already separated literals are ignored. Supports `--fix`. |
{: .rule-table }

Pass `sourcePaths: null` or omit it to let the rule read PSR-4 paths from `composer.json`.

## Class Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\Class_`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="AnonymousClassMayNotHaveEmptyParenthesesRule"></a>`AnonymousClassMayNotHaveEmptyParenthesesRule` | `new AnonymousClassMayNotHaveEmptyParenthesesRule(layer: 'Source')` | Anonymous classes that pass no constructor argument omit the parentheses after `class` (`new class {}`, not `new class () {}`), per [PER Coding Style](https://www.php-fig.org/per/coding-style/#8-anonymous-classes). Supports `--fix` by removing the empty parentheses. |
| <a id="ApiMayNotBeInternalRule"></a>`ApiMayNotBeInternalRule` | `new ApiMayNotBeInternalRule(layer: 'Source')` | Class-likes in a layer are not tagged both `@api` and `@internal`, which contradict each other. |
| <a id="ApiMayNotExposeInternalRule"></a>`ApiMayNotExposeInternalRule` | `new ApiMayNotExposeInternalRule(layer: 'Source')` | Class-likes tagged `@api` in a layer do not name a scanned class-like tagged `@internal` in a public or protected method parameter, return type, property type, or typed constant. The message names the exposing member, such as `through method [pool]`, `through constant [DEFAULT_STATUS]`, or `through promoted param [pool]`; a private promoted property is reported through its constructor param, since callers must pass it. An explicitly typed `set` hook parameter is reported as a param, under the visibility the property is set with, so `private(set)` hides it. Unscanned types, docblock types, inherited members, and trait members are not checked. |
| <a id="ApiMayNotExtendInternalRule"></a>`ApiMayNotExtendInternalRule` | `new ApiMayNotExtendInternalRule(layer: 'Source')` | Classes and interfaces tagged `@api` in a layer do not extend a scanned class or interface tagged `@internal`, directly or through any parent, which would expose its members through the public API. Unscanned parents are skipped, as their docblock is unknown. |
| <a id="ClassConstantNameMustBeUpperCaseRule"></a>`ClassConstantNameMustBeUpperCaseRule` | `new ClassConstantNameMustBeUpperCaseRule(layer: 'Domain')` | Class, interface, and trait constants use upper case with underscore separators. Enums are skipped (PER Coding Style recommends PascalCase enum constants). |
| <a id="ClassImplementingInterfaceMustHaveSuffixRule"></a>`ClassImplementingInterfaceMustHaveSuffixRule` | `new ClassImplementingInterfaceMustHaveSuffixRule(layer: 'HTTP', interface: MiddlewareInterface::class, suffix: 'Middleware')` | Classes implementing a specific interface use the required suffix. |
| <a id="ClassNameMustBeStudlyCapsRule"></a>`ClassNameMustBeStudlyCapsRule` | `new ClassNameMustBeStudlyCapsRule(layer: 'Source')` | Class names use StudlyCaps. A reserved word written in StudlyCaps is accepted with leading or trailing underscores (`Class_`, `Empty_`, `_List`, `String_`), since PHP rejects the word itself as a class name. A lower case first letter is still a violation (`empty_`, `_list`). |
| <a id="ClassNameMustHaveSuffixRule"></a>`ClassNameMustHaveSuffixRule` | `new ClassNameMustHaveSuffixRule(layer: 'Controller', suffix: 'Controller')` | Classes in a layer have the required suffix. |
| <a id="ClassNameMustNotHavePrefixRule"></a>`ClassNameMustNotHavePrefixRule` | `new ClassNameMustNotHavePrefixRule(layer: 'Model', prefix: 'Model')` | Classes in a layer do not use a forbidden prefix. |
| <a id="EnumCaseMustBeOnOwnLineRule"></a>`EnumCaseMustBeOnOwnLineRule` | `new EnumCaseMustBeOnOwnLineRule(layer: 'Source')` | Each enum case is declared on its own line, sharing it with no other case, member, or brace of the enum, per [PER Coding Style](https://www.php-fig.org/per/coding-style/#9-enumerations). Supports `--fix` by moving the case onto its own line; comments between members stay with the member after them, and ordinary comments above cases that shared a line are repeated above each case (doc comments are not). |
| <a id="EnumCaseNameMustBePascalCaseRule"></a>`EnumCaseNameMustBePascalCaseRule` | `new EnumCaseNameMustBePascalCaseRule(layer: 'Source')` | Enum case names use PascalCase, per [PER Coding Style](https://www.php-fig.org/per/coding-style/#9-enumerations). |
| <a id="EnumCaseValueMustNotBeEmptyRule"></a>`EnumCaseValueMustNotBeEmptyRule` | `new EnumCaseValueMustNotBeEmptyRule(layer: 'Source')` | String-backed enum cases are not backed by an empty string (`case Pending = '';`). Cases whose value cannot be resolved statically are not checked. |
| <a id="EnumCaseValueMustNotHaveSurroundingWhitespaceRule"></a>`EnumCaseValueMustNotHaveSurroundingWhitespaceRule` | `new EnumCaseValueMustNotHaveSurroundingWhitespaceRule(layer: 'Source')` | String-backed enum cases are not backed by a value with leading or trailing whitespace (`' pending'`, `"active\t"`, `' '`), as stripped by PHP's native `trim()`. Whitespace inside the value (`'in progress'`) is accepted, and cases whose value cannot be resolved statically are not checked. |
| <a id="EnumConstantMayNotBeProtectedRule"></a>`EnumConstantMayNotBeProtectedRule` | `new EnumConstantMayNotBeProtectedRule(layer: 'Source')` | Enum constants are not declared `protected` — enums cannot be extended, so `private` is used instead, per [PER Coding Style](https://www.php-fig.org/per/coding-style/#9-enumerations). Supports `--fix` by changing `protected` to `private`. |
| <a id="EnumMethodMayNotBeProtectedRule"></a>`EnumMethodMayNotBeProtectedRule` | `new EnumMethodMayNotBeProtectedRule(layer: 'Source')` | Enum methods are not declared `protected` — enums cannot be extended, so `private` is used instead, per [PER Coding Style](https://www.php-fig.org/per/coding-style/#9-enumerations). Supports `--fix` by changing `protected` to `private`. |
| <a id="ExtendedClassMustBeAbstractOrInstantiatedRule"></a>`ExtendedClassMustBeAbstractOrInstantiatedRule` | `new ExtendedClassMustBeAbstractOrInstantiatedRule(layer: 'Source')` | Classes another scanned class extends are declared `abstract` unless they are also instantiated (`new X`, a `new self`/`new static`/`new parent` resolving to them, a constant class expression such as `new (X::class)` or `new ('App\X')`, a chained `(new ReflectionClass(X::class))->newInstance*()`, or use as an attribute such as `#[X]`). Type hints, `instanceof`, and `::class` keep working on an abstract class, so they do not count. Runtime-fed construction (`new $class` from a parameter, `unserialize()`, container factories) is outside the scanned-code boundary — exclude such factories' targets with rule-scoped `skip()` or `skipRule()`. `*Test` classes extending `PHPUnit\Framework\TestCase` are skipped: the PHPUnit runner instantiates them, so a test another test extends must stay concrete (`*TestCase` base classes are still checked). Supports `--fix` by adding the `abstract` modifier. |
| <a id="MaxDependencyCountRule"></a>`MaxDependencyCountRule` | `new MaxDependencyCountRule(layer: 'Controller', maxCount: 5)` | The declared constructor has at most `maxCount` parameters. Scalar and optional parameters count too. |
| <a id="MaxInterfaceMethodCountRule"></a>`MaxInterfaceMethodCountRule` | `new MaxInterfaceMethodCountRule(layer: 'Source', maxCount: 5)` | Interfaces in a layer declare at most `maxCount` methods. Only the methods the interface declares itself are counted: constants, property declarations, and the methods of the interfaces it extends are not, so small interfaces can still be composed into an aggregate one. |
| <a id="MaxExposedMethodCountRule"></a>`MaxExposedMethodCountRule` | `new MaxExposedMethodCountRule(layer: 'Source', maxCount: 20)` | Classes in a layer, abstract or concrete, declare at most `maxCount` public and protected methods: static methods, the constructor, and magic methods included. Private methods are not counted, since they are usually extracted from another method rather than a further responsibility. Inherited methods and methods imported from traits are not counted, and interfaces, traits, and enums are skipped. A structural hint that a class may carry more than one responsibility, not proof of it. |
| <a id="MayNotExtendClassRule"></a>`MayNotExtendClassRule` | `new MayNotExtendClassRule(layer: 'Domain', class: 'Illuminate\\Database\\Eloquent\\Model')` | Classes in a layer do not extend a forbidden class, directly or through any parent class. |
| <a id="MayNotImplementInterfaceRule"></a>`MayNotImplementInterfaceRule` | `new MayNotImplementInterfaceRule(layer: 'Domain', interface: JsonSerializable::class)` | Classes in a layer do not implement a forbidden interface. |
| <a id="MustBeFinalRule"></a>`MustBeFinalRule` | `new MustBeFinalRule(layer: 'Domain', classNamePattern: '/Entity$/')` | Matching concrete classes in a layer are declared `final`; abstract classes are skipped. Classes extended by another scanned class are skipped (making them `final` would break the child). Supports `--fix`. |
| <a id="MustBeUsedInterfaceRule"></a>`MustBeUsedInterfaceRule` | `new MustBeUsedInterfaceRule(layer: 'Source')` | Interfaces are implemented by a scanned class (directly or through inheritance), extended by another scanned interface, or referenced as a dependency (type hint, `instanceof`, `::class`, a class-name string, ...). Supports `--fix` by removing the unused interface (and deleting its file when only boilerplate remains). |
| <a id="MustBeInterfaceRule"></a>`MustBeInterfaceRule` | `new MustBeInterfaceRule(layer: 'Contract', classNamePattern: '/Interface$/')` | Matching declarations in a layer are interfaces. |
| <a id="MustBeUsedAbstractClassRule"></a>`MustBeUsedAbstractClassRule` | `new MustBeUsedAbstractClassRule(layer: 'Source')` | Abstract classes are extended by a scanned class or referenced as a dependency (type hint, `instanceof`, `::class`, static call, a class-name string, ...). Supports `--fix` by removing the unused abstract class (and deleting its file when only boilerplate remains). |
| <a id="MustBeUsedTraitRule"></a>`MustBeUsedTraitRule` | `new MustBeUsedTraitRule(layer: 'Source')` | Traits are used by a scanned class, trait, or enum, or referenced as a dependency (`::class`, static call, a class-name string, ...). Supports `--fix` by removing the unused trait (and deleting its file when only boilerplate remains). |
| <a id="MustDeclareConstantVisibilityRule"></a>`MustDeclareConstantVisibilityRule` | `new MustDeclareConstantVisibilityRule(layer: 'Source')` | Class constants declare `public`, `protected`, or `private`. Supports `--fix`. |
| <a id="MustDeclareMethodVisibilityRule"></a>`MustDeclareMethodVisibilityRule` | `new MustDeclareMethodVisibilityRule(layer: 'Source')` | Methods declare `public`, `protected`, or `private`. Supports `--fix`. |
| <a id="MustDeclarePropertyVisibilityRule"></a>`MustDeclarePropertyVisibilityRule` | `new MustDeclarePropertyVisibilityRule(layer: 'Source')` | Properties declare `public`, `protected`, or `private`. Supports `--fix`. |
| <a id="MustImplementInterfaceRule"></a>`MustImplementInterfaceRule` | `new MustImplementInterfaceRule(layer: 'HTTP', interface: RequestHandlerInterface::class, classNamePattern: '/Handler$/')` | Matching classes implement a required interface. |
| <a id="NamingConventionRule"></a>`NamingConventionRule` | `new NamingConventionRule(classNamePattern: '/Repository$/', mustBeInLayer: 'Infrastructure')` | Classes matching a name pattern belong to the expected layer. |
| <a id="OverriddenMethodMustPreserveParameterNamesRule"></a>`OverriddenMethodMustPreserveParameterNamesRule` | `new OverriddenMethodMustPreserveParameterNamesRule(layer: 'Source')` | A method that overrides a public or protected parent method, implements an interface method, or redeclares a parent interface's method keeps the parameter names of that contract, so callers passing [named arguments](https://www.php.net/manual/en/functions.arguments.php#functions.named-arguments) against the parent type keep working. Method names match case-insensitively, parameter names case-sensitively, position by position, against scanned parent classes and interfaces, direct and transitive. Additional optional parameters are allowed; constructors, private parent methods, and positions from the first variadic parameter on are not compared. Contracts that agree on a name are reported once; of two that disagree, the one the method does not follow is reported. Methods imported from a trait, or inherited unchanged and bound to a new interface by a subclass, are not compared. |
{: .rule-table }

`classNamePattern` and `excludePattern` are regular expressions matched against the fully-qualified class name.

## Fixable Rules

The following rules implement `Boundwize\StructArmed\Rule\FixableInterface` and can apply their changes when you run `vendor/bin/structarmed analyse --fix`.

| Rule | Automatic fix |
|---|---|
| `Psr4DirectoryExistsRule` | Removes PSR-4 mappings for missing directories. |
| `Psr1PhpTagsRule` | Normalizes invalid PHP opening tags. |
| `Psr1Utf8WithoutBomRule` | Removes the UTF-8 byte order mark. |
| `MustUseLowercaseKeywordConstantRule` | Lowercases `TRUE`, `FALSE`, and `NULL` keyword constants. |
| `LargeNumericLiteralMustUseSeparatorRule` | Adds `_` separators to large numeric literals. |
| `AttributeMayNotHaveEmptyParenthesesRule` | Removes empty parentheses from attributes that pass no arguments. |
| `AnonymousClassMayNotHaveEmptyParenthesesRule` | Removes empty parentheses from anonymous classes that pass no constructor arguments. |
| `EnumCaseMustBeOnOwnLineRule` | Moves an enum case that shares a line onto its own line. |
| `EnumConstantMayNotBeProtectedRule` | Changes a protected enum constant to private. |
| `EnumMethodMayNotBeProtectedRule` | Changes a protected enum method to private. |
| `ExtendedClassMustBeAbstractOrInstantiatedRule` | Adds the `abstract` modifier to an extended class that is not instantiated. |
| `MustBeFinalRule` | Adds the `final` modifier. |
| `MustBeUsedInterfaceRule` | Removes an unused interface, deleting its file when only boilerplate remains. |
| `MustBeUsedAbstractClassRule` | Removes an unused abstract class, deleting its file when only boilerplate remains. |
| `MustBeUsedTraitRule` | Removes an unused trait, deleting its file when only boilerplate remains. |
| `MustBeStaticAnonymousFunctionRule` | Adds `static` to a closure or arrow function that does not need object binding. |
| `MustBeUsedFunctionRule` | Removes an unused function and the `if (! function_exists(...))` guard it leaves empty, deleting its file when only boilerplate remains. |
| `MustDeclareConstantVisibilityRule` | Adds a missing constant visibility modifier. |
| `MustDeclareMethodVisibilityRule` | Adds a missing method visibility modifier. |
| `MustDeclarePropertyVisibilityRule` | Adds a missing property visibility modifier. |
{: .rule-table }

## Function Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\Function_`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="MustBeStaticAnonymousFunctionRule"></a>`MustBeStaticAnonymousFunctionRule` | `new MustBeStaticAnonymousFunctionRule(layer: 'Domain')` | Closures and arrow functions in a layer are declared `static`. Anonymous functions that read `$this` (directly or through a nested closure), call a non-static method declared in the current class-like through `self::` or `static::`, call the parent of the enclosing non-static method (`parent::run()` inside `run()`), or are directly object-bound with `Closure::bind()`, `bindTo()`, or `call()`, are skipped. Method lookup uses local declarations only, without reflection; unresolved methods remain eligible for conversion. Supports `--fix` by adding the `static` modifier. |
| <a id="MustBeUsedFunctionRule"></a>`MustBeUsedFunctionRule` | `new MustBeUsedFunctionRule(layer: 'Source', functionNamePattern: '/_helper$/')` | Named functions (optionally only those matching `functionNamePattern`) are called by a scanned scope (including as a first-class callable `helper(...)`) or referenced by a function-name string such as `'App\helper'`. A function calling only itself counts as unused. Supports `--fix` by removing the unused function, along with an `if (! function_exists(...))` guard left with an empty block and no `else`/`elseif` (and deleting its file when only boilerplate remains). |
| <a id="MustHaveReturnTypeFunctionRule"></a>`MustHaveReturnTypeFunctionRule` | `new MustHaveReturnTypeFunctionRule(layer: 'Helper')` | Named function declarations in a layer declare a return type. |
{: .rule-table }

`functionNamePattern` is an optional regular expression matched against the fully-qualified function name.

## Layer Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\Layer`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="MayNotDependOnRule"></a>`MayNotDependOnRule` | `new MayNotDependOnRule(from: 'Domain', to: 'Infrastructure', toPath: 'Infrastructure')` | Classes in one layer do not depend on classes from a forbidden layer. |
{: .rule-table }

`toPath` is optional and defaults to the forbidden layer name. It supplies a case-insensitive namespace-segment fallback when a dependency was not scanned or has no assigned layers. When a scanned dependency has layers, its layer membership determines the result.

## Method Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\Method`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="MaxCyclomaticComplexityRule"></a>`MaxCyclomaticComplexityRule` | `new MaxCyclomaticComplexityRule(layer: 'Controller', maxComplexity: 5)` | Method cyclomatic complexity is at most `maxComplexity`. |
| <a id="MaxMethodLengthRule"></a>`MaxMethodLengthRule` | `new MaxMethodLengthRule(layer: 'Controller', maxLines: 30)` | Method line count is at most `maxLines`. |
| <a id="MaxMethodNestingDepthRule"></a>`MaxMethodNestingDepthRule` | `new MaxMethodNestingDepthRule(layer: 'Source', maxDepth: 3)` | Control structures in a method body nest at most `maxDepth` levels deep. `if`, `for`, `foreach`, `while`, `do`, `switch`, and `try` each open a level; `elseif`, `else`, `else if`, `case`, `catch`, and `finally` are branches at the level of their structure. The body of an anonymous function or anonymous class written in the method is not counted. See [how nesting depth is counted](../presets/#how-nesting-depth-is-counted). |
| <a id="MaxMethodParameterCountRule"></a>`MaxMethodParameterCountRule` | `new MaxMethodParameterCountRule(layer: 'Source', maxCount: 5)` | A method declares at most `maxCount` parameters. Promoted, optional, and variadic parameters each count once; constructors and interface methods are checked too. |
| <a id="MethodNameMustBeCamelCaseRule"></a>`MethodNameMustBeCamelCaseRule` | `new MethodNameMustBeCamelCaseRule(layer: 'Source')` | Method names use camelCase. Magic methods are ignored. |
| <a id="MustHaveReturnTypeRule"></a>`MustHaveReturnTypeRule` | `new MustHaveReturnTypeRule(layer: 'Domain', classNamePattern: '/Service$/')` | Public methods declare a return type, except constructors and destructors. |
{: .rule-table }

## Usage Rules

Namespace: `Boundwize\StructArmed\Rule\Rules\Usage`.

| Rule | Constructor | Checks |
|---|---|---|
| <a id="MayNotCallFunctionRule"></a>`MayNotCallFunctionRule` | `new MayNotCallFunctionRule(layer: 'Domain', function: 'header')` | Classes in a layer do not call a forbidden function. |
| <a id="MayNotUseClassRule"></a>`MayNotUseClassRule` | `new MayNotUseClassRule(layer: 'Domain', forbiddenClass: DateTime::class)` | Classes in a layer do not depend on a forbidden class. |
| <a id="MayNotUseConstantRule"></a>`MayNotUseConstantRule` | `new MayNotUseConstantRule(layer: 'Domain', constant: 'PHP_EOL')` | Classes in a layer do not use a forbidden constant. |
| <a id="MayNotUseLanguageConstructRule"></a>`MayNotUseLanguageConstructRule` | `new MayNotUseLanguageConstructRule(layer: 'Domain', construct: 'echo')` | Classes in a layer do not use a forbidden language construct. |
| <a id="MayNotUseNamespaceRule"></a>`MayNotUseNamespaceRule` | `new MayNotUseNamespaceRule(layer: 'Domain', forbiddenNamespace: 'Doctrine\\ORM\\')` | Classes in a layer do not depend on a forbidden namespace. |
| <a id="MayNotUseSuperglobalsRule"></a>`MayNotUseSuperglobalsRule` | `new MayNotUseSuperglobalsRule(layer: 'Controller')` | Classes in a layer do not access superglobals directly. |
{: .rule-table }

`MayNotUseClassRule` and `MayNotUseNamespaceRule` also accept `classNamePattern` when only matching classes should be checked.

`MayNotCallFunctionRule` matches the function name case-insensitively. The backtick operator (`` `ls` ``) is identical to `shell_exec()`, so banning `shell_exec` catches it too.

`MayNotUseConstantRule` takes a global or namespaced constant name, such as `'PHP_EOL'` or `'Vendor\\Config\\DEBUG'`. An unqualified constant inside a namespace counts as both the constant of that namespace and the global constant of that name, as PHP only resolves it at runtime.

`MayNotUseLanguageConstructRule` accepts one of the following `construct` names: `echo`, `print`, `eval`, `isset`, `empty`, `unset`, `list`, `exit`, `die`, `include`, `include_once`, `require`, `require_once`. `die` is a pure alias of `exit`, so banning either spelling catches both. Pass `matchAlias: false` to match the configured spelling only, as the DDD and MVC presets do for their separate `*_no_die` and `*_no_exit` rules. The `include` / `include_once` / `require` / `require_once` constructs are distinct and are matched exactly.

## Preset Rule Keys

Every key a built-in preset registers is listed below with the rule class behind it. Each key is also a link target on this page, so a report can point at the documentation for a violation by appending the rule key to the page URL:

```text
https://boundwize.github.io/structarmed/available-rules/#ddd.safety.application_max_complexity
```

Each rule class above is a link target under its short class name too, such as `#MaxCyclomaticComplexityRule`.

Keys you choose yourself when [using built-in rules directly](#using-built-in-rules-directly), keys from custom presets, and the `ruleset.<Layer>` keys reported for [declarative rulesets](../layers-and-rulesets/#declarative-rulesets) have no target here.

A preset that builds on another one, such as `Preset::PSR12()` on PSR-1 and PSR-4, registers the keys of that preset too; each key is listed once, under the preset that owns it. A `—` in the Constant column marks a key without a [rule key constant](../presets/#rule-key-constants); pass the string to `skipRule()` or `replaceRule()` instead.

### PSR-4 Preset Keys

Registered by `Preset::PSR4()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="psr4.classes.must_match_composer"></a>`psr4.classes.must_match_composer` | `Psr4Preset::CLASSES_MUST_MATCH_COMPOSER` | [`Psr4NamespaceRule`](#Psr4NamespaceRule) |
| <a id="psr4.source_paths.must_be_in_composer"></a>`psr4.source_paths.must_be_in_composer` | `Psr4Preset::SOURCE_PATHS_MUST_BE_IN_COMPOSER` | [`Psr4SourcePathsRule`](#Psr4SourcePathsRule) |
| <a id="psr4.source_paths.must_exist_on_disk"></a>`psr4.source_paths.must_exist_on_disk` | `Psr4Preset::SOURCE_PATHS_MUST_EXIST_ON_DISK` | [`Psr4DirectoryExistsRule`](#Psr4DirectoryExistsRule) |
| <a id="psr4.source_paths.must_not_be_root"></a>`psr4.source_paths.must_not_be_root` | `Psr4Preset::SOURCE_PATHS_MUST_NOT_BE_ROOT` | [`Psr4RootPathRule`](#Psr4RootPathRule) |
| <a id="psr4.namespace_prefix.must_not_be_empty"></a>`psr4.namespace_prefix.must_not_be_empty` | `Psr4Preset::NAMESPACE_PREFIX_MUST_NOT_BE_EMPTY` | [`Psr4EmptyNamespacePrefixRule`](#Psr4EmptyNamespacePrefixRule) |

### PSR-1 Preset Keys

Registered by `Preset::PSR1()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="psr1.files.must_use_valid_tags"></a>`psr1.files.must_use_valid_tags` | `Psr1Preset::FILES_MUST_USE_VALID_TAGS` | [`Psr1PhpTagsRule`](#Psr1PhpTagsRule) |
| <a id="psr1.files.must_use_valid_utf8"></a>`psr1.files.must_use_valid_utf8` | `Psr1Preset::FILES_MUST_USE_VALID_UTF8` | [`Psr1ValidUtf8Rule`](#Psr1ValidUtf8Rule) |
| <a id="psr1.files.must_use_utf8_without_bom"></a>`psr1.files.must_use_utf8_without_bom` | `Psr1Preset::FILES_MUST_USE_UTF8_WITHOUT_BOM` | [`Psr1Utf8WithoutBomRule`](#Psr1Utf8WithoutBomRule) |
| <a id="psr1.files.should_declare_symbols_or_side_effects"></a>`psr1.files.should_declare_symbols_or_side_effects` | `Psr1Preset::FILES_SHOULD_DECLARE_SYMBOLS_OR_SIDE_EFFECTS` | [`Psr1SymbolsOrSideEffectsRule`](#Psr1SymbolsOrSideEffectsRule) |
| <a id="psr1.classes.must_be_studly_caps"></a>`psr1.classes.must_be_studly_caps` | `Psr1Preset::CLASSES_MUST_BE_STUDLY_CAPS` | [`ClassNameMustBeStudlyCapsRule`](#ClassNameMustBeStudlyCapsRule) |
| <a id="psr1.class_constants.must_be_upper_case"></a>`psr1.class_constants.must_be_upper_case` | `Psr1Preset::CLASS_CONSTANTS_MUST_BE_UPPER_CASE` | [`ClassConstantNameMustBeUpperCaseRule`](#ClassConstantNameMustBeUpperCaseRule) |
| <a id="psr1.methods.must_be_camel_case"></a>`psr1.methods.must_be_camel_case` | `Psr1Preset::METHODS_MUST_BE_CAMEL_CASE` | [`MethodNameMustBeCamelCaseRule`](#MethodNameMustBeCamelCaseRule) |

### PSR-12 Preset Keys

Registered by `Preset::PSR12()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="psr12.files.must_use_lowercase_keyword_constants"></a>`psr12.files.must_use_lowercase_keyword_constants` | `Psr12Preset::FILES_MUST_USE_LOWERCASE_KEYWORD_CONSTANTS` | [`MustUseLowercaseKeywordConstantRule`](#MustUseLowercaseKeywordConstantRule) |
| <a id="psr12.methods.must_declare_visibility"></a>`psr12.methods.must_declare_visibility` | `Psr12Preset::METHODS_MUST_DECLARE_VISIBILITY` | [`MustDeclareMethodVisibilityRule`](#MustDeclareMethodVisibilityRule) |
| <a id="psr12.constants.must_declare_visibility"></a>`psr12.constants.must_declare_visibility` | `Psr12Preset::CONSTANTS_MUST_DECLARE_VISIBILITY` | [`MustDeclareConstantVisibilityRule`](#MustDeclareConstantVisibilityRule) |
| <a id="psr12.properties.must_declare_visibility"></a>`psr12.properties.must_declare_visibility` | `Psr12Preset::PROPERTIES_MUST_DECLARE_VISIBILITY` | [`MustDeclarePropertyVisibilityRule`](#MustDeclarePropertyVisibilityRule) |

### PER Preset Keys

Registered by `Preset::PER()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="per.enum_cases.must_be_pascal_case"></a>`per.enum_cases.must_be_pascal_case` | `PerPreset::ENUM_CASES_MUST_BE_PASCAL_CASE` | [`EnumCaseNameMustBePascalCaseRule`](#EnumCaseNameMustBePascalCaseRule) |
| <a id="per.enum_methods.may_not_be_protected"></a>`per.enum_methods.may_not_be_protected` | `PerPreset::ENUM_METHODS_MAY_NOT_BE_PROTECTED` | [`EnumMethodMayNotBeProtectedRule`](#EnumMethodMayNotBeProtectedRule) |
| <a id="per.enum_constants.may_not_be_protected"></a>`per.enum_constants.may_not_be_protected` | `PerPreset::ENUM_CONSTANTS_MAY_NOT_BE_PROTECTED` | [`EnumConstantMayNotBeProtectedRule`](#EnumConstantMayNotBeProtectedRule) |
| <a id="per.anonymous_classes.may_not_have_empty_parentheses"></a>`per.anonymous_classes.may_not_have_empty_parentheses` | `PerPreset::ANONYMOUS_CLASSES_MAY_NOT_HAVE_EMPTY_PARENTHESES` | [`AnonymousClassMayNotHaveEmptyParenthesesRule`](#AnonymousClassMayNotHaveEmptyParenthesesRule) |
| <a id="per.enum_cases.must_be_on_own_line"></a>`per.enum_cases.must_be_on_own_line` | `PerPreset::ENUM_CASES_MUST_BE_ON_OWN_LINE` | [`EnumCaseMustBeOnOwnLineRule`](#EnumCaseMustBeOnOwnLineRule) |
| <a id="per.attributes.may_not_have_empty_parentheses"></a>`per.attributes.may_not_have_empty_parentheses` | `PerPreset::ATTRIBUTES_MAY_NOT_HAVE_EMPTY_PARENTHESES` | [`AttributeMayNotHaveEmptyParenthesesRule`](#AttributeMayNotHaveEmptyParenthesesRule) |

### PSR-15 Preset Keys

Registered by `Preset::PSR15()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="psr15.middleware.must_implement_middleware_interface"></a>`psr15.middleware.must_implement_middleware_interface` | `Psr15Preset::MIDDLEWARE_MUST_IMPLEMENT_MIDDLEWARE_INTERFACE` | [`MustImplementInterfaceRule`](#MustImplementInterfaceRule) |
| <a id="psr15.handler.must_implement_request_handler_interface"></a>`psr15.handler.must_implement_request_handler_interface` | `Psr15Preset::HANDLER_MUST_IMPLEMENT_REQUEST_HANDLER_INTERFACE` | [`MustImplementInterfaceRule`](#MustImplementInterfaceRule) |
| <a id="psr15.middleware_interface_implementation.must_have_middleware_suffix"></a>`psr15.middleware_interface_implementation.must_have_middleware_suffix` | `Psr15Preset::MIDDLEWARE_INTERFACE_IMPLEMENTATION_MUST_HAVE_MIDDLEWARE_SUFFIX` | [`ClassImplementingInterfaceMustHaveSuffixRule`](#ClassImplementingInterfaceMustHaveSuffixRule) |
| <a id="psr15.request_handler_interface_implementation.must_have_handler_suffix"></a>`psr15.request_handler_interface_implementation.must_have_handler_suffix` | `Psr15Preset::REQUEST_HANDLER_INTERFACE_IMPLEMENTATION_MUST_HAVE_HANDLER_SUFFIX` | [`ClassImplementingInterfaceMustHaveSuffixRule`](#ClassImplementingInterfaceMustHaveSuffixRule) |

### MVC Preset Keys

Registered by `Preset::MVC()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="mvc.layer.model_not_depend_controller"></a>`mvc.layer.model_not_depend_controller` | `MvcPreset::MODEL_NOT_DEPEND_CONTROLLER` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="mvc.layer.model_not_depend_view"></a>`mvc.layer.model_not_depend_view` | `MvcPreset::MODEL_NOT_DEPEND_VIEW` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="mvc.layer.view_not_depend_controller"></a>`mvc.layer.view_not_depend_controller` | `MvcPreset::VIEW_NOT_DEPEND_CONTROLLER` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="mvc.layer.view_not_depend_model"></a>`mvc.layer.view_not_depend_model` | `MvcPreset::VIEW_NOT_DEPEND_MODEL` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="mvc.controller.name_must_end_with_controller"></a>`mvc.controller.name_must_end_with_controller` | `MvcPreset::CONTROLLER_NAME_MUST_END_WITH_CONTROLLER` | [`ClassNameMustHaveSuffixRule`](#ClassNameMustHaveSuffixRule) |
| <a id="mvc.controller.must_be_final"></a>`mvc.controller.must_be_final` | `MvcPreset::CONTROLLER_MUST_BE_FINAL` | [`MustBeFinalRule`](#MustBeFinalRule) |
| <a id="mvc.controller.max_complexity"></a>`mvc.controller.max_complexity` | `MvcPreset::CONTROLLER_MAX_COMPLEXITY` | [`MaxCyclomaticComplexityRule`](#MaxCyclomaticComplexityRule) |
| <a id="mvc.controller.max_method_length"></a>`mvc.controller.max_method_length` | `MvcPreset::CONTROLLER_MAX_METHOD_LENGTH` | [`MaxMethodLengthRule`](#MaxMethodLengthRule) |
| <a id="mvc.controller.max_dependencies"></a>`mvc.controller.max_dependencies` | `MvcPreset::CONTROLLER_MAX_DEPENDENCIES` | [`MaxDependencyCountRule`](#MaxDependencyCountRule) |
| <a id="mvc.controller.no_pdo"></a>`mvc.controller.no_pdo` | `MvcPreset::CONTROLLER_NO_PDO` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="mvc.controller.no_doctrine_orm"></a>`mvc.controller.no_doctrine_orm` | `MvcPreset::CONTROLLER_NO_DOCTRINE_ORM` | [`MayNotUseNamespaceRule`](#MayNotUseNamespaceRule) |
| <a id="mvc.controller.no_superglobals"></a>`mvc.controller.no_superglobals` | `MvcPreset::CONTROLLER_NO_SUPERGLOBALS` | [`MayNotUseSuperglobalsRule`](#MayNotUseSuperglobalsRule) |
| <a id="mvc.controller.must_have_return_types"></a>`mvc.controller.must_have_return_types` | `MvcPreset::CONTROLLER_MUST_HAVE_RETURN_TYPES` | [`MustHaveReturnTypeRule`](#MustHaveReturnTypeRule) |
| <a id="mvc.model.name_must_not_start_with_model"></a>`mvc.model.name_must_not_start_with_model` | `MvcPreset::MODEL_NAME_MUST_NOT_START_WITH_MODEL` | [`ClassNameMustNotHavePrefixRule`](#ClassNameMustNotHavePrefixRule) |
| <a id="mvc.model.no_echo"></a>`mvc.model.no_echo` | `MvcPreset::MODEL_NO_ECHO` | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.model.no_print"></a>`mvc.model.no_print` | `MvcPreset::MODEL_NO_PRINT` | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.model.no_header"></a>`mvc.model.no_header` | `MvcPreset::MODEL_NO_HEADER` | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.model.no_superglobals"></a>`mvc.model.no_superglobals` | `MvcPreset::MODEL_NO_SUPERGLOBALS` | [`MayNotUseSuperglobalsRule`](#MayNotUseSuperglobalsRule) |
| <a id="mvc.model.no_datetime"></a>`mvc.model.no_datetime` | `MvcPreset::MODEL_NO_DATETIME` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="mvc.model.must_have_return_types"></a>`mvc.model.must_have_return_types` | `MvcPreset::MODEL_MUST_HAVE_RETURN_TYPES` | [`MustHaveReturnTypeRule`](#MustHaveReturnTypeRule) |
| <a id="mvc.view.max_complexity"></a>`mvc.view.max_complexity` | `MvcPreset::VIEW_MAX_COMPLEXITY` | [`MaxCyclomaticComplexityRule`](#MaxCyclomaticComplexityRule) |
| <a id="mvc.view.no_pdo"></a>`mvc.view.no_pdo` | `MvcPreset::VIEW_NO_PDO` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="mvc.view.no_doctrine_orm"></a>`mvc.view.no_doctrine_orm` | `MvcPreset::VIEW_NO_DOCTRINE_ORM` | [`MayNotUseNamespaceRule`](#MayNotUseNamespaceRule) |
| <a id="mvc.view.no_header"></a>`mvc.view.no_header` | `MvcPreset::VIEW_NO_HEADER` | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.view.no_superglobals"></a>`mvc.view.no_superglobals` | `MvcPreset::VIEW_NO_SUPERGLOBALS` | [`MayNotUseSuperglobalsRule`](#MayNotUseSuperglobalsRule) |
| <a id="mvc.service.must_be_final"></a>`mvc.service.must_be_final` | `MvcPreset::SERVICE_MUST_BE_FINAL` | [`MustBeFinalRule`](#MustBeFinalRule) |
| <a id="mvc.service.no_echo"></a>`mvc.service.no_echo` | `MvcPreset::SERVICE_NO_ECHO` | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.service.no_header"></a>`mvc.service.no_header` | `MvcPreset::SERVICE_NO_HEADER` | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.service.no_superglobals"></a>`mvc.service.no_superglobals` | `MvcPreset::SERVICE_NO_SUPERGLOBALS` | [`MayNotUseSuperglobalsRule`](#MayNotUseSuperglobalsRule) |
| <a id="mvc.service.must_have_return_types"></a>`mvc.service.must_have_return_types` | `MvcPreset::SERVICE_MUST_HAVE_RETURN_TYPES` | [`MustHaveReturnTypeRule`](#MustHaveReturnTypeRule) |
| <a id="mvc.helper.must_have_return_types"></a>`mvc.helper.must_have_return_types` | `MvcPreset::HELPER_MUST_HAVE_RETURN_TYPES` | [`MustHaveReturnTypeFunctionRule`](#MustHaveReturnTypeFunctionRule) |
| <a id="mvc.safety.controller_no_dd"></a>`mvc.safety.controller_no_dd` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.controller_no_dump"></a>`mvc.safety.controller_no_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.controller_no_var_dump"></a>`mvc.safety.controller_no_var_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.controller_no_print_r"></a>`mvc.safety.controller_no_print_r` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.controller_no_var_export"></a>`mvc.safety.controller_no_var_export` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.controller_no_die"></a>`mvc.safety.controller_no_die` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.controller_no_exit"></a>`mvc.safety.controller_no_exit` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.model_no_dd"></a>`mvc.safety.model_no_dd` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.model_no_dump"></a>`mvc.safety.model_no_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.model_no_var_dump"></a>`mvc.safety.model_no_var_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.model_no_print_r"></a>`mvc.safety.model_no_print_r` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.model_no_var_export"></a>`mvc.safety.model_no_var_export` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.model_no_die"></a>`mvc.safety.model_no_die` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.model_no_exit"></a>`mvc.safety.model_no_exit` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.view_no_dd"></a>`mvc.safety.view_no_dd` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.view_no_dump"></a>`mvc.safety.view_no_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.view_no_var_dump"></a>`mvc.safety.view_no_var_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.view_no_print_r"></a>`mvc.safety.view_no_print_r` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.view_no_var_export"></a>`mvc.safety.view_no_var_export` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.view_no_die"></a>`mvc.safety.view_no_die` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.view_no_exit"></a>`mvc.safety.view_no_exit` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.service_no_dd"></a>`mvc.safety.service_no_dd` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.service_no_dump"></a>`mvc.safety.service_no_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.service_no_var_dump"></a>`mvc.safety.service_no_var_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.service_no_print_r"></a>`mvc.safety.service_no_print_r` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.service_no_var_export"></a>`mvc.safety.service_no_var_export` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="mvc.safety.service_no_die"></a>`mvc.safety.service_no_die` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="mvc.safety.service_no_exit"></a>`mvc.safety.service_no_exit` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |

### DDD Preset Keys

Registered by `Preset::DDD()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="ddd.layer.domain_not_depend_application"></a>`ddd.layer.domain_not_depend_application` | `DddPreset::DOMAIN_NOT_DEPEND_APPLICATION` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="ddd.layer.domain_not_depend_infrastructure"></a>`ddd.layer.domain_not_depend_infrastructure` | `DddPreset::DOMAIN_NOT_DEPEND_INFRASTRUCTURE` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="ddd.layer.application_not_depend_infrastructure"></a>`ddd.layer.application_not_depend_infrastructure` | `DddPreset::APPLICATION_NOT_DEPEND_INFRASTRUCTURE` | [`MayNotDependOnRule`](#MayNotDependOnRule) |
| <a id="ddd.entity.must_be_final"></a>`ddd.entity.must_be_final` | `DddPreset::ENTITY_MUST_BE_FINAL` | [`MustBeFinalRule`](#MustBeFinalRule) |
| <a id="ddd.entity.must_have_return_types"></a>`ddd.entity.must_have_return_types` | `DddPreset::ENTITY_MUST_HAVE_RETURN_TYPES` | [`MustHaveReturnTypeRule`](#MustHaveReturnTypeRule) |
| <a id="ddd.value_object.must_be_final"></a>`ddd.value_object.must_be_final` | `DddPreset::VALUE_OBJECT_MUST_BE_FINAL` | [`MustBeFinalRule`](#MustBeFinalRule) |
| <a id="ddd.value_object.no_datetime"></a>`ddd.value_object.no_datetime` | `DddPreset::VALUE_OBJECT_NO_DATETIME` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="ddd.repository.domain_must_not_extend_doctrine_entity_repository"></a>`ddd.repository.domain_must_not_extend_doctrine_entity_repository` | `DddPreset::DOMAIN_MUST_NOT_EXTEND_DOCTRINE_ENTITY_REPOSITORY` | [`MayNotExtendClassRule`](#MayNotExtendClassRule) |
| <a id="ddd.repository.must_be_interface"></a>`ddd.repository.must_be_interface` | `DddPreset::REPOSITORY_MUST_BE_INTERFACE` | [`MustBeInterfaceRule`](#MustBeInterfaceRule) |
| <a id="ddd.repository.implementation_in_infrastructure"></a>`ddd.repository.implementation_in_infrastructure` | `DddPreset::REPOSITORY_IMPL_IN_INFRASTRUCTURE` | [`NamingConventionRule`](#NamingConventionRule) |
| <a id="ddd.service.domain_service_in_domain"></a>`ddd.service.domain_service_in_domain` | `DddPreset::DOMAIN_SERVICE_IN_DOMAIN` | [`NamingConventionRule`](#NamingConventionRule) |
| <a id="ddd.service.app_service_in_application"></a>`ddd.service.app_service_in_application` | `DddPreset::APP_SERVICE_IN_APPLICATION` | [`NamingConventionRule`](#NamingConventionRule) |
| <a id="ddd.event.must_be_final"></a>`ddd.event.must_be_final` | `DddPreset::EVENT_MUST_BE_FINAL` | [`MustBeFinalRule`](#MustBeFinalRule) |
| <a id="ddd.event.must_be_in_domain"></a>`ddd.event.must_be_in_domain` | `DddPreset::EVENT_IN_DOMAIN` | [`NamingConventionRule`](#NamingConventionRule) |
| <a id="ddd.event.no_datetime"></a>`ddd.event.no_datetime` | `DddPreset::EVENT_NO_DATETIME` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="ddd.safety.domain_no_datetime"></a>`ddd.safety.domain_no_datetime` | `DddPreset::DOMAIN_NO_DATETIME` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="ddd.safety.domain_no_base_exception"></a>`ddd.safety.domain_no_base_exception` | `DddPreset::DOMAIN_NO_BASE_EXCEPTION` | [`MayNotUseClassRule`](#MayNotUseClassRule) |
| <a id="ddd.safety.domain_no_json_serializable"></a>`ddd.safety.domain_no_json_serializable` | `DddPreset::DOMAIN_NO_JSON_SERIALIZABLE` | [`MayNotImplementInterfaceRule`](#MayNotImplementInterfaceRule) |
| <a id="ddd.safety.domain_no_stdin"></a>`ddd.safety.domain_no_stdin` | — | [`MayNotUseConstantRule`](#MayNotUseConstantRule) |
| <a id="ddd.safety.domain_no_stdout"></a>`ddd.safety.domain_no_stdout` | — | [`MayNotUseConstantRule`](#MayNotUseConstantRule) |
| <a id="ddd.safety.domain_no_stderr"></a>`ddd.safety.domain_no_stderr` | — | [`MayNotUseConstantRule`](#MayNotUseConstantRule) |
| <a id="ddd.safety.domain_max_complexity"></a>`ddd.safety.domain_max_complexity` | — | [`MaxCyclomaticComplexityRule`](#MaxCyclomaticComplexityRule) |
| <a id="ddd.safety.domain_max_method_length"></a>`ddd.safety.domain_max_method_length` | — | [`MaxMethodLengthRule`](#MaxMethodLengthRule) |
| <a id="ddd.safety.domain_no_dd"></a>`ddd.safety.domain_no_dd` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.domain_no_dump"></a>`ddd.safety.domain_no_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.domain_no_var_dump"></a>`ddd.safety.domain_no_var_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.domain_no_print_r"></a>`ddd.safety.domain_no_print_r` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.domain_no_die"></a>`ddd.safety.domain_no_die` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="ddd.safety.domain_no_exit"></a>`ddd.safety.domain_no_exit` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="ddd.safety.application_max_complexity"></a>`ddd.safety.application_max_complexity` | — | [`MaxCyclomaticComplexityRule`](#MaxCyclomaticComplexityRule) |
| <a id="ddd.safety.application_max_method_length"></a>`ddd.safety.application_max_method_length` | — | [`MaxMethodLengthRule`](#MaxMethodLengthRule) |
| <a id="ddd.safety.application_no_dd"></a>`ddd.safety.application_no_dd` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.application_no_dump"></a>`ddd.safety.application_no_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.application_no_var_dump"></a>`ddd.safety.application_no_var_dump` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.application_no_print_r"></a>`ddd.safety.application_no_print_r` | — | [`MayNotCallFunctionRule`](#MayNotCallFunctionRule) |
| <a id="ddd.safety.application_no_die"></a>`ddd.safety.application_no_die` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |
| <a id="ddd.safety.application_no_exit"></a>`ddd.safety.application_no_exit` | — | [`MayNotUseLanguageConstructRule`](#MayNotUseLanguageConstructRule) |

### YAGNI Preset Keys

Registered by `Preset::YAGNI()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="yagni.interface.must_be_used"></a>`yagni.interface.must_be_used` | `YagniPreset::INTERFACE_MUST_BE_USED` | [`MustBeUsedInterfaceRule`](#MustBeUsedInterfaceRule) |
| <a id="yagni.abstract_class.must_be_used"></a>`yagni.abstract_class.must_be_used` | `YagniPreset::ABSTRACT_CLASS_MUST_BE_USED` | [`MustBeUsedAbstractClassRule`](#MustBeUsedAbstractClassRule) |
| <a id="yagni.trait.must_be_used"></a>`yagni.trait.must_be_used` | `YagniPreset::TRAIT_MUST_BE_USED` | [`MustBeUsedTraitRule`](#MustBeUsedTraitRule) |
| <a id="yagni.extended_class.must_be_abstract_or_instantiated"></a>`yagni.extended_class.must_be_abstract_or_instantiated` | `YagniPreset::EXTENDED_CLASS_MUST_BE_ABSTRACT_OR_INSTANTIATED` | [`ExtendedClassMustBeAbstractOrInstantiatedRule`](#ExtendedClassMustBeAbstractOrInstantiatedRule) |
| <a id="yagni.function.must_be_used"></a>`yagni.function.must_be_used` | `YagniPreset::FUNCTION_MUST_BE_USED` | [`MustBeUsedFunctionRule`](#MustBeUsedFunctionRule) |

### Code Quality Preset Keys

Registered by `Preset::CODEQUALITY()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="code_quality.anonymous_functions.must_be_static"></a>`code_quality.anonymous_functions.must_be_static` | `CodeQualityPreset::ANONYMOUS_FUNCTIONS_MUST_BE_STATIC` | [`MustBeStaticAnonymousFunctionRule`](#MustBeStaticAnonymousFunctionRule) |
| <a id="code_quality.large_numeric_literals.must_use_separator"></a>`code_quality.large_numeric_literals.must_use_separator` | `CodeQualityPreset::LARGE_NUMERIC_LITERALS_MUST_USE_SEPARATOR` | [`LargeNumericLiteralMustUseSeparatorRule`](#LargeNumericLiteralMustUseSeparatorRule) |

### Stability Preset Keys

Registered by `Preset::STABILITY()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="stability.api.may_not_be_internal"></a>`stability.api.may_not_be_internal` | `StabilityPreset::API_MAY_NOT_BE_INTERNAL` | [`ApiMayNotBeInternalRule`](#ApiMayNotBeInternalRule) |
| <a id="stability.api.may_not_extend_internal"></a>`stability.api.may_not_extend_internal` | `StabilityPreset::API_MAY_NOT_EXTEND_INTERNAL` | [`ApiMayNotExtendInternalRule`](#ApiMayNotExtendInternalRule) |
| <a id="stability.api.may_not_expose_internal"></a>`stability.api.may_not_expose_internal` | `StabilityPreset::API_MAY_NOT_EXPOSE_INTERNAL` | [`ApiMayNotExposeInternalRule`](#ApiMayNotExposeInternalRule) |

### Enum Preset Keys

Registered by `Preset::ENUM()`.

| Key | Constant | Rule |
|---|---|---|
| <a id="enum.case_value.must_not_be_empty"></a>`enum.case_value.must_not_be_empty` | `EnumPreset::CASE_VALUE_MUST_NOT_BE_EMPTY` | [`EnumCaseValueMustNotBeEmptyRule`](#EnumCaseValueMustNotBeEmptyRule) |
| <a id="enum.case_value.must_not_have_surrounding_whitespace"></a>`enum.case_value.must_not_have_surrounding_whitespace` | `EnumPreset::CASE_VALUE_MUST_NOT_HAVE_SURROUNDING_WHITESPACE` | [`EnumCaseValueMustNotHaveSurroundingWhitespaceRule`](#EnumCaseValueMustNotHaveSurroundingWhitespaceRule) |

### SOLID Preset Keys

Registered by `Preset::SOLID()`, one rule per principle, in principle order.

| Key | Constant | Rule |
|---|---|---|
| <a id="solid.class.max_exposed_method_count"></a>`solid.class.max_exposed_method_count` | `SolidPreset::CLASS_MAX_EXPOSED_METHOD_COUNT` | [`MaxExposedMethodCountRule`](#MaxExposedMethodCountRule) |
| <a id="solid.class.must_be_final"></a>`solid.class.must_be_final` | `SolidPreset::CLASS_MUST_BE_FINAL` | [`MustBeFinalRule`](#MustBeFinalRule) |
| <a id="solid.method.must_preserve_parameter_names"></a>`solid.method.must_preserve_parameter_names` | `SolidPreset::OVERRIDDEN_METHOD_MUST_PRESERVE_PARAMETER_NAMES` | [`OverriddenMethodMustPreserveParameterNamesRule`](#OverriddenMethodMustPreserveParameterNamesRule) |
| <a id="solid.interface.max_method_count"></a>`solid.interface.max_method_count` | `SolidPreset::INTERFACE_MAX_METHOD_COUNT` | [`MaxInterfaceMethodCountRule`](#MaxInterfaceMethodCountRule) |
| <a id="solid.class.max_dependency_count"></a>`solid.class.max_dependency_count` | `SolidPreset::CLASS_MAX_DEPENDENCY_COUNT` | [`MaxDependencyCountRule`](#MaxDependencyCountRule) |

### KISS Preset Keys

Registered by `Preset::KISS()`. See [KISS Preset](../presets/#kiss-preset) for how each limit is counted.

| Key | Constant | Rule |
|---|---|---|
| <a id="kiss.method.max_cyclomatic_complexity"></a>`kiss.method.max_cyclomatic_complexity` | `KissPreset::METHOD_MAX_CYCLOMATIC_COMPLEXITY` | [`MaxCyclomaticComplexityRule`](#MaxCyclomaticComplexityRule) |
| <a id="kiss.method.max_length"></a>`kiss.method.max_length` | `KissPreset::METHOD_MAX_LENGTH` | [`MaxMethodLengthRule`](#MaxMethodLengthRule) |
| <a id="kiss.method.max_parameter_count"></a>`kiss.method.max_parameter_count` | `KissPreset::METHOD_MAX_PARAMETER_COUNT` | [`MaxMethodParameterCountRule`](#MaxMethodParameterCountRule) |
| <a id="kiss.method.max_nesting_depth"></a>`kiss.method.max_nesting_depth` | `KissPreset::METHOD_MAX_NESTING_DEPTH` | [`MaxMethodNestingDepthRule`](#MaxMethodNestingDepthRule) |
