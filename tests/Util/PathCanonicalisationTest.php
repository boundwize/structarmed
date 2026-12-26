<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Util;

use Boundwize\StructArmed\Util\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_exists;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

#[CoversClass(Path::class)]
final class PathCanonicalisationTest extends TestCase
{
    public function testCanonicalisationMissIsCached(): void
    {
        $directory = sys_get_temp_dir() . '/structarmed-path-' . bin2hex(random_bytes(6));
        $path      = $directory . '/./created.php';

        mkdir($directory);

        try {
            $beforeCreation = Path::normalise($path, canonicalise: true);

            file_put_contents($path, '<?php');

            $afterCreation = Path::normalise($path, canonicalise: true);

            $this->assertSame(Path::normalise($path), $beforeCreation);
            $this->assertSame($beforeCreation, $afterCreation);
        } finally {
            if (file_exists($directory . '/created.php')) {
                unlink($directory . '/created.php');
            }

            rmdir($directory);
        }
    }

    public function testCanonicalPathIsNormalisedAndRemembered(): void
    {
        // Windows gives the temporary directory with backslashes, which normalisation replaces
        $directory = Path::normalise(sys_get_temp_dir()) . '/structarmed-path-' . bin2hex(random_bytes(6));
        $path      = $directory . '/./kept.php';

        mkdir($directory);
        file_put_contents($path, '<?php');

        try {
            // realpath() would drop the "/./" segment, so getting the path back as given
            // shows the remembered entry is reused
            $this->assertSame($path, Path::normaliseCanonical($path));
            $this->assertSame($path, Path::normalise($path, canonicalise: true));
            $this->assertSame($path, Path::normaliseCanonical($path));
        } finally {
            unlink($path);
            rmdir($directory);
        }
    }

    public function testCanonicalPathWithCharactersAffectedByNormalisation(): void
    {
        $directory = '/structarmed-missing-' . bin2hex(random_bytes(6));

        $this->assertSame(
            $directory . '/src/Odd/Name.php',
            Path::normaliseCanonical($directory . '//src\\Odd/Name.php/')
        );
        // The normalised spelling was not given, so it is still canonicalised on its own
        $this->assertSame(
            $directory . '/src/Odd/Name.php',
            Path::normalise($directory . '/src/Odd/Name.php', canonicalise: true)
        );
    }
}
