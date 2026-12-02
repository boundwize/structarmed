<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Fixer\JsonRecast\ArrayItemNode;

use Boundwize\JsonRecast\Node\ArrayItemNode;
use Boundwize\JsonRecast\Node\ArrayNode;
use Boundwize\JsonRecast\Node\NodeJson;
use Boundwize\JsonRecast\Node\ObjectItemNode;
use Boundwize\JsonRecast\Node\ObjectNode;
use Boundwize\JsonRecast\Node\StringNode;
use Boundwize\JsonRecast\NodePath\NodeJsonPath;
use Boundwize\JsonRecast\NodeVisitor\NodeJsonVisitor;
use Boundwize\JsonRecast\NodeVisitor\NodeJsonVisitorAbstract;
use Boundwize\StructArmed\Util\Path;

use function array_keys;
use function count;
use function in_array;
use function trim;

/**
 * Removes one file from the "classmap" and "files" lists of the composer.json
 * autoload sections, along with a list or section the removal leaves empty.
 */
final class RemoveAutoloadFilePathVisitor extends NodeJsonVisitorAbstract
{
    /** @var list<string> */
    private const AUTOLOAD_SECTIONS = ['autoload', 'autoload-dev'];

    /** @var list<string> */
    private const FILE_LIST_KEYS = ['classmap', 'files'];

    /**
     * The lists an entry was removed from, so that only those are dropped
     * when empty: one written empty by hand is left alone.
     *
     * @var array<string, array<string, true>>
     */
    private array $changedLists = [];

    /**
     * @param string $basePath normalised directory of the composer.json
     * @param string $file     normalised path of the file to remove
     */
    public function __construct(
        private readonly string $basePath,
        private readonly string $file,
    ) {
    }

    /**
     * The lists the file was removed from, such as "autoload-dev files".
     *
     * @return list<string>
     */
    public function changedLists(): array
    {
        $changedLists = [];

        foreach ($this->changedLists as $section => $lists) {
            foreach (array_keys($lists) as $key) {
                $changedLists[] = $section . ' ' . $key;
            }
        }

        return $changedLists;
    }

    public function enterNode(NodeJson $nodeJson, NodeJsonPath $nodeJsonPath): ?int
    {
        if (! $nodeJson instanceof ArrayItemNode || ! $nodeJson->value instanceof StringNode) {
            return null;
        }

        $segments = $nodeJsonPath->segments();

        if (
            count($segments) !== 3
            || ! $segments[2]->isArrayIndex()
            || ! in_array($segments[0]->value, self::AUTOLOAD_SECTIONS, true)
            || ! in_array($segments[1]->value, self::FILE_LIST_KEYS, true)
        ) {
            return null;
        }

        $path = Path::resolve(Path::normalise(trim($nodeJson->value->value)), $this->basePath);

        if (Path::normalise($path) !== $this->file) {
            return null;
        }

        $this->changedLists[$segments[0]->value][$segments[1]->value] = true;

        return NodeJsonVisitor::REMOVE_NODE;
    }

    public function leaveNode(NodeJson $nodeJson, NodeJsonPath $nodeJsonPath): ?int
    {
        if (! $nodeJson instanceof ObjectItemNode) {
            return null;
        }

        $key   = $nodeJson->key->value;
        $value = $nodeJson->value;

        if ($value instanceof ArrayNode && $value->items === []) {
            foreach ($this->changedLists as $section => $lists) {
                if (isset($lists[$key]) && $nodeJsonPath->matches([$section])) {
                    return NodeJsonVisitor::REMOVE_NODE;
                }
            }

            return null;
        }

        return $value instanceof ObjectNode
            && $value->items === []
            && $nodeJsonPath->isRoot()
            && isset($this->changedLists[$key])
            ? NodeJsonVisitor::REMOVE_NODE
            : null;
    }
}
