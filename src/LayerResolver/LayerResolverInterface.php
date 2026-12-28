<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\LayerResolver;

interface LayerResolverInterface
{
    /**
     * Resolve the layer name for a given name and file.
     *
     * The name is the fully-qualified name of the declaration whose layer is
     * asked for: a class-like, a function, or a constant. A closure or anonymous
     * class has no name of its own, so the name of the class or function
     * declaring it is passed, or an empty string at file level.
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
