<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser;

use App\Foo;
use BackedEnum;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnitEnum;

#[CoversClass(ClassNode::class)]
final class ClassNodeTest extends TestCase
{
    public function testNameHelpersAndLayerChecks(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\CreateOrderHandler',
            file:         '/src/CreateOrderHandler.php',
            line:         12,
            layer:        'Application',
            extends:      null,
            isAbstract:   false,
            isFinal:      true,
            isInterface:  false,
            isReadonly:   false,
        );

        $this->assertSame('CreateOrderHandler', $classNode->shortName());
        $this->assertTrue($classNode->isClass());
        $this->assertTrue($classNode->isInLayer('Application'));
        $this->assertFalse($classNode->isInLayer('Domain'));
        $this->assertTrue($classNode->nameStartsWith('Create'));
        $this->assertTrue($classNode->nameEndsWith('Handler'));
        $this->assertTrue($classNode->nameMatches('/Order/'));
        $this->assertFalse($classNode->nameMatches('/^App\\\\Domain\\\\CreateOrderHandler$/'));
        $this->assertTrue($classNode->nameMatches('/^App\\\\Domain\\\\CreateOrderHandler$/', isFullName: true));
    }

    public function testShortNameReturnsFullNameForGlobalNamespaceClass(): void
    {
        $classNode = new ClassNode(
            className:    'GlobalHelper',
            file:         '/src/GlobalHelper.php',
            line:         1,
            layer:        null,
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
        );

        $this->assertSame('GlobalHelper', $classNode->shortName());
    }

    public function testIsClassReturnsFalseForInterfacesAndTraits(): void
    {
        $interfaceNode = new ClassNode(
            className: 'App\\Contracts\\OrderService',
            file: '/src/OrderService.php',
            line: 1,
            layer: 'Contracts',
            extends: null,
            isAbstract: false,
            isFinal: false,
            isInterface: true,
            isReadonly: false,
        );

        $traitNode = new ClassNode(
            className: 'App\\Shared\\LogsMessages',
            file: '/src/LogsMessages.php',
            line: 1,
            layer: 'Shared',
            extends: null,
            isAbstract: false,
            isFinal: false,
            isInterface: false,
            isReadonly: false,
            isTrait: true,
        );

        $enumNode = new ClassNode(
            className: 'App\\Domain\\Status',
            file: '/src/Status.php',
            line: 1,
            layer: 'Domain',
            extends: null,
            isAbstract: false,
            isFinal: false,
            isInterface: false,
            isReadonly: false,
            isEnum: true,
        );

        $this->assertFalse($interfaceNode->isClass());
        $this->assertFalse($traitNode->isClass());
        $this->assertFalse($enumNode->isClass());
    }

    public function testIsBackedEnumRequiresEnumWithBackingType(): void
    {
        $this->assertTrue($this->makeEnumNode('string')->isBackedEnum());
        $this->assertTrue($this->makeEnumNode('int')->isBackedEnum());
        $this->assertFalse($this->makeEnumNode(null)->isBackedEnum());
        $this->assertFalse($this->makeEnumNode('int', isEnum: false)->isBackedEnum());
    }

    public function testEnumImplementsImplicitEnumInterfaces(): void
    {
        $pureEnum = $this->makeEnumNode(null);

        $this->assertTrue($pureEnum->implementsInterface('UnitEnum'));
        $this->assertTrue($pureEnum->implementsInterface('\\' . UnitEnum::class));
        $this->assertTrue($pureEnum->implementsInterface('unitenum'));
        $this->assertFalse($pureEnum->implementsInterface('BackedEnum'));

        $backedEnum = $this->makeEnumNode('string');

        $this->assertTrue($backedEnum->implementsInterface('UnitEnum'));
        $this->assertTrue($backedEnum->implementsInterface('BackedEnum'));
        $this->assertTrue($backedEnum->implementsInterface('\\' . BackedEnum::class));
        $this->assertTrue($backedEnum->implementsInterface('backedenum'));

        $class = $this->makeEnumNode('string', isEnum: false);

        $this->assertFalse($class->implementsInterface('UnitEnum'));
        $this->assertFalse($class->implementsInterface('BackedEnum'));
    }

    public function testGetTypeReturnsClassLikeKind(): void
    {
        $this->assertSame('Class', $this->makeTypedNode()->getType());
        $this->assertSame('Interface', $this->makeTypedNode(isInterface: true)->getType());
        $this->assertSame('Trait', $this->makeTypedNode(isTrait: true)->getType());
        $this->assertSame('Enum', $this->makeTypedNode(isEnum: true)->getType());
    }

    public function testGetTypeReturnsClassForAbstractFinalAndReadonlyClasses(): void
    {
        $this->assertSame('Class', $this->makeTypedNode(isAbstract: true)->getType());
        $this->assertSame('Class', $this->makeTypedNode(isFinal: true)->getType());
        $this->assertSame('Class', $this->makeTypedNode(isReadonly: true)->getType());
    }

    private function makeEnumNode(?string $enumBackingType, bool $isEnum = true): ClassNode
    {
        return new ClassNode(
            className:       Foo::class,
            file:            '/fake.php',
            line:            1,
            layer:           null,
            extends:         null,
            isAbstract:      false,
            isFinal:         false,
            isInterface:     false,
            isReadonly:      false,
            isEnum:          $isEnum,
            enumBackingType: $enumBackingType,
        );
    }

    private function makeTypedNode(
        bool $isInterface = false,
        bool $isTrait = false,
        bool $isEnum = false,
        bool $isAbstract = false,
        bool $isFinal = false,
        bool $isReadonly = false,
    ): ClassNode {
        return new ClassNode(
            className: 'App\\Domain\\Order',
            file: '/src/Order.php',
            line: 1,
            layer: 'Domain',
            extends: null,
            isAbstract: $isAbstract,
            isFinal: $isFinal,
            isInterface: $isInterface,
            isReadonly: $isReadonly,
            isTrait: $isTrait,
            isEnum: $isEnum,
        );
    }

    public function testDependencyInterfaceCallAndSuperglobalHelpers(): void
    {
        $classNode = new ClassNode(
            className:          'App\\Domain\\OrderService',
            file:               '/src/OrderService.php',
            line:               5,
            layer:              'Domain',
            extends:            null,
            isAbstract:         false,
            isFinal:            false,
            isInterface:        false,
            isReadonly:         false,
            dependencies:       ['App\\Infrastructure\\Clock'],
            implements:         ['App\\Contracts\\OrderService'],
            functionCalls:      ['var_dump'],
            superglobals:       ['$_SERVER'],
            languageConstructs: ['exit'],
            interfaceExtends:   ['App\\Contracts\\BaseOrderService'],
            parentClasses:      ['App\\Support\\BaseOrderService'],
            parentInterfaces:   ['App\\Contracts\\RootOrderService'],
        );

        $this->assertTrue($classNode->dependsOnNamespace('App\\Infrastructure'));
        $this->assertFalse($classNode->dependsOnNamespace('App\\Application'));
        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\OrderService'));
        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\RootOrderService'));
        $this->assertTrue($classNode->extendsClass('App\\Support\\BaseOrderService'));
        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\BaseOrderService'));
        $this->assertTrue($classNode->callsFunction('var_dump'));
        $this->assertTrue($classNode->callsFunction('VAR_DUMP'));
        $this->assertTrue($classNode->callsFunction('\\var_dump'));
        $this->assertFalse($classNode->callsFunction('array_map'));
        $this->assertTrue($classNode->accessesSuperglobals());
        $this->assertTrue($classNode->usesLanguageConstruct('exit'));
        $this->assertFalse($classNode->usesLanguageConstruct('eval'));
    }

    public function testSetFunctionCallsReplacesFunctionCalls(): void
    {
        $classNode = new ClassNode(
            className:     'App\\Service',
            file:          '/src/Service.php',
            line:          5,
            layer:         'Source',
            extends:       null,
            isAbstract:    false,
            isFinal:       true,
            isInterface:   false,
            isReadonly:    false,
            functionCalls: ['?App\\helper'],
        );

        $classNode->setFunctionCalls(['App\\helper']);

        $this->assertSame(['App\\helper'], $classNode->functionCalls);
        $this->assertTrue($classNode->callsFunction('App\\helper'));
        $this->assertFalse($classNode->callsFunction('helper'));
    }

    public function testUsesLanguageConstructResolvesExitDieAliases(): void
    {
        $usesExit = new ClassNode(
            className:          'App\\Domain\\ExitService',
            file:               '/src/ExitService.php',
            line:               1,
            layer:              'Domain',
            extends:            null,
            isAbstract:         false,
            isFinal:            true,
            isInterface:        false,
            isReadonly:         false,
            languageConstructs: ['exit'],
        );

        $usesDie = new ClassNode(
            className:          'App\\Domain\\DieService',
            file:               '/src/DieService.php',
            line:               1,
            layer:              'Domain',
            extends:            null,
            isAbstract:         false,
            isFinal:            true,
            isInterface:        false,
            isReadonly:         false,
            languageConstructs: ['die'],
        );

        // `die` is a pure alias of `exit`, so either query matches either spelling.
        $this->assertTrue($usesExit->usesLanguageConstruct('exit'));
        $this->assertTrue($usesExit->usesLanguageConstruct('die'));
        $this->assertTrue($usesDie->usesLanguageConstruct('die'));
        $this->assertTrue($usesDie->usesLanguageConstruct('exit'));

        // Distinct constructs are not over-aliased.
        $this->assertFalse($usesExit->usesLanguageConstruct('echo'));
        $this->assertFalse($usesExit->usesLanguageConstruct('include'));
    }

    /** @param list<string> $recordedConstructs */
    #[DataProvider('languageConstructCasingProvider')]
    public function testUsesLanguageConstructIsCaseInsensitive(
        string $construct,
        array $recordedConstructs,
        bool $expected,
    ): void {
        $classNode = new ClassNode(
            className:          'App\\Domain\\Service',
            file:               '/src/Service.php',
            line:               1,
            layer:              'Domain',
            extends:            null,
            isAbstract:         false,
            isFinal:            true,
            isInterface:        false,
            isReadonly:         false,
            languageConstructs: $recordedConstructs,
        );

        $this->assertSame($expected, $classNode->usesLanguageConstruct($construct));
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function languageConstructCasingProvider(): iterable
    {
        yield 'EXIT matches exit'          => ['EXIT', ['exit'], true];
        yield 'ExIt matches exit'          => ['ExIt', ['exit'], true];
        yield 'DIE matches exit'           => ['DIE', ['exit'], true];
        yield 'EXIT matches die'           => ['EXIT', ['die'], true];
        yield 'ECHO matches echo'          => ['ECHO', ['echo'], true];
        yield 'IsSeT matches isset'        => ['IsSeT', ['isset'], true];
        yield 'lowercase echo still works' => ['echo', ['echo'], true];
        yield 'EVAL is not recorded'       => ['EVAL', ['exit', 'echo'], false];
        yield 'unknown construct'          => ['GoTo', ['exit'], false];
    }

    public function testImplementsInterfaceIsCaseInsensitive(): void
    {
        $classNode = new ClassNode(
            className:        Foo::class,
            file:             '/foo.php',
            line:             1,
            layer:            'Domain',
            extends:          null,
            isAbstract:       false,
            isFinal:          true,
            isInterface:      false,
            isReadonly:       false,
            implements:       ['App\\Contracts\\foointerface'],
            parentInterfaces: ['App\\Contracts\\rootinterface'],
        );

        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\FooInterface'));
        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\RootInterface'));
        $this->assertTrue($classNode->implementsInterface('\\App\\Contracts\\FooInterface'));
        $this->assertFalse($classNode->implementsInterface('App\\Contracts\\OtherInterface'));
    }

    public function testExtendsClassIsCaseInsensitive(): void
    {
        $classNode = new ClassNode(
            className:     Foo::class,
            file:          '/foo.php',
            line:          1,
            layer:         'Domain',
            extends:       'App\\Support\\baseclass',
            isAbstract:    false,
            isFinal:       true,
            isInterface:   false,
            isReadonly:    false,
            parentClasses: ['App\\Support\\rootclass'],
        );

        $this->assertTrue($classNode->extendsClass('App\\Support\\BaseClass'));
        $this->assertTrue($classNode->extendsClass('App\\Support\\RootClass'));
        $this->assertTrue($classNode->extendsClass('\\App\\Support\\BaseClass'));
        $this->assertTrue($classNode->extendsClass('\\App\\Support\\RootClass'));
        $this->assertFalse($classNode->extendsClass('App\\Support\\OtherClass'));
    }

    public function testImplementsInterfaceMatchesInterfaceExtendsCaseInsensitively(): void
    {
        $classNode = new ClassNode(
            className:        'App\\Contracts\\FooInterface',
            file:             '/FooInterface.php',
            line:             1,
            layer:            'Contracts',
            extends:          null,
            isAbstract:       false,
            isFinal:          false,
            isInterface:      true,
            isReadonly:       false,
            interfaceExtends: ['App\\Contracts\\baseinterface'],
            parentInterfaces: ['App\\Contracts\\rootinterface'],
        );

        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\BaseInterface'));
        $this->assertTrue($classNode->implementsInterface('\\App\\Contracts\\BaseInterface'));
        $this->assertTrue($classNode->implementsInterface('App\\Contracts\\RootInterface'));
        $this->assertFalse($classNode->implementsInterface('App\\Contracts\\OtherInterface'));
    }

    public function testSetRecursiveParents(): void
    {
        $classNode = new ClassNode(
            className:   'App\\Domain\\OrderService',
            file:        '/src/OrderService.php',
            line:        5,
            layer:       'Domain',
            extends:     null,
            isAbstract:  false,
            isFinal:     false,
            isInterface: false,
            isReadonly:  false,
        );

        $classNode->setRecursiveParents(
            ['App\\Support\\BaseOrderService'],
            ['App\\Contracts\\OrderService'],
        );

        $this->assertSame(['App\\Support\\BaseOrderService'], $classNode->parentClasses);
        $this->assertSame(['App\\Contracts\\OrderService'], $classNode->parentInterfaces);
    }

    public function testSetExtendedTogglesIsExtendedFlag(): void
    {
        $classNode = new ClassNode(
            className:   'App\\Domain\\OrderService',
            file:        '/src/OrderService.php',
            line:        5,
            layer:       'Domain',
            extends:     null,
            isAbstract:  false,
            isFinal:     false,
            isInterface: false,
            isReadonly:  false,
        );

        $this->assertFalse($classNode->isExtended);

        $classNode->setExtended(true);
        $this->assertTrue($classNode->isExtended);

        $classNode->setExtended(false);
        $this->assertFalse($classNode->isExtended);
    }

    public function testSetImplementedTogglesIsImplementedFlag(): void
    {
        $classNode = new ClassNode(
            className:   'App\\Domain\\OrderRepositoryInterface',
            file:        '/src/OrderRepositoryInterface.php',
            line:        5,
            layer:       'Domain',
            extends:     null,
            isAbstract:  false,
            isFinal:     false,
            isInterface: true,
            isReadonly:  false,
        );

        $this->assertFalse($classNode->isImplemented);

        $classNode->setImplemented(true);
        $this->assertTrue($classNode->isImplemented);

        $classNode->setImplemented(false);
        $this->assertFalse($classNode->isImplemented);
    }

    public function testSetReferencedTogglesIsReferencedFlag(): void
    {
        $classNode = new ClassNode(
            className:   'App\\Domain\\TimestampableTrait',
            file:        '/src/TimestampableTrait.php',
            line:        5,
            layer:       'Domain',
            extends:     null,
            isAbstract:  false,
            isFinal:     false,
            isInterface: false,
            isReadonly:  false,
            isTrait:     true,
        );

        $this->assertFalse($classNode->isReferenced);

        $classNode->setReferenced(true);
        $this->assertTrue($classNode->isReferenced);

        $classNode->setReferenced(false);
        $this->assertFalse($classNode->isReferenced);
    }

    public function testSetInstantiatedTogglesIsInstantiatedFlag(): void
    {
        $classNode = new ClassNode(
            className:   'App\\Domain\\BaseRepository',
            file:        '/src/BaseRepository.php',
            line:        5,
            layer:       'Domain',
            extends:     null,
            isAbstract:  false,
            isFinal:     false,
            isInterface: false,
            isReadonly:  false,
        );

        $this->assertFalse($classNode->isInstantiated);

        $classNode->setInstantiated(true);
        $this->assertTrue($classNode->isInstantiated);

        $classNode->setInstantiated(false);
        $this->assertFalse($classNode->isInstantiated);
    }

    public function testDependsOnMatchesExistingClassesExactly(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\OrderService',
            file:         '/src/OrderService.php',
            line:         5,
            layer:        'Domain',
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
            dependencies: [DateTimeImmutable::class],
        );

        $this->assertTrue($classNode->dependsOn(DateTimeImmutable::class));
        $this->assertFalse($classNode->dependsOn(DateTime::class));
    }

    public function testDependsOnMatchesCaseInsensitivelyOnlyWhenRequested(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\OrderService',
            file:         '/src/OrderService.php',
            line:         5,
            layer:        'Domain',
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
            dependencies: [DateTimeImmutable::class],
        );

        $this->assertFalse($classNode->dependsOn('datetimeimmutable'));
        $this->assertTrue($classNode->dependsOn('datetimeimmutable', isCaseSensitive: false));
        $this->assertTrue($classNode->dependsOn('\\' . DateTimeImmutable::class));
        $this->assertFalse($classNode->dependsOn('datetime', isCaseSensitive: false));
    }

    public function testUsesClassMatchesCaseInsensitively(): void
    {
        $classNode = new ClassNode(
            className:            'App\\Domain\\OrderService',
            file:                 '/src/OrderService.php',
            line:                 5,
            layer:                'Domain',
            extends:              null,
            isAbstract:           false,
            isFinal:              false,
            isInterface:          false,
            isReadonly:           false,
            dependencies:         [DateTimeImmutable::class, 'Vendor\\helper'],
            nonClassDependencies: ['Vendor\\helper'],
        );

        $this->assertTrue($classNode->usesClass('datetimeimmutable'));
        $this->assertTrue($classNode->usesClass('DATETIMEIMMUTABLE'));
        $this->assertTrue($classNode->usesClass('\\' . DateTimeImmutable::class));
        $this->assertFalse($classNode->usesClass('VENDOR\\HELPER'));
        $this->assertFalse($classNode->usesClass('\\Vendor\\helper'));
    }

    public function testUsesClassIgnoresDependencyOnlyUsedAsFunctionOrConstant(): void
    {
        $classNode = new ClassNode(
            className:            'App\\Domain\\OrderService',
            file:                 '/src/OrderService.php',
            line:                 5,
            layer:                'Domain',
            extends:              null,
            isAbstract:           false,
            isFinal:              false,
            isInterface:          false,
            isReadonly:           false,
            dependencies:         [DateTimeImmutable::class, 'Vendor\\helper'],
            nonClassDependencies: ['Vendor\\helper'],
        );

        $this->assertTrue($classNode->usesClass(DateTimeImmutable::class));
        $this->assertFalse($classNode->usesClass('Vendor\\helper'));
        $this->assertFalse($classNode->usesClass(DateTime::class));
        $this->assertTrue($classNode->dependsOn('Vendor\\helper'));
    }

    public function testUsesConstantMatchesNamespaceCaseInsensitivelyAndNameCaseSensitively(): void
    {
        $classNode = new ClassNode(
            className:       'App\\Domain\\OrderService',
            file:            '/src/OrderService.php',
            line:            5,
            layer:           'Domain',
            extends:         null,
            isAbstract:      false,
            isFinal:         false,
            isInterface:     false,
            isReadonly:      false,
            dependencies:    ['STDOUT'],
            constantFetches: ['STDIN', 'Vendor\\Config\\DEBUG'],
        );

        $this->assertTrue($classNode->usesConstant('STDIN'));
        $this->assertTrue($classNode->usesConstant('\\STDIN'));
        $this->assertTrue($classNode->usesConstant('\\Vendor\\Config\\DEBUG'));
        $this->assertFalse($classNode->usesConstant('stdin'));
        $this->assertTrue($classNode->usesConstant('vendor\\config\\DEBUG'));
        $this->assertFalse($classNode->usesConstant('Vendor\\Config\\debug'));
        $this->assertFalse($classNode->usesConstant('Vendor\\DEBUG'));
        $this->assertFalse($classNode->usesConstant('DEBUG'));
        // a dependency of that name is a class-like or function, not a fetch
        $this->assertFalse($classNode->usesConstant('STDOUT'));
    }

    public function testDependsOnDoesNotMatchNamespacePrefix(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\OrderService',
            file:         '/src/OrderService.php',
            line:         5,
            layer:        'Domain',
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
            dependencies: [self::class . '\\NestedDependency'],
        );

        $this->assertFalse($classNode->dependsOn(self::class));
        $this->assertTrue($classNode->dependsOnNamespace(self::class));
    }

    public function testDependsOnNamespaceMatchesPrefix(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\OrderService',
            file:         '/src/OrderService.php',
            line:         5,
            layer:        'Domain',
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
            dependencies: ['App\\Bar\\SomeService'],
        );

        $this->assertTrue($classNode->dependsOnNamespace('App\\Bar'));
        $this->assertTrue($classNode->dependsOnNamespace('\\App\\Bar'));
        $this->assertTrue($classNode->dependsOnNamespace('\\App\\Bar\\'));
        $this->assertFalse($classNode->dependsOnNamespace('App\\Baz'));
    }

    public function testDependsOnNamespaceAcceptsTrailingBackslash(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\OrderService',
            file:         '/src/OrderService.php',
            line:         5,
            layer:        'Domain',
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
            dependencies: ['App\\Foo\\SomeService'],
        );

        // both class and namespace App\Foo exists
        $this->assertTrue($classNode->dependsOnNamespace('App\\Foo\\'));
        $this->assertTrue($classNode->dependsOnNamespace(Foo::class));

        // since class exists, dependsOn returns false since dependencies are ['App\\Foo\\SomeService']
        $this->assertFalse($classNode->dependsOn(Foo::class));
    }

    public function testDependsOnNamespaceMatchesNamespaceBoundaries(): void
    {
        $classNode = new ClassNode(
            className:    'App\\Domain\\OrderService',
            file:         '/src/OrderService.php',
            line:         5,
            layer:        'Domain',
            extends:      null,
            isAbstract:   false,
            isFinal:      false,
            isInterface:  false,
            isReadonly:   false,
            dependencies: ['Vendor\\PackageExtra\\Service'],
        );

        $this->assertTrue($classNode->dependsOnNamespace('Vendor\\PackageExtra'));
        $this->assertFalse($classNode->dependsOnNamespace('Vendor\\Package'));
    }

    public function testConstructorParamCountReturnsConstructorParamsOrZero(): void
    {
        $withConstructor = new ClassNode(
            className: 'App\\Domain\\Order',
            file: '/src/Order.php',
            line: 1,
            layer: 'Domain',
            extends: null,
            isAbstract: false,
            isFinal: true,
            isInterface: false,
            isReadonly: false,
            methods: [
                new MethodNode('__construct', 'public', false, false, 2, 1, 3),
            ],
        );

        $withoutConstructor = new ClassNode(
            className: 'App\\Domain\\Order',
            file: '/src/Order.php',
            line: 1,
            layer: 'Domain',
            extends: null,
            isAbstract: false,
            isFinal: true,
            isInterface: false,
            isReadonly: false,
        );

        $this->assertSame(2, $withConstructor->constructorParamCount());
        $this->assertSame(0, $withoutConstructor->constructorParamCount());
    }

    public function testConstructorParamCountMatchesConstructorCaseInsensitively(): void
    {
        $classNode = new ClassNode(
            className: 'App\\Domain\\Order',
            file: '/src/Order.php',
            line: 1,
            layer: 'Domain',
            extends: null,
            isAbstract: false,
            isFinal: true,
            isInterface: false,
            isReadonly: false,
            methods: [
                new MethodNode('__CONSTRUCT', 'public', false, false, 3, 1, 3),
            ],
        );

        $this->assertSame(3, $classNode->constructorParamCount());
    }

    public function testSetLayersReplacesThePrimaryLayerAndAllLayers(): void
    {
        $classNode = new ClassNode(
            className:   'App\\Billing\\Invoice',
            file:        '/src/Billing/Invoice.php',
            line:        7,
            layer:       'Billing',
            extends:     'App\\Model',
            isAbstract:  false,
            isFinal:     true,
            isInterface: false,
            isReadonly:  false,
            layers:      ['Source', 'Billing'],
        );

        $classNode->setLayers('Model', ['Model', 'Source', 'Billing']);

        $this->assertSame('Model', $classNode->layer);
        $this->assertSame(['Model', 'Source', 'Billing'], $classNode->layers);
        $this->assertTrue($classNode->isInLayer('Model'));
        $this->assertTrue($classNode->isInLayer('Billing'));
    }

    public function testLayerNamedZeroIsKeptAsTheOnlyLayer(): void
    {
        $classNode = new ClassNode('App\\Foo\\Bar', '/src/Bar.php', 1, '0', null, false, true, false, false);

        $this->assertSame(['0'], $classNode->layers);
        $this->assertTrue($classNode->isInLayer('0'));
    }
}
