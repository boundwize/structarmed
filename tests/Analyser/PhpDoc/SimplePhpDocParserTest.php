<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\PhpDoc;

use Boundwize\StructArmed\Analyser\PhpDoc\SimplePhpDocParser;
use Iterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function hrtime;
use function min;
use function sprintf;
use function str_repeat;
use function str_replace;

use const INF;

#[CoversClass(SimplePhpDocParser::class)]
final class SimplePhpDocParserTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('provideTypes')]
    public function testExtractsFullyQualifiedNamesFromAType(string $type, array $expected): void
    {
        $this->assertSame(
            $expected,
            (new SimplePhpDocParser())->extractClassNames(sprintf('/** @return %s */', $type))
        );
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function provideTypes(): Iterator
    {
        // names
        yield 'namespaced class' => ['\Acme\Entity\User', ['Acme\Entity\User']];
        yield 'global class' => ['\AcmeImmutable', ['AcmeImmutable']];
        yield 'many segments' => [
            '\Vendor\Package\Contracts\RepositoryInterface',
            ['Vendor\Package\Contracts\RepositoryInterface'],
        ];
        yield 'underscores' => ['\Acme_Legacy\_User_Model', ['Acme_Legacy\_User_Model']];
        yield 'digits after the first character' => ['\Acme2\V10\User3', ['Acme2\V10\User3']];
        yield 'lowercase' => ['\acme\entity\user', ['acme\entity\user']];
        yield 'non-ASCII' => ["\\Acme\\Entit\xc3\xa9", ["Acme\\Entit\xc3\xa9"]];
        yield 'duplicates' => ['\Acme\User|list<\Acme\User>', ['Acme\User']];
        yield 'differently cased duplicates keep their spelling' => [
            '\Acme\User|\acme\user',
            ['Acme\User', 'acme\user'],
        ];

        // type expressions
        yield 'nullable' => ['?\Acme\User', ['Acme\User']];
        yield 'array' => ['\Acme\User[]', ['Acme\User']];
        yield 'nested array' => ['\Acme\User[][]', ['Acme\User']];
        yield 'union with null' => ['\Acme\User|null', ['Acme\User']];
        yield 'union' => ['\Acme\User|\Acme\Admin', ['Acme\User', 'Acme\Admin']];
        yield 'intersection' => ['\Acme\Foo&\Acme\Bar', ['Acme\Foo', 'Acme\Bar']];
        yield 'parenthesized' => ['(\Acme\Foo&\Acme\Bar)|\Acme\Baz', ['Acme\Foo', 'Acme\Bar', 'Acme\Baz']];
        yield 'list' => ['list<\Acme\User>', ['Acme\User']];
        yield 'keyed array' => ['array<int, \Acme\User>', ['Acme\User']];
        yield 'relative generic' => ['Collection<int, \Acme\User>', ['Acme\User']];
        yield 'qualified generic' => ['\Acme\Collection<int, \Acme\User>', ['Acme\Collection', 'Acme\User']];
        yield 'nested generic' => ['Collection<int, list<\Acme\User>>', ['Acme\User']];
        yield 'class-string' => ['class-string<\Acme\User>', ['Acme\User']];
        yield 'array shape' => ['array{user: \Acme\User}', ['Acme\User']];
        yield 'object shape' => ['object{user: \Acme\User}', ['Acme\User']];
        yield 'optional and numeric shape keys' => ['array{0: \Acme\A, b?: \Acme\B}', ['Acme\A', 'Acme\B']];
        yield 'unsealed shape' => ['array{a: int, ...<string, \Acme\User>}', ['Acme\User']];
        yield 'shape with a trailing comma' => ['array{a: \Acme\User,}', ['Acme\User']];
        yield 'callable' => [
            'callable(\Acme\A $a, \Acme\B ...$b, int=): \Acme\C',
            ['Acme\A', 'Acme\B', 'Acme\C'],
        ];
        yield 'conditional' => ['($flag is \Acme\A ? \Acme\B : \Acme\C)', ['Acme\A', 'Acme\B', 'Acme\C']];
        yield 'class constant' => ['\Acme\Status::ACTIVE|\Acme\Status::IN_*', ['Acme\Status']];
        yield 'offset access' => ['\Acme\Map[\Acme\Key]', ['Acme\Map', 'Acme\Key']];
        yield 'star projection' => ['\Acme\Collection<*>', ['Acme\Collection']];
        yield 'negated conditional' => ['($flag is not \Acme\A ? \Acme\B : \Acme\C)', ['Acme\A', 'Acme\B', 'Acme\C']];
        yield 'callable without parameters' => ['callable(): \Acme\User', ['Acme\User']];
        yield 'callable with by-reference and variadic parameters' => [
            'callable(\Acme\A &$a, \Acme\B &...$b): void',
            ['Acme\A', 'Acme\B'],
        ];
        yield 'empty shape' => ['array{}|\Acme\User', ['Acme\User']];
        yield 'generic with a trailing comma' => ['array<int, \Acme\User,>', ['Acme\User']];
        yield 'spaces around operators' => [
            '\Acme\User | \Acme\Admin & \Acme\Owner',
            [
                'Acme\User',
                'Acme\Admin',
                'Acme\Owner',
            ],
        ];
        yield 'spaces inside delimiters' => ['array< int , \Acme\User >', ['Acme\User']];
        yield 'this and static' => ['$this|static|\Acme\User', ['Acme\User']];

        // nothing to find
        yield 'unqualified' => ['User', []];
        yield 'qualified' => ['Acme\Entity\User', []];
        yield 'namespace-relative' => ['namespace\Entity\User', []];
        yield 'template argument' => ['Collection<int, T>', []];
        yield 'unqualified argument' => ['Collection<int, User>', []];
        yield 'scalars' => ['array<string, mixed>', []];
        yield 'numbers' => ['int<-1, 100>|1.5', []];

        // descriptions
        yield 'description after a scalar' => ['string See \Acme\User', []];
        yield 'description after a name' => ['\Acme\User Previously \Acme\Legacy\User', ['Acme\User']];
        yield 'description after a generic' => ['list<\Acme\User> Previously \Acme\Legacy\User', ['Acme\User']];
        yield 'description in parentheses' => ['\Acme\User (was \Acme\Legacy\User)', ['Acme\User']];
        yield 'description after a comma' => ['\Acme\User, or \Acme\Legacy\User', ['Acme\User']];
        yield 'description after a full stop' => ['\Acme\User. See \Acme\Legacy\User', ['Acme\User']];
        yield 'description after a colon' => ['\Acme\User: see \Acme\Legacy\User', ['Acme\User']];
        yield 'description right after a quote' => ['\Acme\User"\Acme\Legacy\User"', ['Acme\User']];
        yield 'generic after a space is a description' => ['\Acme\Collection <\Acme\User>', ['Acme\Collection']];
        yield 'variable only' => ['$user \Acme\Legacy\User', []];

        // literals and shape keys
        yield 'single-quoted literal' => ["'\\Acme\\User'|'unknown'", []];
        yield 'double-quoted literal' => ['"\Acme\User"', []];
        yield 'escaped quote' => ["'it\\'s \\Acme\\No'|\\Acme\\Yes", ['Acme\Yes']];
        yield 'quoted shape key' => ["array{'\\Acme\\Metadata': \\Acme\\User}", ['Acme\User']];
        yield 'bare shape keys' => ['array{\Acme\Key: \Acme\User, \Acme\Optional?: int}', ['Acme\User']];
        yield 'name used as key and as value' => ['array{\Acme\User: \Acme\User}', ['Acme\User']];
        yield 'value seen before it is a key' => ['array{a: \Acme\User, \Acme\User: int}', ['Acme\User']];
        yield 'class constant shape key' => ['array{\Acme\Key::ID: int}', ['Acme\Key']];

        // malformed or unsupported: nothing from the annotation
        yield 'unclosed generic' => ['Collection<\Acme\User', []];
        yield 'unclosed shape' => ['array{user: \Acme\User', []];
        yield 'unclosed literal' => ["\\Acme\\User|'open", []];
        yield 'literal ending in an escape' => ['\Acme\User|"open\\', []];
        yield 'mismatched closer' => ['array<\Acme\User}', []];
        yield 'stray closer' => ['\Acme\User)', []];
        yield 'doubled separator' => ['\Acme\\\\User', []];
        yield 'trailing separator' => ['\Acme\User\\', []];
        yield 'digit first' => ['\1Acme\User', []];
        yield 'hyphenated name' => ['\Acme\Foo-Bar', []];
        yield 'dangling union' => ['\Acme\User|', []];
        yield 'unsupported character' => ['array<\Acme\User, @foo>', []];
        yield 'union left open in a generic' => ['list<\Acme\User|>', []];
        yield 'intersection left open in parentheses' => ['(\Acme\User&)|\Acme\Admin', []];
        yield 'nullable left open' => ['array<int, ?>|\Acme\User', []];
        yield 'shape value missing' => ['array{user:}|\Acme\User', []];
        yield 'class constant missing' => ['list<\Acme\Status::>', []];
        yield 'conditional left open' => ['($flag is \Acme\A ? \Acme\B :)', []];
        yield 'two types side by side in a generic' => ['list<\Acme\User \Acme\Admin>', []];
        yield 'word after a type in a generic' => ['list<\Acme\User Admin>', []];
        yield 'literal after a type in a shape' => ["array{user: \\Acme\\User 'admin'}", []];
        yield 'unsupported character after a type' => ['list<\Acme\User @admin>', []];
        yield 'no type' => ['', []];
        yield 'comma first' => [', \Acme\User', []];
        yield 'colon first' => [': \Acme\User', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('provideSupportedTags')]
    #[DataProvider('provideOtherTags')]
    public function testReadsOnlyTheSupportedAnnotations(string $tag, array $expected): void
    {
        $this->assertSame(
            $expected,
            (new SimplePhpDocParser())->extractClassNames(sprintf('/** @%s \Acme\User $user */', $tag))
        );
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function provideSupportedTags(): Iterator
    {
        $tags = [
            'param',
            'return',
            'var',
            'property',
            'property-read',
            'property-write',
            'mixin',
            'throws',
            'extends',
            'implements',
            'use',
            'template-extends',
            'template-implements',
            'template-use',
            'phpstan-param',
            'phpstan-return',
            'phpstan-var',
            'phpstan-property',
            'phpstan-property-read',
            'phpstan-property-write',
            'phpstan-throws',
            'phpstan-extends',
            'phpstan-implements',
            'phpstan-use',
            'psalm-param',
            'psalm-return',
            'psalm-var',
            'psalm-property',
            'psalm-property-read',
            'psalm-property-write',
        ];

        foreach ($tags as $tag) {
            yield $tag => [$tag, ['Acme\User']];
        }
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function provideOtherTags(): Iterator
    {
        $tags = [
            'see',
            'link',
            'author',
            'deprecated',
            'example',
            'method',
            'template',
            'phpstan-type',
            'phpstan-import-type',
            'phpstan-assert',
            'psalm-type',
            'psalm-suppress',
            'returns',
            'Return',
            'ORM\Column',
            'return\Acme\Glued',
        ];

        foreach ($tags as $tag) {
            yield $tag => [$tag, []];
        }
    }

    /** @param list<string> $expected */
    #[DataProvider('provideDocblocks')]
    public function testExtractsFromADocblock(string $docblock, array $expected): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();

        $this->assertSame($expected, $simplePhpDocParser->extractClassNames($docblock));
        $this->assertSame(
            $expected,
            $simplePhpDocParser->extractClassNames(str_replace("\n", "\r\n", $docblock)),
            'with Windows line endings'
        );
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function provideDocblocks(): Iterator
    {
        yield 'no namespace separator' => ['/** @return User */', []];

        yield 'no annotation' => ['/** This class references \Acme\User. */', []];

        yield 'no supported annotation' => [
            <<<'DOC'
            /**
             * This class replaces \Acme\Legacy\UserService.
             *
             * @see \Acme\User
             * @link https://example.com
             * @author Example
             * @deprecated Use \Acme\NewService instead.
             * @example \Acme\Example
             */
            DOC,
            [],
        ];

        yield 'inline tags' => [
            <<<'DOC'
            /**
             * See {@see \Acme\Entity\User}.
             * {@see \Acme\Entity\Admin} leads this line.
             *
             * @return string {@link \Acme\Entity\Owner}
             */
            DOC,
            [],
        ];

        yield 'annotation quoted as an example in prose' => [
            <<<'DOC'
            /**
             * Count the fully qualified class-like names in docblock types
             * (`@param list<\Acme\Entity\User> $users`) as dependencies of the
             * class-like declaring them.
             * `@return \Acme\Entity\Admin` leads this line, and "@var \Acme\Entity\Owner" is quoted.
             */
            DOC,
            [],
        ];

        yield 'separator only before the first supported annotation' => [
            <<<'DOC'
            /**
             * Replaces \Acme\Legacy\Service.
             *
             * @param string $name
             * @return int
             */
            DOC,
            [],
        ];

        yield 'separator only after the last supported annotation' => [
            <<<'DOC'
            /**
             * @param string $name
             * @return int
             * @see \Acme\User
             */
            DOC,
            [],
        ];

        yield 'several annotations' => [
            <<<'DOC'
            /**
             * Replaces \Acme\Legacy\Service.
             *
             * @param \Acme\Entity\User $user A replacement for \Acme\Legacy\User
             * @param int $count
             * @param \Acme\Entity\Admin &$admin Passed by reference, not \Acme\Legacy\Admin
             * @param \Acme\Entity\Owner &...$owners Not \Acme\Legacy\Owner
             * @param \Acme\Entity\Guest ...$guests Not \Acme\Legacy\Guest
             * @return list<\Acme\Entity\User> Previously returned \Acme\Legacy\User
             * @throws \Acme\Exception\DomainException if \Acme\Legacy\Check fails
             * @see \Acme\Legacy\Seen
             */
            DOC,
            [
                'Acme\Entity\User',
                'Acme\Entity\Admin',
                'Acme\Entity\Owner',
                'Acme\Entity\Guest',
                'Acme\Exception\DomainException',
            ],
        ];

        yield 'multiline generic' => [
            <<<'DOC'
            /**
             * @param Collection<
             *     int,
             *     \Acme\Entity\User
             * > $users
             * @return \Acme\Collection<
             *     int,
             *     array<string, list<\Acme\Entity\Admin>>
             * >
             */
            DOC,
            ['Acme\Entity\User', 'Acme\Collection', 'Acme\Entity\Admin'],
        ];

        yield 'multiline description' => [
            <<<'DOC'
            /**
             * @return \Acme\Entity\User
             *
             *     Previously returned \Acme\Legacy\User.
             */
            DOC,
            ['Acme\Entity\User'],
        ];

        yield 'multiline union' => [
            <<<'DOC'
            /**
             * @return
             *     | \Acme\Entity\User
             *     | \Acme\Entity\Admin
             */
            DOC,
            ['Acme\Entity\User', 'Acme\Entity\Admin'],
        ];

        yield 'multiline shape with a quoted key' => [
            <<<'DOC'
            /**
             * @return array{
             *     '\Acme\Metadata': \Acme\Entity\User
             * }
             */
            DOC,
            ['Acme\Entity\User'],
        ];

        yield 'an annotation ends the one before it' => [
            <<<'DOC'
            /**
             * @return \Acme\Entity\User
             * @see \Acme\Legacy\User
             * @ORM\Column(type="\Acme\Type")
             */
            DOC,
            ['Acme\Entity\User'],
        ];

        yield 'an annotation starts a line' => [
            '/** @return \Acme\Entity\User @throws \Acme\Legacy\Exception */',
            ['Acme\Entity\User'],
        ];

        yield 'recovers after a malformed annotation' => [
            <<<'DOC'
            /**
             * @return Collection<\Acme\Invalid
             * @param \Acme\\Broken $broken
             * @throws \Acme\Exception\DomainException
             */
            DOC,
            ['Acme\Exception\DomainException'],
        ];

        yield 'without the docblock gutter' => [
            <<<'DOC'
            /**
              @param array<
                  \Acme\Entity\User
              > $users
              @return \Acme\Entity\Admin
            */
            DOC,
            ['Acme\Entity\User', 'Acme\Entity\Admin'],
        ];

        yield 'unterminated docblock' => ['/** @return \Acme\Entity\User', ['Acme\Entity\User']];

        yield 'type ending at the docblock end' => ['/** @return \Acme\Collection<*>*/', ['Acme\Collection']];

        yield 'separator at the docblock end' => ['/** @return \*/', []];
    }

    public function testScansLongAndDeeplyNestedTypesWithoutRecursion(): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();
        $depth              = 20_000;

        $this->assertSame(
            ['Acme\Deep'],
            $simplePhpDocParser->extractClassNames(
                '/** @return ' . str_repeat('array<', $depth) . '\Acme\Deep' . str_repeat('>', $depth) . ' */'
            )
        );
        $this->assertSame(
            [],
            $simplePhpDocParser->extractClassNames('/** @return ' . str_repeat('array<\Acme\Open|', $depth) . ' */')
        );
        $this->assertSame(
            ['Acme\Last'],
            $simplePhpDocParser->extractClassNames(
                "/**\n" . str_repeat(" * Prose about \\Acme\\Legacy and @return \\Acme\\Inline.\n", $depth)
                . " * @return \\Acme\\Last\n */"
            )
        );
    }

    public function testSearchesADocblockOfManyAnnotationsOnce(): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();
        $docblock           = static fn (int $annotations): string => "/**\n"
            . str_repeat(" * @param string \$name A description without a separator.\n", $annotations)
            . " * @return \\Acme\\Last\n */";

        $this->assertSame(['Acme\Last'], $simplePhpDocParser->extractClassNames($docblock(20_000)));

        // Each annotation searching for the next `\` on its own would take
        // 16 times as long for 4 times the annotations, not about 4 times.
        $durations = [];

        foreach ([20_000, 80_000] as $annotations) {
            $text = $docblock($annotations);
            $best = INF;

            for ($run = 0; $run < 3; $run++) {
                $start = hrtime(true);
                $simplePhpDocParser->extractClassNames($text);
                $best = min($best, hrtime(true) - $start);
            }

            $durations[] = $best;
        }

        $this->assertLessThan(10, $durations[1] / $durations[0]);
    }

    public function testKeepsNoStateBetweenDocblocks(): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();

        $this->assertSame(['Acme\First'], $simplePhpDocParser->extractClassNames('/** @return \Acme\First */'));
        $this->assertSame([], $simplePhpDocParser->extractClassNames('/** @return Collection<\Acme\Open */'));
        $this->assertSame(['Acme\Second'], $simplePhpDocParser->extractClassNames('/** @return \Acme\Second */'));
    }
}
