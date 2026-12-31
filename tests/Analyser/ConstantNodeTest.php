<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser;

use Boundwize\StructArmed\Analyser\ConstantNode;
use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function serialize;
use function unserialize;

#[CoversClass(ConstantNode::class)]
final class ConstantNodeTest extends TestCase
{
    public function testUnserializeWithAndWithoutSharedStrings(): void
    {
        $constant = new ConstantNode('LIMIT', 'public', true, 3);
        $data     = serialize($constant);

        $this->assertEquals($constant, unserialize($data));

        SharedStrings::start();

        try {
            $this->assertEquals($constant, unserialize($data));
            $this->assertEquals($constant, unserialize($data));
        } finally {
            SharedStrings::stop();
        }
    }
}
