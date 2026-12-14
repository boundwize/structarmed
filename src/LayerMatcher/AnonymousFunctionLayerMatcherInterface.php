<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerMatcher;

use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;

/**
 * Matches a scanned AnonymousFunctionNode to a layer. Implement multiple matcher
 * interfaces with a union parameter to support multiple node kinds.
 * Runs on every analysis after recursive parents are resolved; results are not cached.
 */
interface AnonymousFunctionLayerMatcherInterface
{
    public function matches(AnonymousFunctionNode $node): bool;
}
