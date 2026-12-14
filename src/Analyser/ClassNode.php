<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\MemberQueryTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\NameQueryTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\NodeQueryTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\PropertyUnserializeTrait;
use Boundwize\StructArmed\Analyser\NodeConcern\RecursiveParentsTrait;

use function array_filter;
use function in_array;
use function ltrim;
use function preg_match;
use function strcasecmp;
use function strncasecmp;
use function strrpos;
use function substr;

final class ClassNode
{
    use MemberQueryTrait;
    use NameQueryTrait;
    use NodeQueryTrait;
    use PropertyUnserializeTrait;
    use RecursiveParentsTrait;

    /** @var list<string> */
    public array $layers;

    /**
     * @param list<string>   $dependencies        Fully-qualified class, function, or constant dependencies
     * @param string[]       $implements          Interface names this class implements
     * @param string[]       $traits              Trait names this class uses
     * @param MethodNode[]   $methods             Methods of this class
     * @param ConstantNode[] $constants           Constants of this class
     * @param PropertyNode[] $properties          Properties of this class
     * @param string[]       $functionCalls       Functions called within this class
     * @param string[]       $superglobals        Superglobals accessed ($_GET, $_POST, etc.)
     * @param string[]       $languageConstructs  Language constructs used (exit, die, etc.)
     * @param list<string>   $layers              All layer names this class belongs to; defaults to [$layer]
     * @param string[]       $interfaceExtends    Interface names this interface extends
     * @param list<string>   $parentClasses       Direct and transitive parent class names
     * @param list<string>   $parentInterfaces    Direct and transitive implemented or extended interface names
     * @param EnumCaseNode[] $enumCases           Cases of this enum
     * @param string|null    $enumBackingType     Backing type for a backed enum, null otherwise
     * @param list<string>   $nonClassDependencies Dependencies only ever used as a function or constant name
     * @param list<string>   $constantFetches     Global and namespaced constants fetched within this class
     * @param bool           $isApi               Whether the docblock marks it as @api
     * @param bool           $isInternal          Whether the docblock marks it as @internal
     * @param list<ClassSignature> $signatures    Class-like types named by member signatures, collected
     *                                            only for a SignatureTypesAwareRuleInterface rule
     * @param list<string>   $attributes          Fully-qualified attribute names on the class-like declaration
     */
    public function __construct(
        public readonly string $className,
        public readonly string $file,
        public readonly int $line,
        public ?string $layer,
        public readonly ?string $extends,
        public readonly bool $isAbstract,
        public readonly bool $isFinal,
        public readonly bool $isInterface,
        public readonly bool $isReadonly,
        public readonly bool $isTrait = false,
        public readonly array $dependencies = [],
        public readonly array $implements = [],
        public readonly array $traits = [],
        public readonly array $methods = [],
        public readonly array $constants = [],
        public readonly array $properties = [],
        public array $functionCalls = [],
        public readonly array $superglobals = [],
        public readonly array $languageConstructs = [],
        array $layers = [],
        public readonly bool $isEnum = false,
        public readonly array $interfaceExtends = [],
        public array $parentClasses = [],
        public array $parentInterfaces = [],
        public bool $isExtended = false,
        public bool $isImplemented = false,
        public bool $isReferenced = false,
        public bool $isInstantiated = false,
        public readonly array $enumCases = [],
        public readonly ?string $enumBackingType = null,
        public readonly array $nonClassDependencies = [],
        public readonly array $constantFetches = [],
        public readonly bool $isApi = false,
        public readonly bool $isInternal = false,
        public readonly array $signatures = [],
        public readonly array $attributes = [],
    ) {
        $this->layers = $layers ?: array_filter([$this->layer]);
    }

    /**
     * Whether the class depends on $class as a class-like: a function or
     * constant of the same name does not count.
     */
    public function usesClass(string $class): bool
    {
        $class = ltrim($class, '\\');

        if (! $this->dependsOn($class, isCaseSensitive: false)) {
            return false;
        }

        foreach ($this->nonClassDependencies as $nonClassDependency) {
            if (strcasecmp($nonClassDependency, $class) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the class fetches the constant $constant: a class-like or
     * function of the same name does not count.
     */
    public function usesConstant(string $constant): bool
    {
        $constant          = ltrim($constant, '\\');
        $separatorPosition = strrpos($constant, '\\');

        // a constant name is case-sensitive
        if ($separatorPosition === false) {
            return in_array($constant, $this->constantFetches, true);
        }

        $namespaceLength = $separatorPosition + 1;
        $name            = substr($constant, $namespaceLength);

        // namespace names are case-insensitive; only the namespace is
        // compared that way, the constant name after it stays case-sensitive
        foreach ($this->constantFetches as $constantFetch) {
            if (
                strncasecmp($constantFetch, $constant, $namespaceLength) === 0
                && substr($constantFetch, $namespaceLength) === $name
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the class-like declaration itself carries the attribute
     * $attribute. PHP does not inherit attributes, so one on a parent class,
     * an interface, a trait, or a member does not count.
     */
    public function hasAttribute(string $attribute): bool
    {
        $attribute = ltrim($attribute, '\\');
        return $this->matchesAnyClassLike($attribute, $this->attributes);
    }

    /**
     * Layers settled by the analyser once the layer matchers have run, after
     * the node was collected with its path-based and pattern-based layers.
     *
     * @internal
     *
     * @param string       $primaryLayer One of $allLayers
     * @param list<string> $allLayers    All layer names the class belongs to
     */
    public function setLayers(string $primaryLayer, array $allLayers): void
    {
        $this->layer  = $primaryLayer;
        $this->layers = $allLayers;
    }

    public function isBackedEnum(): bool
    {
        return $this->isEnum && $this->enumBackingType !== null;
    }

    public function getType(): string
    {
        if ($this->isInterface) {
            return 'Interface';
        }

        if ($this->isTrait) {
            return 'Trait';
        }

        if ($this->isEnum) {
            return 'Enum';
        }

        return 'Class';
    }

    /**
     * Whether another scanned class extends this class. Computed by the analyser
     * for rules implementing ExtendedClassAwareRuleInterface; false otherwise.
     */
    public function setExtended(bool $isExtended): void
    {
        $this->isExtended = $isExtended;
    }

    /**
     * Whether another scanned class implements this interface (directly or
     * through inheritance) or another scanned interface extends it. Computed by
     * the analyser for rules implementing UsedInterfaceAwareRuleInterface;
     * false otherwise.
     */
    public function setImplemented(bool $isImplemented): void
    {
        $this->isImplemented = $isImplemented;
    }

    /**
     * Whether another scanned class-like references this class-like — as a
     * trait it uses, or as a dependency (type hint, instanceof, ::class,
     * static call, ...). Computed by the analyser when a usage-aware rule is
     * active; false otherwise.
     */
    public function setReferenced(bool $isReferenced): void
    {
        $this->isReferenced = $isReferenced;
    }

    /**
     * Whether another scanned scope instantiates this class — `new X`, or a
     * `new self`/`new static`/`new parent` resolving to it. Instantiation is
     * the one usage that requires a class to stay concrete. Computed by the
     * analyser when a usage-aware rule is active; false otherwise.
     */
    public function setInstantiated(bool $isInstantiated): void
    {
        $this->isInstantiated = $isInstantiated;
    }

    public function shortName(): string
    {
        $position = strrpos($this->className, '\\');

        return $position === false
            ? $this->className
            : substr($this->className, $position + 1);
    }

    public function isClass(): bool
    {
        return ! $this->isInterface && ! $this->isTrait && ! $this->isEnum;
    }

    public function nameMatches(string $pattern, bool $isFullName = false): bool
    {
        return (bool) preg_match($pattern, $isFullName ? $this->className : $this->shortName());
    }

    /**
     * Implemented directly, extended directly (for interfaces), or via any parent class or interface.
     * Overrides the trait method to also look at `$interfaceExtends`, which only a named interface has,
     * and at the interfaces PHP gives every enum implicitly: `UnitEnum`, plus `BackedEnum` when backed.
     */
    public function implementsInterface(string $interface): bool
    {
        $interface = ltrim($interface, '\\');

        if ($this->isEnum && strcasecmp($interface, 'UnitEnum') === 0) {
            return true;
        }

        if ($this->isBackedEnum() && strcasecmp($interface, 'BackedEnum') === 0) {
            return true;
        }

        return $this->matchesAnyClassLike($interface, $this->implements)
            || $this->matchesAnyClassLike($interface, $this->interfaceExtends)
            || $this->matchesAnyClassLike($interface, $this->parentInterfaces);
    }
}
