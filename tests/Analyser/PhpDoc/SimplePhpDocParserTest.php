<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser\PhpDoc;

use Boundwize\StructArmed\Analyser\PhpDoc\SimplePhpDocParser;
use Iterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function implode;
use function sprintf;
use function str_repeat;
use function str_replace;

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
        yield 'relative generic' => ['Collection<int, \Acme\User>', ['Collection', 'Acme\User']];
        yield 'qualified generic' => ['\Acme\Collection<int, \Acme\User>', ['Acme\Collection', 'Acme\User']];
        yield 'nested generic' => ['Collection<int, list<\Acme\User>>', ['Collection', 'Acme\User']];
        yield 'class-string' => ['class-string<\Acme\User>', ['Acme\User']];
        yield 'class-string-map with an unbounded template' => ['class-string-map<T, T>', []];
        yield 'class-string-map with a bound and a generic value' => [
            'class-string-map<T of BaseData, CreationContext<T>>',
            ['BaseData', 'CreationContext'],
        ];
        yield 'class-string-map with an as bound' => ['class-string-map<Item as Service, list<Item>>', ['Service']];
        yield 'class-string-map ends before the next type' => ['class-string-map<T, T>|T', ['T']];
        yield 'class-string-map after a class with the same name' => ['T|class-string-map<T, T>', ['T']];
        yield 'nested class-string-maps' => [
            'class-string-map<T, array{map: class-string-map<U, Pair<T, U>>, other: U}>',
            ['Pair', 'U'],
        ];
        yield 'inner class-string-map reuses the outer name' => [
            'class-string-map<T, array{map: class-string-map<T, T>, other: T}>',
            [],
        ];
        yield 'class-string-map in a templated callable' => [
            'callable<X>(class-string-map<T, Pair<X, T>>): X',
            ['Pair'],
        ];
        yield 'class-string-map with a fully qualified name' => ['class-string-map<T, \T>', ['T']];
        yield 'class-string-map with a fully qualified bound' => [
            'class-string-map<T of \Domain\Service, T>',
            ['Domain\Service'],
        ];
        yield 'class-string-map without a bound after of' => ['class-string-map<T of, User>', []];
        yield 'class-string-map with a multiline bound' => [
            "class-string-map <\n * T of Service,\n * Handler<T>\n * >",
            ['Service', 'Handler'],
        ];
        yield 'class-string-map in another letter case' => ['Class-String-Map<T of Service, T>', ['Service']];
        yield 'class-string-map with comments before its key' => [
            "class-string-map<\n * // the service\n * // and its handler\n * T of Service,\n * Handler<T>\n * >",
            ['Service', 'Handler'],
        ];
        yield 'class-string-map with comments before its bound' => [
            "class-string-map<\n * T // the service\n * // its handler\n * of Service,\n * Handler<T>\n * >",
            ['Service', 'Handler'],
        ];
        yield 'space before array generic arguments' => ['array <int, User>', ['User']];
        yield 'space before list generic arguments' => ['list <User>', ['User']];
        yield 'space before collection generic arguments' => ['Collection <User>', ['Collection', 'User']];
        yield 'space before fully qualified generic arguments' => [
            '\Acme\Collection <\Acme\User>',
            ['Acme\Collection', 'Acme\User'],
        ];
        yield 'space before class-string generic argument' => ['class-string <User>', ['User']];
        yield 'tab before generic arguments' => ["array\t<string, User>", ['User']];
        yield 'spaced generic in a union' => ['null|Collection <User>', ['Collection', 'User']];
        yield 'spaced generic with nested arguments' => ['array <string, list<User>>', ['User']];
        yield 'description after a spaced generic' => ['list <User> Replaces Legacy', ['User']];
        yield 'nullable spaced generic' => ['?Collection <User>', ['Collection', 'User']];
        yield 'HTML description after a name' => ['User <p>Some description</p>', ['User']];
        yield 'HTML description after a scalar' => ['string <strong>Some description</strong>', []];
        yield 'HTML description with attributes' => ['User <a href="/users">Details</a>', ['User']];
        yield 'self-closing HTML description' => ['User <br/>Details', ['User']];
        yield 'HTML description closed in another letter case' => ['User <P>Details</p>', ['User']];
        yield 'uppercase HTML description' => ['User <STRONG>Details</STRONG>', ['User']];
        yield 'line break without a closing slash' => ['User <br> Details', ['User']];
        yield 'uppercase line break without a closing slash' => ['string <BR>Details', []];
        yield 'horizontal rule without a closing slash' => ['User <hr>', ['User']];
        yield 'word break without a closing slash' => ['User <wbr>Details', ['User']];
        yield 'generic argument that starts like a line break' => ['Collection <Branch>', ['Collection', 'Branch']];
        yield 'HTML description left open' => ['User <p>Details', ['User']];
        yield 'HTML description left open before a space' => ['User <p> Details', ['User']];
        yield 'HTML description left open after a scalar' => ['string <code>Details', []];
        yield 'HTML heading left open' => ['User <h2>Details', ['User']];
        yield 'uppercase tag left open is a generic argument' => ['Collection <T>', ['Collection', 'T']];
        yield 'lowercase keyword is a generic argument' => ['list <int>|User', ['User']];
        yield 'lowercase name is a generic argument' => ['Collection <user>', ['Collection', 'user']];
        yield 'template named like an HTML element' => ['Collection <P>|User', ['Collection', 'P', 'User']];
        yield 'name that starts like an HTML element' => ['Collection <page>', ['Collection', 'page']];
        yield 'closing tag of a later annotation' => [
            "Collection <User>\n * @return string Details</User>",
            ['Collection', 'User'],
        ];
        yield 'array shape' => ['array{user: \Acme\User}', ['Acme\User']];
        yield 'object shape' => ['object{user: \Acme\User}', ['Acme\User']];
        yield 'optional and numeric shape keys' => ['array{0: \Acme\A, b?: \Acme\B}', ['Acme\A', 'Acme\B']];
        yield 'unsealed shape' => ['array{a: int, ...<string, \Acme\User>}', ['Acme\User']];
        yield 'shape with a trailing comma' => ['array{a: \Acme\User,}', ['Acme\User']];
        yield 'shape keys after nested types' => [
            'array{users: list<User>, mapper: callable(Admin): Result, nested: array{owner: Owner}}',
            ['User', 'Admin', 'Result', 'Owner'],
        ];
        yield 'generic variance after a nested shape' => [
            'Collection<array{user: User}, covariant Admin>',
            ['Collection', 'User', 'Admin'],
        ];
        yield 'callable' => [
            'callable(\Acme\A $a, \Acme\B ...$b, int=): \Acme\C',
            ['Acme\A', 'Acme\B', 'Acme\C'],
        ];
        yield 'conditional' => ['($flag is \Acme\A ? \Acme\B : \Acme\C)', ['Acme\A', 'Acme\B', 'Acme\C']];
        yield 'class constant' => ['\Acme\Status::ACTIVE|\Acme\Status::IN_*', ['Acme\Status']];
        yield 'class constant after whitespace' => ['\Acme\Status:: ACTIVE', ['Acme\Status']];
        yield 'class constant operator after whitespace' => ['\Acme\Status ::ACTIVE', ['Acme\Status']];
        yield 'class constant operator between whitespace' => ['\Acme\Status :: ACTIVE', ['Acme\Status']];
        yield 'class constant operator between tabs' => ["\\Acme\\Status\t \t::\t\t ACTIVE", ['Acme\Status']];
        yield 'union after a class constant after whitespace' => [
            '\Acme\Status:: ACTIVE|\Acme\User',
            ['Acme\Status', 'Acme\User'],
        ];
        yield 'union after a class constant operator between whitespace' => [
            "\\Acme\\Status \t::\t ACTIVE|\\Acme\\User",
            ['Acme\Status', 'Acme\User'],
        ];
        yield 'intersection after a class constant after whitespace' => [
            '\Acme\Status:: ACTIVE&\Acme\User',
            ['Acme\Status', 'Acme\User'],
        ];
        yield 'wildcard class constant after whitespace' => [
            '\Acme\Status:: IN_*|\Acme\Status :: *_ACTIVE',
            ['Acme\Status'],
        ];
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

        // relative names, in the global namespace
        yield 'unqualified' => ['User', ['User']];
        yield 'qualified' => ['Acme\Entity\User', ['Acme\Entity\User']];
        yield 'namespace-relative' => ['namespace\Entity\User', ['Entity\User']];
        yield 'unqualified argument' => ['Collection<int, User>', ['Collection', 'User']];
        yield 'unqualified and fully qualified' => ['User|\User|\Acme\User', ['User', 'Acme\User']];
        yield 'unqualified array' => ['User[]|null', ['User']];
        yield 'unqualified class constant' => ['Status::ACTIVE|self::DEFAULT', ['Status']];
        yield 'unqualified class constant after whitespace' => ['Status:: ACTIVE', ['Status']];
        yield 'unqualified class constant after tabs' => ["Status::\t\t ACTIVE", ['Status']];
        yield 'unqualified class constant operator after whitespace' => ['Status ::ACTIVE', ['Status']];
        yield 'unqualified class constant operator between whitespace' => ['Status :: ACTIVE', ['Status']];
        yield 'unqualified class constant operator between tabs' => ["Status\t \t::\t\t ACTIVE", ['Status']];
        yield 'union after an unqualified class constant after whitespace' => [
            'Status:: ACTIVE|User',
            ['Status', 'User'],
        ];
        yield 'union after an unqualified class constant operator between whitespace' => [
            "Status \t::\t ACTIVE|User",
            ['Status', 'User'],
        ];
        yield 'intersection after an unqualified class constant after whitespace' => [
            'Status:: ACTIVE&User',
            ['Status', 'User'],
        ];
        yield 'unqualified wildcard class constant after whitespace' => ['Status:: PREFIX_*', ['Status']];
        yield 'unqualified class constant after whitespace in a generic' => ['value-of<Status:: VALUES>', ['Status']];
        yield 'unqualified class constant operator between whitespace in a generic' => [
            "value-of<Status \t::\t VALUES>|User",
            ['Status', 'User'],
        ];
        yield 'unqualified class constants after whitespace in a union' => [
            'Status:: ACTIVE|Other:: VALUE',
            ['Status', 'Other'],
        ];
        yield 'constant of self after whitespace' => ['self:: DEFAULT|static :: OTHER', []];
        yield 'description after a class constant operator between whitespace' => [
            'Status :: ACTIVE The status',
            ['Status'],
        ];
        yield 'unqualified class constant shape key' => [
            'array{Key::ID: int, Other :: ID: User}',
            ['Key', 'Other', 'User'],
        ];
        yield 'class constant operator without a constant' => ['Status ::', ['Status']];
        yield 'class constant operator on the next line' => ["Status\n * ::ACTIVE|User", ['Status']];
        yield 'unqualified shape' => ['array{user: User, admin?: Admin, int: int}', ['User', 'Admin']];
        yield 'unqualified shape key and value' => ['array{User: User}', ['User']];
        yield 'space before optional shape key colon' => ['array{owner? : int}', []];
        yield 'spaces around optional shape key marker' => [
            'object{owner ? : User, \Acme\Key? : Admin}',
            ['User', 'Admin'],
        ];
        yield 'multiline optional shape key colon' => ["array{\n *     owner?\n *         : User\n * }", ['User']];
        yield 'optional shape key named like its value' => ['array{User? : User}', ['User']];
        yield 'unqualified callable' => ['callable(User $user, Admin ...$admins): Result', ['User', 'Admin', 'Result']];
        yield 'unnamed by-reference callable parameter' => [
            'callable(User&, Admin): Result',
            ['User', 'Admin', 'Result'],
        ];
        yield 'last unnamed by-reference callable parameter' => ['callable(User&): Result', ['User', 'Result']];
        yield 'optional unnamed by-reference callable parameter' => ['callable(User&=): Result', ['User', 'Result']];
        yield 'named by-reference callable parameter' => ['callable(User &$user): Result', ['User', 'Result']];
        yield 'variadic by-reference callable parameter' => ['callable(User &...): Result', ['User', 'Result']];
        yield 'nested by-reference callable parameters' => [
            'callable(callable(User&): Admin&, Result&): void',
            ['User', 'Admin', 'Result'],
        ];
        yield 'by-reference Closure parameter after whitespace' => [
            '\Closure (User &, Admin): Result',
            ['Closure', 'User', 'Admin', 'Result'],
        ];
        yield 'by-reference templated callable parameter' => [
            'callable<T>(T&, User&): Result',
            ['User', 'Result'],
        ];
        yield 'optional relative callable parameter' => ['callable(User=): Result', ['User', 'Result']];
        yield 'variadic relative callable parameter' => ['callable(User...): Result', ['User', 'Result']];
        yield 'optional fully qualified callable parameter' => [
            'callable(\Acme\User=): \Acme\Result',
            ['Acme\User', 'Acme\Result'],
        ];
        yield 'optional and variadic callable parameters' => [
            'callable(User=, Admin...): Result',
            ['User', 'Admin', 'Result'],
        ];
        yield 'named variadic without whitespace' => ['callable(User...$users): Result', ['User', 'Result']];
        yield 'named variadic as the only class' => ['callable(User...$users): void', ['User']];
        yield 'optional generic callable parameter' => ['callable(array<User>=): void', ['User']];
        yield 'optional callable parameter as the only name' => ['callable(User=): void', ['User']];
        yield 'covariant generic argument' => ['Collection<covariant User>', ['Collection', 'User']];
        yield 'contravariant generic argument' => ['Collection<contravariant User>', ['Collection', 'User']];
        yield 'fully qualified covariant argument' => ['Collection<covariant \App\User>', ['Collection', 'App\User']];
        yield 'nested generic variance' => ['list<Collection<covariant User>>', ['Collection', 'User']];
        yield 'multiple generic variance arguments' => [
            'Map<contravariant Key, covariant Value>',
            ['Map', 'Key', 'Value'],
        ];
        yield 'multiline generic variance' => [
            "Collection<\n *     covariant\n *     User\n * >",
            ['Collection', 'User'],
        ];
        yield 'class-like named like a variance' => [
            'Collection<covariant>|Map<covariant , contravariant >|callable(contravariant $a): void',
            ['Collection', 'covariant', 'Map', 'contravariant'],
        ];
        yield 'class-like named like a variance before an operator' => [
            'Collection<covariant | User, contravariant & Admin, covariant []>',
            ['Collection', 'covariant', 'User', 'contravariant', 'Admin'],
        ];
        yield 'space before callable signature' => ['callable (User): Result', ['User', 'Result']];
        yield 'space before callable return separator' => ['callable(User) : Result', ['User', 'Result']];
        yield 'callable return as the only dependency' => ['callable() : Result', ['Result']];
        yield 'spaces around callable signature' => ['callable (User) : Result', ['User', 'Result']];
        yield 'fully qualified spaced callable signature' => [
            'callable (\Acme\User) : \Acme\Result',
            ['Acme\User', 'Acme\Result'],
        ];
        yield 'spaced callable signature in a union' => [
            'Admin|Callable (User) : Result|null The handler',
            ['Admin', 'User', 'Result'],
        ];
        yield 'callable with a description in parentheses' => ['callable (handler)', []];
        yield 'union before callable description' => ['User|callable (optional)', ['User']];
        yield 'multiple dependencies before callable description' => [
            'User|Admin|callable (see docs)',
            ['User', 'Admin'],
        ];
        yield 'name with a description in parentheses' => ['User (formerly Admin)', ['User']];
        yield 'space before fully qualified Closure signature' => [
            '\Closure (\Acme\User): \Acme\Result',
            ['Closure', 'Acme\User', 'Acme\Result'],
        ];
        yield 'space before relative Closure signature' => ['closure (User) : Result', ['closure', 'User', 'Result']];
        yield 'space before pure-callable signature' => ['pure-callable (User): Result', ['User', 'Result']];
        yield 'space before pure-Closure signature' => ['pure-Closure (User): Result|null', ['User', 'Result']];
        yield 'spaced Closure signature in a union' => [
            'Admin|\Closure (User): Result|null The handler',
            ['Admin', 'Closure', 'User', 'Result'],
        ];
        yield 'spaced Closure signature in a generic' => [
            'list<\Closure (User): Result>',
            ['Closure', 'User', 'Result'],
        ];
        yield 'Closure with a description in parentheses' => ['\Closure (the handler)', ['Closure']];
        yield 'relative Closure with a description in parentheses' => ['Closure (optional)', ['Closure']];
        yield 'pure-callable with a description in parentheses' => ['User|pure-callable (see docs)', ['User']];
        yield 'callable template' => ['callable<T>(T): T', []];
        yield 'bound callable template' => ['callable<T of object>(T): \Acme\Result', ['Acme\Result']];
        yield 'callable template bounds and default' => [
            'callable<T of User = Admin, U as Owner, V super Guest>(T, U): Result<V>',
            ['User', 'Admin', 'Owner', 'Guest', 'Result'],
        ];
        yield 'Closure templates' => [
            '\Closure<TKey, TValue>(TKey): TValue|Closure<T>(T): T|pure-callable<T>(T): T',
            ['Closure'],
        ];
        yield 'space before templated callable signature' => [
            'Closure<T of \Acme\Model> (T): list<T> The mapper',
            ['Closure', 'Acme\Model'],
        ];
        yield 'templated callable with a description in parentheses' => ['User|callable<T> (see docs)', ['User']];
        yield 'multiline callable templates' => [
            "callable<\n *     T of User,\n *     U\n * >(T): U",
            ['User'],
        ];
        yield 'nested templated callable' => ['list<callable<T of User>(T): T>|Admin', ['User', 'Admin']];
        yield 'nested templated callable after a space' => [
            'list<callable <T of User>(T): T>|Admin',
            ['User', 'Admin'],
        ];
        yield 'nested Closure templates after a space' => ['array{map: \Closure <T>(T): T}', ['Closure']];
        yield 'callable template with a generic bound' => ['callable<T of array<int, User>, U>(U): T', ['User']];
        yield 'callable template as a shape key and value' => ['callable<T>(array{T: T, user: User}): T', ['User']];
        yield 'template bound outside a callable' => ['Collection<T of User>', []];
        yield 'callable template bound missing' => ['callable<T of>(T): User', []];
        yield 'callable template named like a later sibling' => [
            'array{cb: callable<User>(User): void, item: User}',
            ['User'],
        ];
        yield 'callable template named like an earlier sibling' => [
            'array{item: User, cb: callable<User>(User): void}',
            ['User'],
        ];
        yield 'callable template ends with its callable in a union' => ['callable<T>(T): T|T', ['T']];
        yield 'callable template ends with the enclosing generic' => ['list<callable<T>(T): T>|T', ['T']];
        yield 'callable templates of sibling callables' => ['callable<T>(T): T|callable<U>(U): U|User', ['User']];
        yield 'callable template default without whitespace' => ['callable<T=User>(T): Result', ['User', 'Result']];
        yield 'callable template bound and default without whitespace' => [
            'callable<T of User=Admin, U =Owner>(T): Result',
            ['User', 'Admin', 'Owner', 'Result'],
        ];
        yield 'optional parameter in a callable template bound' => [
            'callable<T of callable(User=): Admin>(T): T',
            ['User', 'Admin'],
        ];
        yield 'callable template default missing' => ['callable<T=>(T): User', []];
        yield 'nested callable templates' => ['callable<T of callable<U>(U): U, V>(T): V', []];
        yield 'templated callable as a parameter of one' => ['callable<T>(callable<U>(U): T): User', []];
        yield 'parenthesized type before a spaced colon' => ['(User|Admin) : the owner', ['User', 'Admin']];
        yield 'unqualified conditional' => ['($user is User ? Admin : null)', ['User', 'Admin']];
        yield 'name starting with a keyword' => ['Stringable|int_|namespace', ['Stringable', 'int_', 'namespace']];
        yield 'description after an unqualified name' => ['User The Legacy user', ['User']];
        yield 'nullable relative nested array' => ['?User[][]', ['User']];
        yield 'fully qualified keyword' => ['\\int|\\string', ['int', 'string']];
        yield 'keyword prefixes in class names' => [
            'integerThing|int0|string_type',
            ['integerThing', 'int0', 'string_type'],
        ];
        yield 'lowercase relative generic argument' => ['array<string, user>', ['user']];
        yield 'non-ASCII relative generic argument' => ["list<User\xc3\xa9>", ["User\xc3\xa9"]];
        yield 'negated relative operand' => ['not User', ['User']];
        yield 'simple name before multiline union' => ["User\n * | Admin", ['User', 'Admin']];
        yield 'simple name before multiline intersection' => ["User\n * & Owner", ['User', 'Owner']];
        yield 'scalar before multiline union' => ["string\n * | User", ['User']];
        yield 'array before multiline union' => ["User[]\n * | Admin", ['User', 'Admin']];
        yield 'class named like a range bound' => ['Max', ['Max']];
        yield 'lowercase class named like a range bound' => ['min', ['min']];
        yield 'classes named like range bounds in a union' => ['Min|Max', ['Min', 'Max']];
        yield 'class named like a range bound in a generic' => ['list<Max>', ['Max']];
        yield 'class named like a range bound after a range' => ['array<int<0, max>, Max>', ['Max']];
        yield 'class named like a range bound beside a range' => ['int<min, max>|Min|list<max>', ['Min', 'max']];
        yield 'class constant as a range bound' => ['int<Limit::LOW, max>', ['Limit']];
        yield 'constant of a class named like a range bound as the upper bound' => ['int<min, Max::LIMIT>', ['Max']];
        yield 'constant of a class named like a range bound as the lower bound' => ['int<Min::LIMIT, max>', ['Min']];
        yield 'constant after whitespace of a class named like a range bound' => [
            "int<Min :: LIMIT, Max\t::\tLIMIT>",
            ['Min', 'Max'],
        ];
        yield 'constants of classes named like range bounds as both bounds' => [
            'int<min::LOW, max::HIGH>|int<min, max>',
            ['min', 'max'],
        ];
        yield 'class named like a keyword' => ['Resource', ['Resource']];
        yield 'uppercase class named like a keyword' => ['NUMBER', ['NUMBER']];
        yield 'classes named like keywords in a union' => [
            'Integer|Boolean|Double|Number|Numeric|Scalar|Resource|Noreturn|Not',
            ['Integer', 'Boolean', 'Double', 'Number', 'Numeric', 'Scalar', 'Resource', 'Noreturn', 'Not'],
        ];
        yield 'class named like a keyword in a generic' => [
            'list<Resource>|array<integer, Number>',
            ['Resource', 'Number'],
        ];
        yield 'class named like a keyword after the negation' => ['not Not', ['Not']];

        // nothing to find
        yield 'keywords' => [
            'int|integer|string|bool|boolean|true|false|null|float|double|array|iterable|callable|resource'
            . '|mixed|void|object|never|noreturn|list|scalar|number|numeric|empty|self|static|parent',
            [],
        ];
        yield 'keywords in any case' => ['INT|String|NULL|Static', []];
        yield 'lowercase keywords a class-like can be named like' => [
            'array<integer, boolean>|list<resource>|callable(number...): scalar',
            [],
        ];
        yield 'hyphenated keywords' => ['class-string|non-empty-list<positive-int>|array-key', []];
        yield 'integer range bounds' => ['int<min, max>', []];
        yield 'integer range bounds in any case' => ['INT<Min, MAX>', []];
        yield 'integer range with one bound' => ['int<0, max>|int<min, 0>', []];
        yield 'integer range after a space in a generic' => ['list<int <min, max>>', []];
        yield 'nested integer ranges' => ['array<int<min, max>, list<int<0, max>>>', []];
        yield 'variable in a conditional' => ['($flag is not null ? int : string)', []];
        yield 'doubled separator in a relative name' => ['Acme\\\\User', []];
        yield 'separator after a relative name' => ['Acme\\', []];
        yield 'digit first in a relative name' => ['1Acme|Acme\1User', []];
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
        yield 'union operand missing before a comma' => ['array<User|, Admin>', []];
        yield 'intersection operand missing before a comma' => ['array<User&, Admin>', []];
        yield 'intersection operand missing inside a callable generic parameter' => [
            'callable(array<User&, Admin>): Result',
            [],
        ];
        yield 'intersection operand missing inside callable parentheses' => ['callable((User&), Admin): Result', []];
        yield 'shape value missing before a comma' => ['array{user: , admin: Admin}', []];
        yield 'class constant name on the next line' => ["Status::\n * ACTIVE", []];
        yield 'class constant name on the next line in a generic' => ["list<Status::\n * ACTIVE>|User", []];
        yield 'class constant operator on the next line in a generic' => ["list<Status\n * ::ACTIVE>|User", []];
        yield 'class constant of no name' => ['Collection<User>::ACTIVE', []];
        yield 'static property instead of a class constant' => ['Status::$instance', []];
        yield 'unclosed generic' => ['Collection<\Acme\User', []];
        yield 'unclosed shape' => ['array{user: \Acme\User', []];
        yield 'unclosed literal' => ["\\Acme\\User|'open", []];
        yield 'literal ending in an escape' => ['\Acme\User|"open\\', []];
        yield 'mismatched closer' => ['array<\Acme\User}', []];
        yield 'stray closer' => ['\Acme\User)', []];
        yield 'stray closer after a balanced generic' => ['list<User>>', []];
        yield 'unclosed shape after a balanced generic' => ['list<User>|array{owner: Admin', []];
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
        yield 'no namespace separator' => ['/** @return User */', ['User']];

        yield 'no annotation at all' => ['/** Returns the User. */', []];

        yield 'no annotation' => ['/** This class references \Acme\User. */', []];

        yield 'callable template is local to its annotation' => [
            <<<'DOC'
            /**
             * @param callable<T>(T): Result $mapper
             * @return T
             */
            DOC,
            ['Result', 'T'],
        ];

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
            ['Collection', 'Acme\Entity\User', 'Acme\Collection', 'Acme\Entity\Admin'],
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

        yield 'array shape with an end of line comment' => [
            <<<'DOC'
            /**
             * @return array{
             *     user: \App\Infrastructure\UserRecord, // Displayed by \App\UI\UserController
             *     role: Role
             * }
             * @used-by \App\UI\AccountPage
             */
            DOC,
            ['App\Infrastructure\UserRecord', 'Role'],
        ];

        yield 'generic with an end of line comment' => [
            <<<'DOC'
            /**
             * @return array<
             *     int, // user ID
             *     \App\Infrastructure\UserRecord
             * >
             */
            DOC,
            ['App\Infrastructure\UserRecord'],
        ];

        yield 'generic inside a shape with an end of line comment' => [
            <<<'DOC'
            /**
             * @return array{users: array<
             *     int, // user ID
             *     \App\Infrastructure\UserRecord // Displayed by \App\UI\UserController
             * >}
             */
            DOC,
            ['App\Infrastructure\UserRecord'],
        ];

        yield 'callable parameters with an end of line comment' => [
            <<<'DOC'
            /**
             * @return callable(
             *     int, // user ID
             *     \App\Infrastructure\UserRecord
             * ): void
             */
            DOC,
            ['App\Infrastructure\UserRecord'],
        ];

        yield 'a comment outside delimiters ends the type' => [
            <<<'DOC'
            /**
             * @return int| // user ID
             *     \App\Infrastructure\UserRecord
             */
            DOC,
            [],
        ];

        yield 'a double slash inside a literal is not a comment' => [
            <<<'DOC'
            /** @return array{scheme: 'https://', user: User} */
            DOC,
            ['User'],
        ];

        yield 'an unclosed shape cannot be closed by a comment' => [
            <<<'DOC'
            /**
             * @return array{
             *     user: User, // }
             * @throws QueryException
             */
            DOC,
            ['QueryException'],
        ];

        yield 'a single slash is not a comment' => [
            <<<'DOC'
            /**
             * @return array{
             *     user: User, / Invalid
             *     role: Role
             * }
             */
            DOC,
            [],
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

        yield 'wildcard class constants ending at the docblock end' => [
            '/** @return int|\Acme\Status::IN_*|Other::*_ACTIVE|User :: **/',
            ['Acme\Status', 'Other', 'User'],
        ];

        yield 'separator at the docblock end' => ['/** @return \*/', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('provideTypesTouchingTheDocblockEnd')]
    public function testReadsARelativeNameTouchingTheDocblockEnd(string $type, array $expected): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();

        foreach (['/** @var %s*/', "/**\n * @var %s*/", '/** @var %s */', "/**\n * @var %s\n */"] as $format) {
            $docblock = sprintf($format, $type);

            $this->assertSame($expected, $simplePhpDocParser->extractClassNames($docblock), $docblock);
        }
    }

    /** @return Iterator<string, array{string, list<string>}> */
    public static function provideTypesTouchingTheDocblockEnd(): Iterator
    {
        yield 'union' => ['Bar|Baz', ['Bar', 'Baz']];
        yield 'intersection' => ['Bar&Baz', ['Bar', 'Baz']];
        yield 'callable return type' => ['callable(Bar):Baz', ['Bar', 'Baz']];
        yield 'union after a generic' => ['list<Bar>|Baz', ['Bar', 'Baz']];
        yield 'only name after a keyword' => ['static|Bar', ['Bar']];
        yield 'only name as a callable return type' => ['callable():Bar', ['Bar']];

        // unchanged
        yield 'single relative name' => ['Bar', ['Bar']];
        yield 'fully qualified union' => ['\Foo\Bar|\Foo\Baz', ['Foo\Bar', 'Foo\Baz']];
        yield 'wildcard generic before a name' => ['Bar<*>|Baz', ['Bar', 'Baz']];
        yield 'wildcard class constant' => ['Bar::A_*', ['Bar']];
        yield 'any class constant' => ['Bar::*', ['Bar']];
        yield 'incomplete union' => ['\Foo\Bar|', []];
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

    public function testReadsADocblockOfManyAnnotationsWithOneLateSeparator(): void
    {
        $docblock = "/**\n"
            . str_repeat(" * @param string \$name A description without a separator.\n", 20_000)
            . " * @return \\Acme\\Last\n */";

        $this->assertSame(['Acme\Last'], (new SimplePhpDocParser())->extractClassNames($docblock));
    }

    public function testReadsLateRelativeNamesAndLocalTypesAfterManyScalarAnnotations(): void
    {
        $docblock = "/**\n"
            . str_repeat(" * @param array<string, list<int|null>> \$values\n", 20_000)
            . " * @return T|user\n * @template T\n */";
        $parser   = new SimplePhpDocParser();

        $this->assertSame(['App\\user'], $parser->extractClassNames($docblock, 'App'));
        $this->assertSame(['T' => true], $parser->extractLocalTypes($docblock));
    }

    /**
     * @param array<string, string> $aliases
     * @param list<string>          $expected
     */
    #[DataProvider('provideRelativeNames')]
    public function testResolvesARelativeNameLikeANameInCode(
        string $type,
        string $namespace,
        array $aliases,
        array $expected
    ): void {
        $this->assertSame(
            $expected,
            (new SimplePhpDocParser())->extractClassNames(sprintf('/** @var %s */', $type), $namespace, $aliases)
        );
    }

    /** @return Iterator<string, array{string, string, array<string, string>, list<string>}> */
    public static function provideRelativeNames(): Iterator
    {
        $aliases = [
            'orm'  => 'Doctrine\ORM\Mapping',
            'user' => 'Acme\Entity\User',
            'base' => 'Acme\Entity\AbstractUser',
        ];

        yield 'global namespace' => ['Bar', '', [], ['Bar']];
        yield 'global namespace, qualified' => ['Entity\Bar', '', [], ['Entity\Bar']];
        yield 'current namespace' => ['Bar', 'App', [], ['App\Bar']];
        yield 'subnamespace' => ['Entity\Bar', 'App\Domain', [], ['App\Domain\Entity\Bar']];
        yield 'namespace keyword' => ['namespace\Entity\Bar', 'App', [], ['App\Entity\Bar']];
        yield 'imported class' => ['User', 'App', $aliases, ['Acme\Entity\User']];
        yield 'imported class in another case' => ['USER', 'App', $aliases, ['Acme\Entity\User']];
        yield 'aliased class' => ['Base', 'App', $aliases, ['Acme\Entity\AbstractUser']];
        yield 'imported namespace' => ['ORM\Entity', 'App', $aliases, ['Doctrine\ORM\Mapping\Entity']];
        yield 'imported namespace, nested' => ['ORM\Id\Uuid', 'App', $aliases, ['Doctrine\ORM\Mapping\Id\Uuid']];
        yield 'imported in the global namespace' => ['ORM\Entity', '', $aliases, ['Doctrine\ORM\Mapping\Entity']];
        yield 'only the first segment is an alias' => ['Entity\User', 'App', $aliases, ['App\Entity\User']];
        yield 'fully qualified ignores the imports' => ['\User|\ORM\Entity', 'App', $aliases, ['User', 'ORM\Entity']];
        yield 'same class by two spellings' => ['User|\Acme\Entity\User', 'App', $aliases, ['Acme\Entity\User']];
        yield 'description after a full stop' => ['Bar. See Baz', 'App', [], ['App\Bar']];
        yield 'qualified relative name followed by a full stop' => [
            'Entity\User. See Baz',
            'App',
            [],
            ['App\Entity\User'],
        ];
        yield 'full stop after a union' => ['Bar|User.', 'App', $aliases, ['App\Bar', 'Acme\Entity\User']];
        yield 'full stop after a keyword' => ['Bar|null. None', 'App', [], ['App\Bar']];
        yield 'full stop inside a word' => ['e.g. Bar', 'App', [], []];
        yield 'full stop inside delimiters' => ['list<Bar.>', 'App', [], []];
        yield 'keyword in a namespace' => ['string|self|list<int>', 'App', $aliases, []];
        yield 'class constant of an imported class after whitespace' => [
            'User:: ACTIVE|Base :: DEFAULT',
            'App',
            $aliases,
            ['Acme\Entity\User', 'Acme\Entity\AbstractUser'],
        ];
        yield 'class constant named like an import after whitespace' => [
            "Status:: USER|ORM\\Status\t::\tBASE|Bar",
            'App',
            $aliases,
            ['App\Status', 'Doctrine\ORM\Mapping\Status', 'App\Bar'],
        ];

        $resource = ['resource' => 'Acme\Http\Resource'];

        yield 'class named like a keyword' => ['Resource', 'App', [], ['App\Resource']];
        yield 'imported class named like a keyword' => ['Resource', 'App', $resource, ['Acme\Http\Resource']];
        yield 'lowercase keyword of an imported class' => ['resource', 'App', $resource, ['Acme\Http\Resource']];
        yield 'lowercase keyword of an imported class in a generic' => [
            'list<resource>|number',
            'App',
            $resource,
            ['Acme\Http\Resource'],
        ];
        yield 'lowercase keyword beside other imports' => ['resource|list<number>', 'App', $aliases, []];
        yield 'mixed' => [
            'array<string, Bar|ORM\Entity|\Acme\Baz>',
            'App',
            $aliases,
            ['App\Bar', 'Doctrine\ORM\Mapping\Entity', 'Acme\Baz'],
        ];
    }

    public function testATemplateOrTypeAliasIsNoClassName(): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();
        $docblock           = <<<'DOC'
            /**
             * @param class-string<T> $class
             * @template T of object
             * @template-covariant TValue
             * @phpstan-type Row array{id: int}
             * @psalm-type Rows = list<Row>
             * @phpstan-import-type Cell from Table
             * @phpstan-import-type Header from Table as TableHeader
             * @template
             * @return T|TValue|Row|Rows|Cell|TableHeader|TKey|Header|Entity\T
             */
            DOC;

        $this->assertSame(
            ['App\Header', 'App\Entity\T'],
            $simplePhpDocParser->extractClassNames($docblock, 'App', [], ['TKey' => true])
        );
        $this->assertSame(
            ['T' => true, 'TValue' => true, 'Row' => true, 'Rows' => true, 'Cell' => true, 'TableHeader' => true],
            $simplePhpDocParser->extractLocalTypes($docblock)
        );
        $this->assertSame([], $simplePhpDocParser->extractLocalTypes('/** @return T */'));
        $this->assertSame([], $simplePhpDocParser->extractLocalTypes('/** A template-free -type of prose. */'));
    }

    /** A union of any length is read, and so are the annotations after it. */
    #[DataProvider('provideUnionLengths')]
    public function testExtractsFromAUnionOfAnyLength(int $length): void
    {
        $expected = [];

        for ($index = 0; $index < $length; $index++) {
            $expected[] = 'Acme\Member' . $index;
        }

        $docblock = sprintf(
            "/**\n * @param \\%s \$member\n * @return \\Acme\\After\n */",
            implode('|\\', $expected)
        );

        $expected[] = 'Acme\After';

        $this->assertSame($expected, (new SimplePhpDocParser())->extractClassNames($docblock));
    }

    /** @return Iterator<string, array{int}> */
    public static function provideUnionLengths(): Iterator
    {
        yield 'as many simple types as one match captures' => [32];
        yield 'one simple type more than one match captures' => [33];
        yield 'more simple types than a repeated match stays within its limits for' => [200_000];
    }

    public function testKeepsNoStateBetweenDocblocks(): void
    {
        $simplePhpDocParser = new SimplePhpDocParser();

        $this->assertSame(['Acme\First'], $simplePhpDocParser->extractClassNames('/** @return \Acme\First */'));
        $this->assertSame([], $simplePhpDocParser->extractClassNames('/** @return Collection<\Acme\Open */'));
        $this->assertSame(['Acme\Second'], $simplePhpDocParser->extractClassNames('/** @return \Acme\Second */'));
    }
}
