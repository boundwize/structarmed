<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerMatcher\Matchers;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\LayerMatcher\AnonymousClassLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\AnonymousFunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\FunctionLayerMatcherInterface;
use Boundwize\StructArmed\LayerMatcher\LayerMatcherInterface;

/**
 * Matches every class-like or function-like whose declaration carries one of the given
 * attributes. PHP does not inherit attributes, so a class-like extending or
 * implementing a marked one does not match, and neither does an attribute on
 * a method, property, or constant.
 *
 * The attributes are read from the scanned files, without loading any class.
 *
 * Example:
 *   new AttributeMatcher(Exported::class)
 *   `#[Exported] class CourseApi {}` matches;
 *   `final class InternalCourseApi extends CourseApi {}` does not.
 *
 *   new AttributeMatcher(Exported::class, PublicApi::class)
 *   `#[Exported] class CourseApi {}` matches, and so does `#[PublicApi] class CourseDto {}`.
 */
final readonly class AttributeMatcher implements
    LayerMatcherInterface,
    FunctionLayerMatcherInterface,
    AnonymousClassLayerMatcherInterface,
    AnonymousFunctionLayerMatcherInterface
{
    /** @var string[] */
    private array $attributes;

    /**
     * @param string ...$attributes Fully-qualified attribute class names
     */
    public function __construct(string ...$attributes)
    {
        $this->attributes = $attributes;
    }

    public function matches(ClassNode|FunctionNode|AnonymousClassNode|AnonymousFunctionNode $classNode): bool
    {
        foreach ($this->attributes as $attribute) {
            if ($classNode->hasAttribute($attribute)) {
                return true;
            }
        }

        return false;
    }
}
