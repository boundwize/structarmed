<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;

/**
 * One class-like type named by a member's signature. Its name and kind tell
 * which member: the type of a property, parameter, or typed constant, or a
 * method's return type.
 * A property declared by constructor promotion, and the parameter a private one
 * is also recorded as, are flagged as promoted.
 */
final readonly class ClassSignature
{
    public const PROPERTY = 'property';

    public const PARAM = 'param';

    public const METHOD = 'method';

    public const CONSTANT = 'constant';

    public function __construct(
        public string $type,
        public string $name,
        public string $kind,
        public string $visibility,
        public int $line,
        public bool $isPromoted = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @phpstan-param array{
     *     type: string,
     *     name: string,
     *     kind: string,
     *     visibility: string,
     *     line: int,
     *     isPromoted: bool,
     * } $data
     */
    public function __unserialize(array $data): void
    {
        ['type' => $type, 'name' => $name, 'kind' => $kind, 'visibility' => $visibility] = $data;

        if (SharedStrings::$strings !== null) {
            $type       = SharedStrings::$strings[$type] ??= $type;
            $name       = SharedStrings::$strings[$name] ??= $name;
            $kind       = SharedStrings::$strings[$kind] ??= $kind;
            $visibility = SharedStrings::$strings[$visibility] ??= $visibility;
        }

        $this->type       = $type;
        $this->name       = $name;
        $this->kind       = $kind;
        $this->visibility = $visibility;
        $this->line       = $data['line'];
        $this->isPromoted = $data['isPromoted'];
    }

    public function isExposed(): bool
    {
        return $this->visibility !== 'private';
    }
}
