<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\Token;

/**
 * Puts a preemption point (Exec::checkpoint()) first in every function, method and closure body and
 * every for, foreach, while and do body of a PHP source file, one holding only comments included, so
 * a task running that code can be preempted even in a loop that never calls exec. The source text is
 * patched in place, never reprinted, so line numbers stay the same. Arrow functions and
 * expression-bodied property hooks are left alone: their body is a single expression. A file with any
 * text outside PHP tags (HTML, a #! line, blank lines after ?>) is refused, as there is no safe place
 * for the call there, and so is an unbraced do body ended by ?>. Given the file's real path, __DIR__
 * and __FILE__ are replaced by it, so code run from a cached copy still sees where it lives.
 */
final class Instrumenter
{
    public const string CALL = '\PHPExec\Exec::checkpoint(); ';

    private const array INSIGNIFICANT = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /** @throws \PhpParser\Error if the code does not parse */
    public static function instrument(string $code, ?string $file = null): string
    {
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $ast = $parser->parse($code) ?? [];
        $tokens = $parser->getTokens();
        foreach ($tokens as $token) {
            if ($token->id === T_INLINE_HTML) {
                throw new \LogicException('Cannot instrument code that mixes PHP and HTML');
            }
        }
        $edits = $file === null ? [] : self::pathEdits($ast, $file);
        $nodes = new NodeFinder()->find($ast, static fn(Node $node): bool => self::isTarget($node));
        foreach ($nodes as $node) {
            array_push($edits, ...self::edits($node, $tokens));
        }
        // Last first, so earlier positions stay valid. At the same position, replace a path constant
        // before inserting a checkpoint there, so the insert lands in front of it instead of being cut.
        usort($edits, static fn(array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        foreach ($edits as [$position, $length, $text]) {
            $code = substr_replace($code, $text, $position, $length);
        }

        return $code;
    }

    /**
     * The __DIR__ and __FILE__ constants, not the names spelt the same (a class constant, an enum case, a
     * named argument), which is why they are found in the syntax tree rather than among the tokens.
     *
     * @param array<Node> $ast
     * @return list<array{int, int, string}>
     */
    private static function pathEdits(array $ast, string $file): array
    {
        $edits = [];
        foreach (new NodeFinder()->findInstanceOf($ast, MagicConst::class) as $constant) {
            $path = match (true) {
                $constant instanceof MagicConst\Dir => dirname($file),
                $constant instanceof MagicConst\File => $file,
                default => null,
            };
            if ($path !== null) {
                $start = $constant->getStartFilePos();
                $edits[] = [$start, $constant->getEndFilePos() - $start + 1, var_export($path, true)];
            }
        }

        return $edits;
    }

    private static function isTarget(Node $node): bool
    {
        return ($node instanceof FunctionLike
                && !$node instanceof ArrowFunction
                && !($node instanceof Node\PropertyHook && !is_array($node->body)))
            || $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_;
    }

    /**
     * Text edits as [byte position, length to replace, new text].
     *
     * @param array<Token> $tokens
     * @return list<array{int, int, string}>
     */
    private static function edits(Node $node, array $tokens): array
    {
        if ($node instanceof FunctionLike) {
            $body = $node->getStmts();
            if ($body === null) {
                return [];
            }
            if ($body === []) {
                return [[self::token($tokens, $node->getEndTokenPos())->pos, 0, self::CALL]];
            }
        } else {
            /** @var Stmt\For_|Stmt\Foreach_|Stmt\While_|Stmt\Do_ $node */
            $body = $node->stmts;
            $opening = self::token($tokens, self::afterHeader($node, $tokens));
            // A closing tag ends a statement as ';' does, so the block goes before it. Not in a do loop,
            // where that tag is also what ends the body before `while`.
            $unbraced = !in_array($opening->id, [ord('{'), ord(':')], true);
            $end = $body === [] ? $opening : self::token($tokens, $body[array_key_first($body)]->getEndTokenPos());
            if ($node instanceof Stmt\Do_ && $unbraced && $end->id === T_CLOSE_TAG) {
                throw new \LogicException('Cannot instrument an unbraced do body ended by a closing tag');
            }
            if ($body === []) {
                return match ($opening->id) {
                    ord(';') => [[$opening->pos, 1, '{' . self::CALL . '}']],
                    T_CLOSE_TAG => [[$opening->pos, 0, '{' . self::CALL . '}']],
                    default => [[$opening->pos + 1, 0, self::CALL]],
                };
            }
            if ($unbraced) {
                $only = $body[array_key_first($body)];
                $close = $end->id === T_CLOSE_TAG ? [$end->pos, 0, ';}'] : [$only->getEndFilePos() + 1, 0, '}'];

                return [[$only->getStartFilePos(), 0, '{' . self::CALL], $close];
            }
        }
        $first = $body[array_key_first($body)];
        if (!$first instanceof Stmt\Nop) {
            $before = self::token($tokens, self::significant($tokens, $first->getStartTokenPos() - 1, -1));
            // A body that starts with `<?=` left PHP just before: the call goes ahead of that closing tag.
            $at = self::token($tokens, $first->getStartTokenPos())->id === T_OPEN_TAG_WITH_ECHO && $before->id === T_CLOSE_TAG
                ? $before->pos
                : $first->getStartFilePos();

            return [[$at, 0, self::CALL]];
        }
        // A body holding only comments parses as a Nop placed after them, so go straight after the token
        // before them instead: the body's opening, or an opening tag that came after it.
        $before = self::token($tokens, self::significant($tokens, $first->getStartTokenPos() - 1, -1));

        return [[$before->pos + strlen($before->text), 0, self::CALL]];
    }

    /**
     * Index of the first significant token after a loop's header: after `do`, or after the `)` that
     * closes the parenthesised header of for, foreach and while.
     *
     * @param array<Token> $tokens
     */
    private static function afterHeader(Stmt\For_|Stmt\Foreach_|Stmt\While_|Stmt\Do_ $loop, array $tokens): int
    {
        $index = $loop->getStartTokenPos();
        if (!$loop instanceof Stmt\Do_) {
            // Compare token kinds, not text: a ')' inside a string is part of a string token.
            while (self::token($tokens, $index)->id !== ord('(')) {
                ++$index;
            }
            $depth = 0;
            do {
                $id = self::token($tokens, $index++)->id;
                $depth += match ($id) {
                    ord('(') => 1,
                    ord(')') => -1,
                    default => 0,
                };
            } while ($depth > 0);
            --$index;
        }

        return self::significant($tokens, $index + 1, 1);
    }

    /**
     * Index of the nearest significant token from $index, stepping by $step (1 forwards, -1 backwards).
     *
     * @param array<Token> $tokens
     */
    private static function significant(array $tokens, int $index, int $step): int
    {
        while (in_array(self::token($tokens, $index)->id, self::INSIGNIFICANT, true)) {
            $index += $step;
        }

        return $index;
    }

    /** @param array<Token> $tokens */
    private static function token(array $tokens, int $index): Token
    {
        return $tokens[$index] ?? throw new \LogicException("No token at {$index}");
    }
}
