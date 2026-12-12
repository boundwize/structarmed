<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Util;

use Boundwize\StructArmed\Util\Utf8Encoding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Utf8Encoding::class)]
final class Utf8EncodingTest extends TestCase
{
    public function testDetectsBomOnlyAtTheStartOfTheContents(): void
    {
        $this->assertTrue(Utf8Encoding::hasBom(Utf8Encoding::BOM . '<?php'));
        $this->assertFalse(Utf8Encoding::hasBom('<?php ' . Utf8Encoding::BOM));
        $this->assertFalse(Utf8Encoding::hasBom(''));
    }

    public function testValidatesUtf8Contents(): void
    {
        $this->assertTrue(Utf8Encoding::isValid("<?php echo 'é';"));
        $this->assertTrue(Utf8Encoding::isValid(''));
        $this->assertFalse(Utf8Encoding::isValid("<?php echo '\xFF';"));
    }
}
