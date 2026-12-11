<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Fixer\JsonRecast\ArrayItemNode;

use Boundwize\JsonRecast\JsonRecast;
use Boundwize\StructArmed\Rule\Fixer\JsonRecast\ArrayItemNode\RemoveAutoloadFilePathVisitor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RemoveAutoloadFilePathVisitor::class)]
final class RemoveAutoloadFilePathVisitorTest extends TestCase
{
    public function testRemovesFileFromClassmapAndFilesLists(): void
    {
        $this->assertSame(<<<'JSON'
{
    "autoload": {
        "classmap": ["lib/"],
        "files": [
            "src/bootstrap.php"
        ]
    },
    "autoload-dev": {
        "classmap": ["tests/Support/"]
    }
}

JSON, $this->recast(<<<'JSON'
{
    "autoload": {
        "classmap": ["lib/", "src/helpers.php"],
        "files": [
            "src/bootstrap.php",
            " ./src/helpers.php"
        ]
    },
    "autoload-dev": {
        "classmap": ["tests/Support/"],
        "files": ["src/helpers.php"]
    }
}

JSON));
    }

    public function testRemovesSectionLeftEmptyByTheRemoval(): void
    {
        $this->assertSame(<<<'JSON'
{
    "name": "acme/app"
}

JSON, $this->recast(<<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "files": ["src/helpers.php"]
    }
}

JSON));
    }

    public function testKeepsEntriesAndEmptyContainersItDidNotChange(): void
    {
        $json = <<<'JSON'
{
    "autoload": {
        "classmap": [],
        "files": ["src/other.php", ["src/helpers.php"], 1],
        "exclude-from-classmap": ["src/helpers.php"],
        "psr-4": {}
    },
    "autoload-dev": {},
    "extra": {
        "files": ["src/helpers.php"],
        "autoload": { "files": ["src/helpers.php"] }
    },
    "files": ["src/helpers.php"]
}

JSON;

        $this->assertSame($json, $this->recast($json));
    }

    public function testKeepsEmptyListsOfTheSameKeyInAnotherSection(): void
    {
        $this->assertSame(<<<'JSON'
{
    "autoload": {
        "psr-4": {}
    },
    "autoload-dev": {
        "files": []
    },
    "extra": {}
}

JSON, $this->recast(<<<'JSON'
{
    "autoload": {
        "files": ["src/helpers.php"],
        "psr-4": {}
    },
    "autoload-dev": {
        "files": []
    },
    "extra": {}
}

JSON));
    }

    public function testReportsTheListsTheFileWasRemovedFrom(): void
    {
        $removeAutoloadFilePathVisitor = new RemoveAutoloadFilePathVisitor('/project', '/project/src/helpers.php');

        $this->assertSame([], $removeAutoloadFilePathVisitor->changedLists());

        JsonRecast::traverse(JsonRecast::parse(<<<'JSON'
{
    "autoload": {
        "classmap": ["src/helpers.php"],
        "files": ["src/other.php"]
    },
    "autoload-dev": {
        "classmap": ["src/helpers.php"],
        "files": ["src/helpers.php"]
    }
}

JSON), $removeAutoloadFilePathVisitor);

        $this->assertSame(
            ['autoload classmap', 'autoload-dev classmap', 'autoload-dev files'],
            $removeAutoloadFilePathVisitor->changedLists()
        );
    }

    private function recast(string $json): string
    {
        return JsonRecast::print(JsonRecast::traverse(
            JsonRecast::parse($json),
            new RemoveAutoloadFilePathVisitor('/project', '/project/src/helpers.php'),
        ));
    }
}
