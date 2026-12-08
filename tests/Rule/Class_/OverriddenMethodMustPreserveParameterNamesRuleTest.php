<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Rule\Rules\Class_\OverriddenMethodMustPreserveParameterNamesRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;
use function count;

#[CoversClass(OverriddenMethodMustPreserveParameterNamesRule::class)]
final class OverriddenMethodMustPreserveParameterNamesRuleTest extends TestCase
{
    private const CONTRACT = 'App\Repository\RepositoryInterface';

    private const BASE = 'App\Repository\BaseRepository';

    public function testAppliesOnlyToClassLikesInLayerWithMethodsAndParents(): void
    {
        $rule    = new OverriddenMethodMustPreserveParameterNamesRule('Source');
        $methods = [$this->method('find', ['id'])];

        $this->assertTrue($rule->appliesTo($this->node(methods: $methods, parentInterfaces: [self::CONTRACT])));
        $this->assertTrue($rule->appliesTo($this->node(methods: $methods, parentClasses: [self::BASE])));
        $this->assertFalse($rule->appliesTo($this->node(methods: $methods)));
        $this->assertFalse($rule->appliesTo($this->node(methods: [], parentInterfaces: [self::CONTRACT])));
        $this->assertFalse(
            $rule->appliesTo($this->node(methods: $methods, parentInterfaces: [self::CONTRACT], layer: 'Other'))
        );
    }

    public function testPassesWhenParameterNamesMatch(): void
    {
        $this->assertSame([], $this->messages(
            $this->node(methods: [$this->method('find', ['id', 'type'])], parentInterfaces: [self::CONTRACT]),
            [$this->node(self::CONTRACT, [$this->method('find', ['id', 'type'])], isInterface: true)],
        ));
    }

    public function testViolatesWhenInterfaceImplementationRenamesParameter(): void
    {
        $rule = new OverriddenMethodMustPreserveParameterNamesRule('Source');
        $rule->injectClassNodeMap([
            self::CONTRACT => $this->node(self::CONTRACT, [$this->method('find', ['id'])], isInterface: true),
        ]);
        $classNode = $this->node(
            methods: [$this->method('save', ['user'], line: 9), $this->method('find', ['userId'], line: 14)],
            parentInterfaces: [self::CONTRACT],
        );

        $violations = $rule->evaluateAll($classNode);

        $this->assertCount(1, $violations);
        $this->assertSame(
            'Method [App\Repository\UserRepository::find()] must preserve parameter name [$id] from '
            . '[App\Repository\RepositoryInterface::find()], but declares [$userId]',
            $violations[0]->message
        );
        $this->assertSame(14, $violations[0]->line);
        $this->assertSame('/fake/UserRepository.php', $violations[0]->file);
        $this->assertSame('App\Repository\UserRepository', $violations[0]->className);
        $this->assertSame('find', $violations[0]->methodName);
        $this->assertSame('Source', $violations[0]->layer);
        $this->assertEquals($violations[0], $rule->evaluate($classNode));
    }

    public function testEvaluateReturnsNullWithoutViolation(): void
    {
        $rule = new OverriddenMethodMustPreserveParameterNamesRule('Source');

        $this->assertNotInstanceOf(
            RuleViolation::class,
            $rule->evaluate($this->node(methods: [$this->method('find', ['id'])], parentInterfaces: [self::CONTRACT]))
        );
    }

    public function testParameterNamesAreCaseSensitive(): void
    {
        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$userId] from '
                . '[App\Repository\RepositoryInterface::find()], but declares [$userid]',
            ],
            $this->messages(
                $this->node(methods: [$this->method('find', ['userid'])], parentInterfaces: [self::CONTRACT]),
                [$this->node(self::CONTRACT, [$this->method('find', ['userId'])], isInterface: true)],
            )
        );
    }

    public function testMethodNamesAreCaseInsensitive(): void
    {
        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::FIND()] must preserve parameter name [$id] from '
                . '[App\Repository\RepositoryInterface::find()], but declares [$userId]',
            ],
            $this->messages(
                $this->node(methods: [$this->method('FIND', ['userId'])], parentInterfaces: [self::CONTRACT]),
                [$this->node(self::CONTRACT, [$this->method('find', ['id'])], isInterface: true)],
            )
        );
    }

    public function testReportsEveryRenamedParameter(): void
    {
        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$id] from '
                . '[App\Repository\RepositoryInterface::find()], but declares [$userId]',
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$lock] from '
                . '[App\Repository\RepositoryInterface::find()], but declares [$forUpdate]',
            ],
            $this->messages(
                $this->node(
                    methods: [$this->method('find', ['userId', 'type', 'forUpdate'])],
                    parentInterfaces: [self::CONTRACT],
                ),
                [$this->node(self::CONTRACT, [$this->method('find', ['id', 'type', 'lock'])], isInterface: true)],
            )
        );
    }

    public function testChecksAbstractConcreteProtectedAndStaticParentMethods(): void
    {
        $base = $this->node(self::BASE, [
            $this->method('find', ['id']),
            $this->method('guard', ['subject'], 'protected'),
            $this->method('create', ['row'], isStatic: true),
        ], isAbstract: true);

        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$id] from '
                . '[App\Repository\BaseRepository::find()], but declares [$userId]',
                'Method [App\Repository\UserRepository::guard()] must preserve parameter name [$subject] from '
                . '[App\Repository\BaseRepository::guard()], but declares [$user]',
                'Method [App\Repository\UserRepository::create()] must preserve parameter name [$row] from '
                . '[App\Repository\BaseRepository::create()], but declares [$data]',
            ],
            $this->messages(
                $this->node(
                    methods: [
                        $this->method('find', ['userId']),
                        $this->method('guard', ['user'], 'protected'),
                        $this->method('create', ['data'], isStatic: true),
                    ],
                    parentClasses: [self::BASE],
                ),
                [$base],
            )
        );
    }

    public function testChecksTransitiveParentsAndFindsThemInAnotherCase(): void
    {
        // The analyser lists direct and transitive parents on the node
        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$id] from '
                . '[App\Repository\RootRepository::find()], but declares [$userId]',
                'Method [App\Repository\UserRepository::save()] must preserve parameter name [$entity] from '
                . '[App\Repository\WriterInterface::save()], but declares [$user]',
            ],
            $this->messages(
                $this->node(
                    methods: [$this->method('find', ['userId']), $this->method('save', ['user'])],
                    parentClasses: [self::BASE, 'app\repository\rootrepository'],
                    parentInterfaces: [self::CONTRACT, 'App\Repository\WriterInterface'],
                ),
                [
                    $this->node(self::BASE, []),
                    $this->node('App\Repository\RootRepository', [$this->method('find', ['id'])]),
                    $this->node(self::CONTRACT, [], isInterface: true),
                    $this->node(
                        'App\Repository\WriterInterface',
                        [$this->method('save', ['entity'])],
                        isInterface: true,
                    ),
                ],
            )
        );
    }

    public function testChecksInterfaceRedeclaringParentInterfaceMethod(): void
    {
        $this->assertSame(
            [
                'Method [App\Repository\UserRepositoryInterface::find()] must preserve parameter name [$id] from '
                . '[App\Repository\RepositoryInterface::find()], but declares [$userId]',
            ],
            $this->messages(
                $this->node(
                    'App\Repository\UserRepositoryInterface',
                    [$this->method('find', ['userId'])],
                    parentInterfaces: [self::CONTRACT],
                    isInterface: true,
                ),
                [$this->node(self::CONTRACT, [$this->method('find', ['id'])], isInterface: true)],
            )
        );
    }

    public function testChecksEnumImplementingInterface(): void
    {
        $this->assertSame(
            [
                'Method [App\Status::label()] must preserve parameter name [$locale] from '
                . '[App\HasLabel::label()], but declares [$language]',
            ],
            $this->messages(
                $this->node(
                    'App\Status',
                    [$this->method('label', ['language'])],
                    parentInterfaces: ['App\HasLabel'],
                    isEnum: true,
                ),
                [$this->node('App\HasLabel', [$this->method('label', ['locale'])], isInterface: true)],
            )
        );
    }

    public function testReportsOnceWhenSeveralContractsExpectTheSameName(): void
    {
        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$id] from '
                . '[App\Repository\BaseRepository::find()], but declares [$userId]',
            ],
            $this->messages(
                $this->node(
                    methods: [$this->method('find', ['userId'])],
                    parentClasses: [self::BASE],
                    parentInterfaces: [self::CONTRACT, 'App\Repository\FinderInterface'],
                ),
                [
                    $this->node(self::BASE, [$this->method('find', ['id'])], isAbstract: true),
                    $this->node(self::CONTRACT, [$this->method('find', ['id'])], isInterface: true),
                    $this->node('App\Repository\FinderInterface', [$this->method('find', ['id'])], isInterface: true),
                ],
            )
        );
    }

    public function testChecksEveryContractAndReportsTheOneThatConflicts(): void
    {
        $contracts = [
            $this->node(self::CONTRACT, [$this->method('find', ['id'])], isInterface: true),
            $this->node('App\Repository\FinderInterface', [$this->method('find', ['key'])], isInterface: true),
        ];
        $parents   = [self::CONTRACT, 'App\Repository\FinderInterface'];

        // Following one contract breaks the other: it is reported, not silently dropped
        $this->assertSame(
            [
                'Method [App\Repository\UserRepository::find()] must preserve parameter name [$key] from '
                . '[App\Repository\FinderInterface::find()], but declares [$id]',
            ],
            $this->messages(
                $this->node(methods: [$this->method('find', ['id'])], parentInterfaces: $parents),
                $contracts,
            )
        );
        $this->assertCount(2, $this->messages(
            $this->node(methods: [$this->method('find', ['userId'])], parentInterfaces: $parents),
            $contracts,
        ));
    }

    public function testAllowsAdditionalOptionalParametersAndMethodsWithoutParameters(): void
    {
        $this->assertSame([], $this->messages(
            $this->node(
                methods: [$this->method('find', ['id', 'lock']), $this->method('all', []), $this->method('own', ['x'])],
                parentInterfaces: [self::CONTRACT],
            ),
            [$this->node(self::CONTRACT, [$this->method('find', ['id']), $this->method('all', [])], isInterface: true)],
        ));
    }

    public function testDoesNotCompareFromTheFirstVariadicParameterOn(): void
    {
        // A variadic parameter is left out of the collected names on both sides:
        // find($id, ...$rest), all(...$items) and push($first, $second)
        $contract = $this->node(self::CONTRACT, [
            $this->method('find', ['id']),
            $this->method('all', []),
            $this->method('push', ['first', 'second']),
        ], isInterface: true);

        // find($id, $lock = false, ...$more), all($first = null, ...$others) and push(...$values)
        $this->assertSame([], $this->messages(
            $this->node(
                methods: [
                    $this->method('find', ['id', 'lock']),
                    $this->method('all', ['first']),
                    $this->method('push', []),
                ],
                parentInterfaces: [self::CONTRACT],
            ),
            [$contract],
        ));
        // The parameters before the variadic one are still compared: find($userId, ...$rest)
        $this->assertCount(1, $this->messages(
            $this->node(methods: [$this->method('find', ['userId'])], parentInterfaces: [self::CONTRACT]),
            [$contract],
        ));
    }

    public function testExcludesPrivateParentMethodsAndConstructors(): void
    {
        $this->assertSame([], $this->messages(
            $this->node(
                methods: [$this->method('__construct', ['pdo']), $this->method('normalise', ['row'])],
                parentClasses: [self::BASE],
            ),
            [
                $this->node(self::BASE, [
                    $this->method('__construct', ['connection']),
                    $this->method('normalise', ['data'], 'private'),
                ]),
            ],
        ));
    }

    public function testIgnoresUnresolvedParents(): void
    {
        $this->assertSame([], $this->messages(
            $this->node(
                methods: [$this->method('count', ['mode'])],
                parentClasses: ['Vendor\External\Base'],
                parentInterfaces: ['Countable'],
            ),
            [],
        ));
    }

    public function testDoesNotCompareTraitMethodsOrImplementationsInheritedUnchanged(): void
    {
        // Documented limits: find($userId) comes from a trait or from the parent
        // class, so the class under evaluation declares no find() of its own.
        $this->assertSame([], $this->messages(
            $this->node(
                methods: [$this->method('save', ['entity'])],
                parentClasses: [self::BASE],
                parentInterfaces: [self::CONTRACT],
            ),
            [
                $this->node(self::BASE, [$this->method('find', ['userId'])]),
                $this->node(self::CONTRACT, [$this->method('find', ['id'])], isInterface: true),
            ],
        ));
    }

    /**
     * @param list<ClassNode> $scanned
     * @return list<string>
     */
    private function messages(ClassNode $classNode, array $scanned): array
    {
        $rule         = new OverriddenMethodMustPreserveParameterNamesRule('Source');
        $classNodeMap = [];

        foreach ($scanned as $scannedNode) {
            $classNodeMap[$scannedNode->className] = $scannedNode;
        }

        $rule->injectClassNodeMap($classNodeMap);

        $violations = $rule->evaluateAll($classNode);

        $this->assertSame(count($violations) > 0, $rule->evaluate($classNode) instanceof RuleViolation);

        return array_map(static fn (RuleViolation $ruleViolation): string => $ruleViolation->message, $violations);
    }

    /** @param list<string> $overridableParameterNames */
    private function method(
        string $name,
        array $overridableParameterNames,
        string $visibility = 'public',
        bool $isStatic = false,
        int $line = 10,
    ): MethodNode {
        return new MethodNode(
            name:                  $name,
            visibility:            $visibility,
            hasReturnType:         true,
            isStatic:              $isStatic,
            paramCount:            count($overridableParameterNames),
            cyclomaticComplexity:  1,
            lineCount:             3,
            hasExplicitVisibility: true,
            line:                  $line,
            overridableParameterNames: $overridableParameterNames,
        );
    }

    /**
     * @param list<MethodNode> $methods
     * @param list<string>     $parentClasses
     * @param list<string>     $parentInterfaces
     */
    private function node(
        string $className = 'App\Repository\UserRepository',
        array $methods = [],
        array $parentClasses = [],
        array $parentInterfaces = [],
        string $layer = 'Source',
        bool $isInterface = false,
        bool $isAbstract = false,
        bool $isEnum = false,
    ): ClassNode {
        return new ClassNode(
            className:        $className,
            file:             '/fake/UserRepository.php',
            line:             5,
            layer:            $layer,
            extends:          $parentClasses[0] ?? null,
            isAbstract:       $isAbstract,
            isFinal:          false,
            isInterface:      $isInterface,
            isReadonly:       false,
            methods:          $methods,
            isEnum:           $isEnum,
            parentClasses:    $parentClasses,
            parentInterfaces: $parentInterfaces,
        );
    }
}
