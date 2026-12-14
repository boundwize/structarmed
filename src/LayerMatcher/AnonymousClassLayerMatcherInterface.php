<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerMatcher;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;

/**
 * Matches a scanned AnonymousClassNode to a layer. Implement multiple matcher
 * interfaces with a union parameter to support multiple node kinds.
 * Runs on every analysis after recursive parents are resolved; results are not cached.
 */
interface AnonymousClassLayerMatcherInterface
{
    public function matches(AnonymousClassNode $node): bool;
}
