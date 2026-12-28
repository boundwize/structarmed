<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Fixer\PhpParser\Function_;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Namespace_ as NamespaceMagicConst;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

use function count;
use function ltrim;
use function spl_object_id;
use function strcasecmp;

/**
 * Removes a function declaration, and the `if (! function_exists('...'))`
 * guard naming a removed function when removing it leaves that guard with an
 * empty block and no `else` or `elseif`. The check may also run through an
 * immediately invoked `function_exists(?)` or `function_exists(...)`, or
 * through a pipe into one.
 */
final class RemoveFunctionVisitor extends NodeVisitorAbstract
{
    /**
     * The `if` statements holding the function to remove among their own
     * statements, by object id: an `if` that was empty before is no guard
     * emptied by the removal.
     *
     * @var array<int, true>
     */
    private array $declaringIfIds = [];

    /** The namespace being traversed, as `__NAMESPACE__` evaluates to: empty in the global namespace */
    private string $currentNamespace = '';

    public function __construct(
        private readonly string $functionName,
    ) {
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Namespace_) {
            $this->currentNamespace = (string) $node->name;
        }

        if ($node instanceof If_) {
            foreach ($node->stmts as $stmt) {
                if ($this->isFunctionToRemove($stmt)) {
                    $this->declaringIfIds[spl_object_id($node)] = true;
                }
            }
        }

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        if ($node instanceof If_) {
            return $this->isEmptiedFunctionExistsGuard($node) ? NodeVisitor::REMOVE_NODE : null;
        }

        return $this->isFunctionToRemove($node) ? NodeVisitor::REMOVE_NODE : null;
    }

    private function isFunctionToRemove(Node $node): bool
    {
        return $node instanceof Function_
            && isset($node->namespacedName)
            && $node->namespacedName->toString() === $this->functionName;
    }

    private function isEmptiedFunctionExistsGuard(If_ $if): bool
    {
        if ($if->stmts !== [] || $if->elseifs !== [] || $if->else instanceof Node) {
            return false;
        }

        if (! isset($this->declaringIfIds[spl_object_id($if)])) {
            return false;
        }

        if (! $if->cond instanceof BooleanNot) {
            return false;
        }

        $guardedFunctionName = $this->guardedFunctionName($this->checkedExpr($if->cond->expr));

        return $guardedFunctionName !== null && strcasecmp($guardedFunctionName, $this->functionName) === 0;
    }

    /**
     * The expression a guard condition hands to the native `function_exists()`:
     * the argument of a direct call, of an immediately invoked partial
     * application or first-class callable, or the left side of a pipe into
     * one. Null when the condition runs no such check, as a partial
     * application that is never invoked only creates a closure.
     */
    private function checkedExpr(Expr $expr): ?Expr
    {
        if ($expr instanceof Pipe) {
            return $this->isFunctionExistsPlaceholder($expr->right) ? $expr->left : null;
        }

        if (! $expr instanceof FuncCall) {
            return null;
        }

        if (! $this->isFunctionExistsPlaceholder($expr->name) && ! $this->isFunctionExists($expr->name)) {
            return null;
        }

        if ($expr->isPartialFunctionApplication() || count($expr->getRawArgs()) !== 1) {
            return null;
        }

        return $expr->getArg('function', 0)?->value;
    }

    /**
     * Whether the node is `function_exists(?)` or `function_exists(...)`: a
     * closure taking the function name as its only argument.
     */
    private function isFunctionExistsPlaceholder(Node $node): bool
    {
        return $node instanceof FuncCall
            && $this->isFunctionExists($node->name, allowNamespaceFallback: false)
            && $node->isPartialFunctionApplication()
            && count($node->getRawArgs()) === 1;
    }

    /**
     * Whether the name is the native `function_exists`, going by the name the
     * NameResolver resolved, when it ran: an imported alias of it counts, a
     * namespaced function or another function imported under its name does not.
     *
     * An unqualified name without an import, inside a namespace, falls back
     * to the native function only when the namespace declares none of that
     * name, which is not known here. The usual direct call relies on that
     * fallback; an invoked or piped placeholder does not, as the collector
     * keeps the name it probes referenced in that case.
     */
    private function isFunctionExists(Node $name, bool $allowNamespaceFallback = true): bool
    {
        if (! $name instanceof Name) {
            return false;
        }

        $resolvedName = $name->getAttribute('resolvedName');

        if ($resolvedName instanceof Name) {
            return $resolvedName->toLowerString() === 'function_exists';
        }

        if (! $allowNamespaceFallback && ! $name->isFullyQualified() && $this->currentNamespace !== '') {
            return false;
        }

        return $name->toLowerString() === 'function_exists';
    }

    /**
     * The function a guard argument names: a string literal, or
     * `__NAMESPACE__ . '\name'`, which spells a function of the namespace
     * being traversed. Null for any other expression.
     */
    private function guardedFunctionName(?Expr $expr): ?string
    {
        if ($expr instanceof Concat && $expr->left instanceof NamespaceMagicConst && $expr->right instanceof String_) {
            return ltrim($this->currentNamespace . $expr->right->value, '\\');
        }

        return $expr instanceof String_ ? ltrim($expr->value, '\\') : null;
    }
}
