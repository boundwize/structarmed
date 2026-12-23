<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cli;

use Boundwize\StructArmed\Config\ConfigLoader;
use Boundwize\StructArmed\Report\ErrorLine;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RuntimeException;

use function array_filter;
use function basename;
use function count;
use function dirname;
use function end;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function is_file;
use function is_string;
use function realpath;
use function sprintf;
use function strcasecmp;
use function strspn;
use function strtolower;
use function strtoupper;
use function substr;
use function substr_replace;

use const T_WHITESPACE;

final class AppendCommand
{
    private const PRESET_NAMESPACE = 'Boundwize\\StructArmed\\Preset\\';

    // The command only reads and writes this name as config source, so the Cli layer
    // stays independent of the Preset layer.
    private const PRESET_CLASS = self::PRESET_NAMESPACE . 'Preset';

    /**
     * @param list<string> $arguments
     */
    public function run(array $arguments, string $basePath): int
    {
        $options = [];
        $counter = count($arguments);

        for ($i = 0; $i < $counter; $i++) {
            $argument       = $arguments[$i];
            $optionAndValue = explode('=', $argument, 2);
            $option         = $optionAndValue[0];

            if ($option === '--preset' || $option === '--config') {
                $options[$option] = $optionAndValue[1] ?? $arguments[++$i] ?? '';
                continue;
            }

            echo ErrorLine::render(
                message: sprintf("Unknown option: %s", $argument),
                printHelp: true,
                newLine: true,
            );

            return 1;
        }

        $preset = strtolower($options['--preset'] ?? '');

        if ($preset !== 'all' && ! in_array($preset, PresetName::ALL, true)) {
            echo ErrorLine::render(
                message: sprintf("Invalid preset: %s", $preset),
                printHelp: true,
                newLine: true,
            );

            return 1;
        }

        try {
            $configFile = $options['--config'] ?? ConfigLoader::discover($basePath);
        } catch (RuntimeException $runtimeException) {
            echo ErrorLine::render(
                message: $runtimeException->getMessage(),
                newLine: true,
            );

            return 1;
        }

        if (! is_file($configFile)) {
            echo ErrorLine::render(
                message: sprintf("StructArmed config file not found at [%s].", $configFile),
                newLine: true,
            );

            return 1;
        }

        $content      = (string) file_get_contents($configFile);
        $parser       = (new ParserFactory())->createForNewestSupportedVersion();
        $nameResolver = new NameResolver();

        // Resolved names let an aliased or a fully qualified Preset reference match as well.
        try {
            $stmts = (new NodeTraverser($nameResolver))->traverse($parser->parse($content) ?? []);
        } catch (Error $error) {
            echo ErrorLine::render(
                message: sprintf("could not parse %s: %s.", basename($configFile), $error->getMessage()),
                newLine: true,
            );

            return 1;
        }

        $shortName = $nameResolver->getNameContext()->getShortName(self::PRESET_CLASS, Use_::TYPE_NORMAL);
        $class     = $shortName->isUnqualified() ? $shortName->toString() : '\\' . self::PRESET_CLASS;
        $applied   = $this->appliedPresets($stmts, (string) realpath($configFile));
        $appended  = [];

        foreach ($preset === 'all' ? PresetName::ALL : [$preset] as $name) {
            // Applying the same preset twice is not a supported configuration.
            if (isset($applied[$name])) {
                continue;
            }

            $appended[] = sprintf('%s::%s()', $class, strtoupper($name));
        }

        if ($appended === []) {
            echo sprintf("%s already has the %s preset.\n", basename($configFile), $preset);

            return 0;
        }

        try {
            [$node, $variable] = $this->appendTarget($stmts);
        } catch (RuntimeException $runtimeException) {
            echo ErrorLine::render(
                message: sprintf("%s in %s.", $runtimeException->getMessage(), basename($configFile)),
                newLine: true,
            );

            return 1;
        }

        // The new code goes after the last token before the `;` of the statement or the `}` of the
        // closure, so a trailing comment keeps its line, and inserting into the source keeps the
        // rest of the file byte-for-byte. The body of an arrow function ends with its own last token.
        $tokens = $parser->getTokens();
        $index  = $node->getEndTokenPos() + ($node instanceof Stmt || $node instanceof Closure ? 0 : 1);

        do {
            $index--;
        } while ($tokens[$index]->id === T_WHITESPACE);

        $line   = explode("\n", $content)[$node->getStartLine() - 1] ?? '';
        $indent = substr($line, 0, strspn($line, " \t")) . '    ';
        $calls  = [];
        $expr   = $node instanceof Return_ ? $node->expr : null;
        $wrap   = null;

        foreach ($appended as $call) {
            $calls[] = sprintf('->withPreset(%s)', $call);
        }

        // A chain added to a conditional belongs to its last branch only, so parentheses make the
        // conditional the receiver, unless it has them already.
        if ($expr instanceof Ternary || $expr instanceof Coalesce) {
            $indent .= '    ';
            $next    = $expr->getEndTokenPos();

            do {
                $next++;
            } while ($tokens[$next]->isIgnorable());

            if ($tokens[$next]->text !== ')') {
                $wrap = [$tokens[$expr->getStartTokenPos()]->pos, $tokens[$expr->getEndTokenPos()]->getEndPos()];
            }
        }

        // A statement continues its fluent chain one level deeper. A closure gets a statement of
        // its own, which later runs continue the same way.
        $code = $node instanceof Closure
            ? ($node->stmts === [] ? "\n" : "\n\n") . $indent . $variable . implode("\n    " . $indent, $calls) . ';'
            : "\n" . $indent . implode("\n" . $indent, $calls);

        $content = substr_replace($content, $code, $tokens[$index]->getEndPos(), 0);

        // from the end of the file to its start, as each insertion moves what follows it
        if ($wrap !== null) {
            $content = substr_replace(substr_replace($content, ')', $wrap[1], 0), '(', $wrap[0], 0);
        }

        file_put_contents($configFile, $content);

        echo sprintf("Appended %s to %s\n", implode(', ', $appended), basename($configFile));

        return 0;
    }

    /**
     * Preset factories passed to withPreset() or withPresets() in a config and in the files it
     * imports, keyed by lower-cased factory name.
     *
     * @param Node[]              $stmts     statements of $file, with class names resolved
     * @param array<string, true> $importing files being followed, as imports may be circular
     * @return array<string, true>
     */
    private function appliedPresets(array $stmts, string $file, array $importing = []): array
    {
        $nodeFinder       = new NodeFinder();
        $importing[$file] = true;
        $arguments        = [];
        $applied          = [];

        foreach ($nodeFinder->findInstanceOf($stmts, MethodCall::class) as $methodCall) {
            $method   = $methodCall->name instanceof Identifier ? $methodCall->name->toLowerString() : '';
            $argument = $methodCall->args[0] ?? null;

            if ($method === 'withpreset' || $method === 'withpresets') {
                $arguments = [...$arguments, ...$methodCall->args];
            }

            if ($method === 'import' && $argument instanceof Arg) {
                $applied += $this->importedPresets($argument->value, $file, $importing);
            }
        }

        // A variable can carry presets created anywhere in the config, which only running it
        // would tell, so every factory call of the file counts then.
        $scope = $nodeFinder->findFirstInstanceOf($arguments, Variable::class) instanceof Variable
            ? $stmts
            : $arguments;

        foreach ($nodeFinder->findInstanceOf($scope, StaticCall::class) as $staticCall) {
            if (
                $staticCall->class instanceof Name
                && $staticCall->name instanceof Identifier
                && strcasecmp($staticCall->class->toString(), self::PRESET_CLASS) === 0
                // Preset::ENUM(...) or Preset::ENUM(?) only names the factory, it does not create the preset
                && ! $staticCall->isPartialFunctionApplication()
            ) {
                $applied[$staticCall->name->toLowerString()] = true;
            }
        }

        return $applied;
    }

    /**
     * Presets of a file passed to import(), as far as its path is known without running the config.
     *
     * @param array<string, true> $importing
     * @return array<string, true>
     */
    private function importedPresets(Expr $path, string $file, array $importing): array
    {
        $constExprEvaluator = new ConstExprEvaluator(
            static fn (Expr $expr): string => $expr instanceof Dir
                ? dirname($file)
                : throw new ConstExprEvaluationException('Only known when the config runs.')
        );

        try {
            $value    = $constExprEvaluator->evaluateSilently($path);
            $imported = is_string($value) ? realpath($value) : false;

            if ($imported === false || isset($importing[$imported])) {
                return [];
            }

            $stmts = (new NodeTraverser(new NameResolver()))->traverse(
                (new ParserFactory())->createForNewestSupportedVersion()
                    ->parse((string) file_get_contents($imported)) ?? []
            );
        } catch (ConstExprEvaluationException | Error) {
            // a path or a file that cannot be read this way says nothing about its presets
            return [];
        }

        return $this->appliedPresets($stmts, $imported, $importing);
    }

    /**
     * Where the new calls go: the statement whose fluent chain configures the Architecture, which
     * is the returned one or the last one of a returned closure, the way files written for
     * Architecture::import() configure it. A closure that ends otherwise is the target itself,
     * along with the parameter that a statement added to it calls. An arrow function has its body
     * as the target, and a returned variable stands for the closure or arrow function assigned to it.
     *
     * @param Node[] $stmts
     * @return array{Stmt|Expr, string}
     */
    private function appendTarget(array $stmts): array
    {
        $return = null;

        foreach ($stmts as $stmt) {
            // a namespaced config keeps its statements inside the namespace node
            foreach ($stmt instanceof Namespace_ ? $stmt->stmts : [$stmt] as $candidate) {
                if ($candidate instanceof Return_ && $candidate->expr instanceof Expr) {
                    $return = $candidate;
                }
            }
        }

        if (! $return instanceof Return_ || ! $return->expr instanceof Expr) {
            throw new RuntimeException('could not find a statement to append to');
        }

        $expr = $return->expr;

        if ($expr instanceof Variable) {
            $nodeFinder = new NodeFinder();
            $values     = [];

            // a function, a closure or a method has variables of its own
            $scoped = $nodeFinder->findInstanceOf(
                $nodeFinder->findInstanceOf($stmts, FunctionLike::class),
                Assign::class
            );

            foreach ($nodeFinder->findInstanceOf($stmts, Assign::class) as $assign) {
                if (
                    $assign->var instanceof Variable
                    && $assign->var->name === $expr->name
                    && ! in_array($assign, $scoped, true)
                ) {
                    $values[] = $assign->expr;
                }
            }

            // Which of several values is returned is only known when the config runs.
            if (count($values) > 1 && array_filter($values, $this->isCallable(...)) !== []) {
                throw new RuntimeException('could not tell which value of the returned variable to append to');
            }

            $expr = count($values) === 1 ? $values[0] : $expr;
        }

        if (! $expr instanceof Closure && ! $expr instanceof ArrowFunction) {
            // a chain added to another kind of callable would call a method on the callable
            return $this->isCallable($expr)
                ? throw new RuntimeException('could not append to a callable other than a closure or an arrow function')
                : [$return, ''];
        }

        $variable = ($expr->params[0] ?? null)?->var;

        if (! $variable instanceof Variable || ! is_string($variable->name)) {
            throw new RuntimeException('could not find a statement to append to');
        }

        $stmts = $expr instanceof Closure ? $expr->stmts : [];
        $last  = $expr instanceof Closure ? end($stmts) : $expr->expr;

        if ($last instanceof Expression || $last instanceof Return_ || $last instanceof Expr) {
            $receiver = $last instanceof Expr ? $last : $last->expr;

            while ($receiver instanceof MethodCall) {
                $receiver = $receiver->var;
            }

            // only a chain on the parameter configures the Architecture
            if ($receiver instanceof Variable && $receiver->name === $variable->name) {
                return [$last, ''];
            }
        }

        // nothing added after a `return` or to another kind of arrow function body would run
        return $last instanceof Return_ || $last instanceof Expr
            ? throw new RuntimeException('could not find a statement to append to')
            : [$expr, '$' . $variable->name];
    }

    /**
     * Whether an expression is a callable for sure, which leaves out what only running the config
     * tells, like an invokable object.
     */
    private function isCallable(Expr $expr): bool
    {
        return $expr instanceof Closure
            || $expr instanceof ArrowFunction
            || $expr instanceof String_
            || $expr instanceof Array_
            || ($expr instanceof CallLike && $expr->isPartialFunctionApplication());
    }
}
