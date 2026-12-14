<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerMatcher\Matchers;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\LayerMatcher\AnonymousClassLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;

/**
 * Matches every class-like that extends one of the given classes or implements
 * one of the given interfaces, directly or through its parents. An ancestor
 * itself does not match, unless it descends from another given ancestor.
 *
 * The parent chain is read from the scanned files, without loading any class:
 * a parent declared outside the scanned paths is known by name, but what it
 * extends or implements in turn is not.
 *
 * Example:
 *   new AncestorMatcher(Model::class)
 *   `class User extends Model` matches, and so does `class Admin extends User`.
 *
 *   new AncestorMatcher(Model::class, Pivot::class)
 *   `class User extends Model` matches, and so does `class RoleUser extends Pivot`.
 */
final readonly class AncestorMatcher implements LayerMatcherInterface, AnonymousClassLayerMatcherInterface
{
    /** @var string[] */
    private array $ancestors;

    /**
     * @param string ...$ancestors Fully-qualified class or interface names
     */
    public function __construct(string ...$ancestors)
    {
        $this->ancestors = $ancestors;
    }

    public function matches(ClassNode|AnonymousClassNode $classNode): bool
    {
        foreach ($this->ancestors as $ancestor) {
            if ($classNode->extendsClass($ancestor) || $classNode->implementsInterface($ancestor)) {
                return true;
            }
        }

        return false;
    }
}
