<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

/** @internal */
trait LayerAssignmentTrait
{
    /** @param list<string> $allLayers */
    public function setLayers(?string $primaryLayer, array $allLayers): void
    {
        $this->layer  = $primaryLayer;
        $this->layers = $allLayers;
    }
}
