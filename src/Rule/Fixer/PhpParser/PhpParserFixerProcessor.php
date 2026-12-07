<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Fixer\PhpParser;

use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Rule\Fixer\JsonRecast\ArrayItemNode\RemoveAutoloadFilePathVisitor;
use Boundwize\StructArmed\Rule\Fixer\JsonRecast\JsonRecastFixerProcessor;
use Boundwize\StructArmed\Util\Path;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

use function array_keys;
use function basename;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function is_string;
use function json_encode;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_count;
use function unlink;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class PhpParserFixerProcessor
{
    /**
     * Whether the last successful process() call changed the number of lines
     * of its file, deleting it included. Only meaningful right after a call that
     * returned true: every call resets it first.
     */
    public static bool $lastFixChangedLineCount = false;

    /**
     * Every composer.json, by canonical path, the last process() call removed
     * its deleted file from, empty when it removed none. Reset by every call,
     * like $lastFixChangedLineCount.
     *
     * @var list<string>
     */
    public static array $lastFixChangedComposerFiles = [];

    /**
     * The project root, set by the caller that knows it. Its composer.json
     * may list a file that lives under a nested composer.json, so a deleted
     * file is dropped from both. No composer.json in between is touched.
     */
    public static ?string $projectBasePath = null;

    /**
     * Every composer.json, by canonical path, a process() call removed a deleted file from, each
     * with the removed files, relative to it, and the lists they were in, such
     * as "autoload-dev files". Never reset here: the caller that reports them
     * empties it.
     *
     * @var array<string, array<string, list<string>>>
     */
    public static array $autoloadChangedComposerFiles = [];

    /** @param NodeVisitor|non-empty-list<NodeVisitor> $nodeVisitors */
    public function process(string $file, NodeVisitor|array $nodeVisitors, bool $removeFileWhenEmpty = false): bool
    {
        self::$lastFixChangedLineCount     = false;
        self::$lastFixChangedComposerFiles = [];

        if (! is_file($file)) {
            return false;
        }

        if ($nodeVisitors instanceof NodeVisitor) {
            $nodeVisitors = [$nodeVisitors];
        }

        $code = (string) file_get_contents($file);

        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        try {
            $originalStatements = $parser->parse($code);
        } catch (Error) {
            return false;
        }

        if ($originalStatements === null || $originalStatements === []) {
            return false;
        }

        $tokens     = $parser->getTokens();
        $statements = (new NodeTraverser(new CloningVisitor()))->traverse($originalStatements);
        $statements = (new NodeTraverser(new NameResolver(options: ['replaceNodes' => false])))
            ->traverse($statements);

        // A visitor on its own hides nodes from no other visitor, so only
        // visitors that share the traversal are guarded.
        $isSharedTraversal = count($nodeVisitors) > 1;
        $traversalVisitors = [];

        foreach ($nodeVisitors as $nodeVisitor) {
            // A token edit lands in the output through the same tokens the
            // format-preserving printer copies unchanged code from.
            if ($nodeVisitor instanceof AbstractTokenAwareVisitor) {
                $nodeVisitor->setTokens($tokens);
            }

            $traversalVisitors[] = $isSharedTraversal ? new SharedTraversalVisitor($nodeVisitor) : $nodeVisitor;
        }

        // One traversal for every visitor, rather than one each.
        $statements = (new NodeTraverser(...$traversalVisitors))->traverse($statements);

        // A fix that removes the last declaration leaves only boilerplate
        // (declare/namespace/use); the whole file is dead weight at that point.
        if ($removeFileWhenEmpty && $this->hasOnlyDeclarations($statements)) {
            self::$lastFixChangedLineCount = unlink($file);

            if (self::$lastFixChangedLineCount) {
                $this->removeFromComposerAutoload($file);
            }

            return self::$lastFixChangedLineCount;
        }

        $prettyPrinter = new class extends Standard {
            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- PHP-Parser extension hook.
            protected function pScalar_Float(Float_ $node): string
            {
                $rawValue = $node->getAttribute('rawValue');

                if ($node->getAttribute('shouldPrintRawValue') === true && is_string($rawValue)) {
                    return $rawValue;
                }

                return parent::pScalar_Float($node);
            }

            /**
             * A namespace emptied by a fix is printed anew, and the printer
             * picks the `namespace N;` form unless told otherwise; next to
             * another bracketed namespace that is a compile error, so one
             * written with braces keeps them.
             */
            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- PHP-Parser extension hook.
            protected function pStmt_Namespace(Namespace_ $node): string
            {
                $this->canUseSemicolonNamespaces = $node->getAttribute('kind') !== Namespace_::KIND_BRACED;

                return parent::pStmt_Namespace($node);
            }
        };
        $fixedCode     = $prettyPrinter->printFormatPreserving($statements, $originalStatements, $tokens);

        if ($fixedCode === $code || file_put_contents($file, $fixedCode) === false) {
            return false;
        }

        // Both versions are already in memory, so no extra read is needed.
        self::$lastFixChangedLineCount = substr_count($code, "\n") !== substr_count($fixedCode, "\n");

        return true;
    }

    /**
     * A deleted file still listed under "classmap" or "files" of the nearest
     * composer.json, or of the project one, would break the next autoload
     * dump, or every request for a "files" entry, so the entry goes with the
     * file.
     */
    private function removeFromComposerAutoload(string $file): void
    {
        $file      = Path::normalise($file);
        $basePaths = [];
        $basePath  = (new ComposerJsonProvider())->nearestBasePath(dirname($file));

        if ($basePath !== null) {
            $basePaths[$basePath] = true;
        }

        if (self::$projectBasePath !== null) {
            $projectBasePath = Path::normalise(self::$projectBasePath);

            if (str_starts_with($file, $projectBasePath . '/')) {
                $basePaths[$projectBasePath] = true;
            }
        }

        foreach (array_keys($basePaths) as $basePath) {
            $composerFile = $basePath . '/composer.json';

            if (! $this->mayListFile($composerFile, $file)) {
                continue;
            }

            $removeAutoloadFilePathVisitor = new RemoveAutoloadFilePathVisitor($basePath, $file);

            if ((new JsonRecastFixerProcessor())->process($composerFile, $removeAutoloadFilePathVisitor)) {
                // Canonical, the form a composer.json violation names its file in.
                $composerFile = Path::normalise($composerFile, canonicalise: true);
                $relativeFile = substr($file, strlen($basePath) + 1);

                self::$lastFixChangedComposerFiles[] = $composerFile;

                self::$autoloadChangedComposerFiles[$composerFile][$relativeFile]
                    = $removeAutoloadFilePathVisitor->changedLists();
            }
        }
    }

    /**
     * A cheap look at the composer.json as it is on disk right now, so that
     * one that cannot list the file is not parsed, traversed and printed: a
     * listed path ends in the file name, which JSON may only write differently
     * with an escape. Neither the keys nor the rest of the path are looked at.
     */
    private function mayListFile(string $composerFile, string $file): bool
    {
        if (! is_file($composerFile)) {
            return false;
        }

        $json     = (string) file_get_contents($composerFile);
        $fileName = basename($file);

        return str_contains($json, $fileName)
            || str_contains($json, '\\u')
            || json_encode($fileName, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== '"' . $fileName . '"';
    }

    /**
     * @param Node[] $statements
     */
    private function hasOnlyDeclarations(array $statements): bool
    {
        foreach ($statements as $statement) {
            // The block form `declare(...) { ... }` carries statements of its
            // own, so only an empty-bodied declare counts as boilerplate.
            if ($statement instanceof Declare_) {
                if ($statement->stmts !== null && ! $this->hasOnlyDeclarations($statement->stmts)) {
                    return false;
                }

                continue;
            }

            if (
                $statement instanceof Use_
                || $statement instanceof GroupUse
                || $statement instanceof Nop
            ) {
                continue;
            }

            if ($statement instanceof Namespace_) {
                if (! $this->hasOnlyDeclarations($statement->stmts)) {
                    return false;
                }

                continue;
            }

            return false;
        }

        return true;
    }
}
