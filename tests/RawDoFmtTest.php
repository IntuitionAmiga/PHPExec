<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\RawDoFmt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RawDoFmt::class)]
final class RawDoFmtTest extends TestCase
{
    /** @return iterable<string, array{string, list<int|string|null>, string}> */
    public static function formats(): iterable
    {
        yield 'plain text' => ['no formatting', [], 'no formatting'];
        yield 'percent' => ['100%%', [], '100%'];
        yield 'decimal' => ['%d', [42], '42'];
        yield 'negative decimal' => ['%d', [-42], '-42'];
        yield 'decimal reads a word' => ['%d', [0x18000], '-32768'];
        yield 'long decimal' => ['%ld', [0x18000], '98304'];
        yield 'long decimal wraps at 32 bits' => ['%ld', [0x1_8000_0000], '-2147483648'];
        yield 'upper-case D' => ['%D', [7], '7'];
        yield 'unsigned word' => ['%u', [-1], '65535'];
        yield 'unsigned long' => ['%lu', [-1], '4294967295'];
        yield 'hex is upper case' => ['%x', [255], 'FF'];
        yield 'hex reads a word' => ['%x', [0x12345], '2345'];
        yield 'long hex' => ['%lx', [0xDEADBEEF], 'DEADBEEF'];
        yield 'upper-case X' => ['%X', [10], 'A'];
        yield 'character' => ['%c', [65], 'A'];
        yield 'string' => ['%s', ['Fish'], 'Fish'];
        yield 'null string is empty' => ['[%s]', [null], '[]'];
        yield 'BSTR' => ['%b', ['bstr'], 'bstr'];
        yield 'right justified' => ['%5d', [42], '   42'];
        yield 'left justified' => ['%-5d|', [42], '42   |'];
        yield 'zero padded' => ['%05d', [42], '00042'];
        yield 'zero padding goes after the sign' => ['%05d', [-42], '-0042'];
        yield 'zero padding moves only the sign of a number' => ['%05s|%03c', ['-5', 45], '000-5|00-'];
        yield 'limit' => ['%.3s', ['abcdef'], 'abc'];
        yield 'a dot without digits is no limit' => ['%.s|%d', ['abc', 5], 'abc|5'];
        yield 'a limit of 0 is no limit' => ['%.0s', ['abc'], 'abc'];
        yield 'width and limit' => ['%6.2s|', ['abcdef'], '    ab|'];
        yield 'unknown type prints itself and takes no data' => ['%q%d', [1], 'q1'];
        yield 'a spec cut off at the end prints nothing' => ['a%-5', [], 'a'];
        yield 'sprintf-style example' => ['%s have %ld eyes.', ['Fish', 2], 'Fish have 2 eyes.'];
    }

    /** @param list<int|string|null> $data */
    #[DataProvider('formats')]
    public function testFormat(string $format, array $data, string $expected): void
    {
        self::assertSame($expected, RawDoFmt::format($format, $data));
    }

    public function testAWidthIsKeptToSixteenBits(): void
    {
        self::assertSame(0xFFFF + 1, strlen(RawDoFmt::format('%70000d|', [1])));
    }

    public function testRunningOutOfDataThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RawDoFmt::format('%d %d', [1]);
    }

    public function testANumberFormatGivenAStringThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RawDoFmt::format('%d', ['one']);
    }
}
