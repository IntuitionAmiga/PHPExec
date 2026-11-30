<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\Instrumenter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Instrumenter::class)]
final class InstrumenterTest extends TestCase
{
    private const string P = '\PHPExec\Exec::checkpoint(); ';

    /** @return iterable<string, array{string, string}> */
    public static function sources(): iterable
    {
        $p = self::P;
        yield 'function body' => ['<?php function f() { return 1; }', "<?php function f() { {$p}return 1; }"];
        yield 'empty function' => ['<?php function f() {}', "<?php function f() {{$p}}"];
        yield 'method' => ['<?php class C { public function m(): int { return 1; } }', "<?php class C { public function m(): int { {$p}return 1; } }"];
        yield 'abstract and interface methods are left alone' => [
            '<?php abstract class C { abstract public function m(): void; } interface I { public function n(): void; }',
            '<?php abstract class C { abstract public function m(): void; } interface I { public function n(): void; }',
        ];
        yield 'closure' => ['<?php $f = function () { return 1; };', "<?php \$f = function () { {$p}return 1; };"];
        yield 'arrow functions are left alone' => ['<?php $f = fn() => 1;', '<?php $f = fn() => 1;'];
        yield 'braced loop' => ['<?php while ($x) { $x--; }', "<?php while (\$x) { {$p}\$x--; }"];
        yield 'unbraced loop is wrapped' => ['<?php while ($x) $x--;', "<?php while (\$x) {{$p}\$x--;}"];
        yield 'empty braced loop' => ['<?php for (;;) {}', "<?php for (;;) {{$p}}"];
        yield 'loop with an empty statement' => ['<?php while (true);', "<?php while (true){{$p}}"];
        yield 'alternative syntax' => [
            '<?php foreach ($a as $v): echo $v; endforeach;',
            "<?php foreach (\$a as \$v): {$p}echo \$v; endforeach;",
        ];
        yield 'empty alternative syntax' => ['<?php while ($x): endwhile;', "<?php while (\$x):{$p} endwhile;"];
        yield 'do while' => ['<?php do { $i++; } while ($i < 3);', "<?php do { {$p}\$i++; } while (\$i < 3);"];
        yield 'unbraced do while' => ['<?php do $i++; while ($i < 3);', "<?php do {{$p}\$i++;} while (\$i < 3);"];
        yield 'expression-bodied property hooks are left alone' => [
            '<?php class C { public int $x { get => 42; } }',
            '<?php class C { public int $x { get => 42; } }',
        ];
        yield 'block-bodied property hook' => [
            '<?php class C { public int $x { get { return 42; } } }',
            "<?php class C { public int \$x { get { {$p}return 42; } } }",
        ];
        yield 'brackets inside a string in a loop header' => [
            '<?php while (strlen("$foo)") > 0) {}',
            "<?php while (strlen(\"\$foo)\") > 0) {{$p}}",
        ];
        yield 'function body holding only a comment' => [
            "<?php function f() { // nothing\n}",
            "<?php function f() {{$p} // nothing\n}",
        ];
        yield 'loop body holding only a comment' => [
            "<?php while (\$x) { # spin\n}",
            "<?php while (\$x) {{$p} # spin\n}",
        ];
        yield 'alternative syntax holding only a comment' => [
            "<?php while (\$x): // spin\nendwhile;",
            "<?php while (\$x):{$p} // spin\nendwhile;",
        ];
        yield 'body holding only a comment after a closing and opening tag' => [
            "<?php function f() { ?><?php // nothing\n}",
            "<?php function f() { ?><?php {$p}// nothing\n}",
        ];
        yield 'alternative syntax holding only a comment after a closing and opening tag' => [
            "<?php while (\$x): ?><?php // spin\nendwhile;",
            "<?php while (\$x): ?><?php {$p}// spin\nendwhile;",
        ];
        yield 'body starting with a short echo tag' => [
            '<?php function f() { ?><?= 1 ?><?php }',
            "<?php function f() { {$p}?><?= 1 ?><?php }",
        ];
        yield 'alternative syntax starting with a short echo tag' => [
            '<?php while ($x): ?><?= 1 ?><?php endwhile;',
            "<?php while (\$x): {$p}?><?= 1 ?><?php endwhile;",
        ];
        yield 'braced body starting with an empty statement' => [
            '<?php function f() { ; return 1; } while ($x) { ; g(); }',
            "<?php function f() { ; {$p}return 1; } while (\$x) { ; {$p}g(); }",
        ];
        yield 'unbraced loop body ended by a closing tag' => [
            '<?php while ($x) $x-- ?>',
            "<?php while (\$x) {{$p}\$x-- ;}?>",
        ];
        yield 'empty loop ended by a closing tag' => ['<?php while ($x) ?>', "<?php while (\$x) {{$p}}?>"];
        yield 'nested' => [
            '<?php function f() { foreach ($a as $v) { g($v); } }',
            "<?php function f() { {$p}foreach (\$a as \$v) { {$p}g(\$v); } }",
        ];
    }

    #[DataProvider('sources')]
    public function testInsertsAPreemptionPointAtTheTopOfEveryLoopAndFunctionBody(string $source, string $expected): void
    {
        self::assertSame($expected, Instrumenter::instrument($source));
    }

    public function testLineNumbersStayTheSame(): void
    {
        $source = "<?php\nfunction f()\n{\n    while (true)\n        g();\n    for (;;) {\n    }\n}\n";

        $instrumented = Instrumenter::instrument($source);

        self::assertSame(substr_count($source, "\n"), substr_count($instrumented, "\n"));
        self::assertSame(
            "<?php\nfunction f()\n{\n    " . self::P . "while (true)\n        {" . self::P . "g();}\n    for (;;) {" . self::P . "\n    }\n}\n",
            $instrumented,
        );
    }

    public function testMagicPathConstantsKeepNamingTheOriginalFile(): void
    {
        self::assertSame(
            "<?php echo '/src/tasks', '/src/tasks/worker.php';",
            Instrumenter::instrument('<?php echo __DIR__, __FILE__;', '/src/tasks/worker.php'),
        );
    }

    public function testAPathConstantThatStartsABodyIsReplacedAfterThePreemptionPoint(): void
    {
        self::assertSame(
            "<?php function f() { " . self::P . "'/src' |> strlen(...); } while (\$x) {" . self::P . "'/src/w.php' |> strlen(...);}",
            Instrumenter::instrument(
                '<?php function f() { __DIR__ |> strlen(...); } while ($x) __FILE__ |> strlen(...);',
                '/src/w.php',
            ),
        );
    }

    public function testAFileThatMixesPhpAndHtmlIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        Instrumenter::instrument('<?php function f() { ?>hello<?php }');
    }

    #[TestWith(['<?php do echo 1 ?><?php while (false);'])]
    #[TestWith(['<?php do ?><?php while (false);'])]
    public function testAnUnbracedDoBodyEndedByAClosingTagIsRefused(string $source): void
    {
        $this->expectExceptionObject(new \LogicException('Cannot instrument an unbraced do body ended by a closing tag'));
        Instrumenter::instrument($source);
    }

    public function testPathConstantNamesUsedAsIdentifiersAreLeftAlone(): void
    {
        $source = '<?php class A { const __DIR__ = 1; } enum E { case __FILE__; } echo A::__DIR__, E::__FILE__->name, f(__FILE__: 1), __DIR__;';

        self::assertSame(
            "<?php class A { const __DIR__ = 1; } enum E { case __FILE__; } echo A::__DIR__, E::__FILE__->name, f(__FILE__: 1), '/src/tasks';",
            Instrumenter::instrument($source, '/src/tasks/worker.php'),
        );
    }

    public function testCodeThatDoesNotParseIsRejected(): void
    {
        $this->expectException(\PhpParser\Error::class);
        Instrumenter::instrument('<?php function (');
    }
}
