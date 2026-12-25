<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerResolver;

interface LayerResolverInterface
{
    /**
     * Resolve the layer name for a given name and file.
     *
     * The name is a fully-qualified class-like, function, or constant name, or
     * the named scope declaring a closure or anonymous class. It may be empty.
     * Returns null if it does not belong to any known layer.
     */
    public function resolve(string $name, string $filePath): ?string;

    /**
     * Resolve all matching layer names for a given name and file.
     * Returns an empty list if it does not belong to any known layer.
     *
     * @return list<string>
     */
    public function resolveAll(string $name, string $filePath): array;
}
