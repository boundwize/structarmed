<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;
use Boundwize\StructArmed\Analyser\PropertyNode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function serialize;
use function unserialize;

#[CoversClass(PropertyNode::class)]
final class PropertyNodeTest extends TestCase
{
    public function testUnserializeWithAndWithoutSharedStrings(): void
    {
        $property = new PropertyNode('name', 'private', true, 4);
        $data     = serialize($property);

        $this->assertEquals($property, unserialize($data));

        SharedStrings::start();

        try {
            $this->assertEquals($property, unserialize($data));
            $this->assertEquals($property, unserialize($data));
        } finally {
            SharedStrings::stop();
        }
    }
}
