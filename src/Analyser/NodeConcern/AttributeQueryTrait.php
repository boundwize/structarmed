<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

use function ltrim;
use function strcasecmp;

trait AttributeQueryTrait
{
    /** Whether this declaration itself carries the attribute; attributes are not inherited. */
    public function hasAttribute(string $attribute): bool
    {
        $attribute = ltrim($attribute, '\\');

        foreach ($this->attributes as $name) {
            if (strcasecmp($attribute, $name) === 0) {
                return true;
            }
        }

        return false;
    }
}
