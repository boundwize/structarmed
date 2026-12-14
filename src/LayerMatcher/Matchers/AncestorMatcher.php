<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerMatcher\Matchers;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;

/**
 * Matches every class-like that extends the given class or implements the
 * given interface, directly or through its parents. The ancestor itself does
 * not match.
 *
 * The parent chain is read from the scanned files, without loading any class:
 * a parent declared outside the scanned paths is known by name, but what it
 * extends or implements in turn is not.
 *
 * Example:
 *   new AncestorMatcher(Model::class)
 *   `class User extends Model` matches, and so does `class Admin extends User`.
 */
final readonly class AncestorMatcher implements LayerMatcherInterface
{
    /**
     * @param string $ancestor Fully-qualified class or interface name
     */
    public function __construct(private string $ancestor)
    {
    }

    public function matches(ClassNode $classNode): bool
    {
        return $classNode->extendsClass($this->ancestor) || $classNode->implementsInterface($this->ancestor);
    }
}
