---
title: Recipes
layout: default
nav_order: 12
---

# Recipes

Short answers to recurring questions that the other pages do not cover.

<div class="recipe-tabs">

<input type="radio" name="recipe-tabs" id="recipe-tab-tips" checked>
<label for="recipe-tab-tips">Tips And Tricks</label>
<div class="recipe-tab-panel" markdown="1">

**Everything is a layer**

A layer is a named collection of code, [defined](../layers-and-rulesets/) by path (`layer()`), by name (`layerPattern()`), or by a declaration matcher (`layerMatcher()`). The same class or function can belong to several of them. `Source` is a layer too, and it always exists: unless you give it paths, it covers the PSR-4 paths of `composer.json`.

So the scope of a rule is only a choice of layer name:

```php
// Only the code of the Domain layer.
->rule('domain.must_be_final', new MustBeFinalRule(layer: 'Domain'))

// All the code of the Source layer.
->rule('source.must_be_final', new MustBeFinalRule(layer: 'Source'))
```

</div>

<input type="radio" name="recipe-tabs" id="recipe-tab-use-cases">
<label for="recipe-tab-use-cases">Common Use Cases</label>
<div class="recipe-tab-panel" markdown="1">

**Combine a broad rule with a narrower one**

Layers can overlap, so rules stack. Register the broad rule on `Source` and the stricter one on the layer that needs it. Code in both layers is checked by both rules:

```php
->rule('source.must_be_final', new MustBeFinalRule(layer: 'Source'))
->rule('domain.max_dependency_count', new MaxDependencyCountRule(layer: 'Domain', maxCount: 3))
```


**Catch a dependency that is only named in a docblock**

A fully qualified class name used only as a docblock type is invisible to rulesets by default:

```php
namespace App\Modules\Membership\Events;

use Illuminate\Database\Eloquent\Collection;

final readonly class MembershipCancelled
{
    /**
     * @param Collection<
     *     int,
     *     \App\Modules\LocalGroup\Models\LocalGroup
     * > $localGroups
     */
    public function __construct(
        public Collection $localGroups,
    ) {}
}
```

Turn on [docblock dependencies](../configuration/#docblock-dependencies) to make `App\Modules\LocalGroup\Models\LocalGroup` a dependency of `MembershipCancelled`, even though it only appears as a generic type argument:

```php
return Architecture::define()
    ->withDocblockDependencies()
    ->layer('Membership', 'app/Modules/Membership/')
    ->layer('LocalGroup', 'app/Modules/LocalGroup/')
    ->ruleset([
        'Membership' => [],
    ]);
```

When the class itself is imported, its `use` statement already supplies the dependency, even with the option off:

```php
use App\Modules\LocalGroup\Models\LocalGroup;

/** @param Collection<int, LocalGroup> $localGroups */
```

The option also reads relative names. With `use App\Modules\LocalGroup\Models as Models`, a docblock type of `Models\LocalGroup` adds `App\Modules\LocalGroup\Models\LocalGroup` as a dependency. Without a matching import, a relative name resolves against the current namespace.

</div>

<input type="radio" name="recipe-tabs" id="recipe-tab-best-practices">
<label for="recipe-tab-best-practices">Best Practices</label>
<div class="recipe-tab-panel" markdown="1">

**Put each rule at the widest scope where it holds**

A rule that applies to the whole source scope belongs on `Source`. A layer added inside that scope later is covered without registering the rule again:

```diff
-->rule('application.must_be_final', new MustBeFinalRule(layer: 'Application'))
-->rule('domain.must_be_final', new MustBeFinalRule(layer: 'Domain'))
-->rule('infrastructure.must_be_final', new MustBeFinalRule(layer: 'Infrastructure'))
+->rule('source.must_be_final', new MustBeFinalRule(layer: 'Source'))
```

</div>

<input type="radio" name="recipe-tabs" id="recipe-tab-edge-cases">
<label for="recipe-tab-edge-cases">Edge Cases</label>
<div class="recipe-tab-panel" markdown="1">

**Presets scoped to different paths**

Presets with the same source paths share the `Source` layer. A preset with different paths gets its own layer, named after them:

```php
return Architecture::define()
    ->withPreset(Preset::PSR4(['src/']))                  // Layer: Source
    ->withPreset(Preset::SOLID(sourcePaths: ['tests/'])); // Layer: Source[tests/]
```

A rule registered with `layer: 'Source'` covers `src/` only here. Target `Source[tests/]` to cover the other scope, or give both presets the same paths.

</div>

</div>
