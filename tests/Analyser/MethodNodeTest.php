<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser;

use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function serialize;
use function unserialize;

#[CoversClass(MethodNode::class)]
final class MethodNodeTest extends TestCase
{
    public function testMethodHelpers(): void
    {
        $publicConstructor = new MethodNode('__construct', 'public', false, false, 1, 1, 3, isMagic: true);
        $publicDestructor  = new MethodNode('__destruct', 'public', false, false, 0, 1, 3, isMagic: true);
        $protectedMethod   = new MethodNode('handle', 'protected', true, false, 0, 1, 2);

        $this->assertTrue($publicConstructor->isPublic());
        $this->assertTrue($publicConstructor->isMagic);
        $this->assertTrue($publicConstructor->isConstructor());
        $this->assertFalse($publicConstructor->isDestructor());
        $this->assertTrue($publicDestructor->isDestructor());
        $this->assertTrue($publicDestructor->isMagic);
        $this->assertFalse($protectedMethod->isPublic());
        $this->assertFalse($protectedMethod->isMagic);
        $this->assertFalse($protectedMethod->isConstructor());
        $this->assertFalse($protectedMethod->isDestructor());
    }

    public function testConstructorAndDestructorDetectionIsCaseInsensitive(): void
    {
        $upperConstructor = new MethodNode('__CONSTRUCT', 'public', false, false, 0, 1, 3, isMagic: true);
        $mixedConstructor = new MethodNode('__Construct', 'public', false, false, 0, 1, 3, isMagic: true);
        $upperDestructor  = new MethodNode('__DESTRUCT', 'public', false, false, 0, 1, 3, isMagic: true);
        $mixedDestructor  = new MethodNode('__Destruct', 'public', false, false, 0, 1, 3, isMagic: true);

        $this->assertTrue($upperConstructor->isConstructor());
        $this->assertTrue($mixedConstructor->isConstructor());
        $this->assertFalse($upperConstructor->isDestructor());
        $this->assertTrue($upperDestructor->isDestructor());
        $this->assertTrue($mixedDestructor->isDestructor());
        $this->assertFalse($upperDestructor->isConstructor());
    }

    public function testUnserializeSharesStringsAndParameterLists(): void
    {
        $empty      = new MethodNode('noop', 'private', true, false, 0, 1, 1, true, 1);
        $single     = new MethodNode('set', 'public', true, false, 1, 1, 3, true, 2, false, ['id']);
        $pairFirst  = new MethodNode('setA', 'public', true, false, 2, 1, 3, true, 3, false, ["a\0b", 'c']);
        $pairSecond = new MethodNode('setB', 'public', true, false, 2, 1, 3, true, 4, false, ['a', "b\0c"]);
        $long       = new MethodNode('setAll', 'public', true, false, 3, 1, 3, true, 5, false, ['a', 'b', 'c']);

        $emptyData  = serialize($empty);
        $singleData = serialize($single);
        $firstData  = serialize($pairFirst);
        $secondData = serialize($pairSecond);
        $longData   = serialize($long);

        $this->assertEquals($empty, unserialize($emptyData));
        $this->assertEquals($single, unserialize($singleData));
        $this->assertEquals($long, unserialize($longData));

        SharedStrings::start();

        try {
            $this->assertEquals($empty, unserialize($emptyData));
            $this->assertEquals($single, unserialize($singleData));
            $this->assertEquals($pairFirst, unserialize($firstData));
            $this->assertEquals($pairSecond, unserialize($secondData));
            $this->assertEquals($pairSecond, unserialize($secondData));
            $this->assertEquals($long, unserialize($longData));
            $this->assertSame(['id' => ['id']], SharedStrings::$singleLists);
            $this->assertSame(
                [
                    "a\0b" => ['c' => ["a\0b", 'c']],
                    'a'     => ["b\0c" => ['a', "b\0c"]],
                ],
                SharedStrings::$pairLists
            );
        } finally {
            SharedStrings::stop();
        }
    }
}
