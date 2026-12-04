<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * exec.library RawDoFmt() returns the formatted bytes as a PHP string.
 * Specs use %[-][0][width][.limit][l]type. Width and limit wrap to 16 bits.
 * Types d/D, u/U, x/X and c read a word unless 'l' selects a longword.
 * Types s and b accept PHP strings. Null skips the field. Type b uses up to
 * 255 bytes of BCPL text and drops a final NUL within that span.
 */
final class RawDoFmt
{
    private const string SPEC = '/%(-?)(0?)(\d*)(?:\.(\d*))?(l?)(.?)/s';

    private const int WORD_MASK = 0xFFFF;

    /**
     * @param list<int|string|null> $data
     */
    public static function format(string $format, array $data): string
    {
        return preg_replace_callback(
            self::SPEC,
            static function (array $spec) use (&$data): string {
                [, $left, $zero, $width, $limit, $long, $type] = $spec;
                if ($type === '' || !str_contains('dDuUxXcsb', $type)) {
                    return $type;
                }
                $field = self::field($type, $long !== '', $data);
                if ($field === null) {
                    return '';
                }
                [$text, $length] = $field;
                $limit = self::fieldWord($limit);
                if ($limit !== 0) {
                    $length = min($length, $limit);
                }

                return self::pad($text, $length, self::fieldWord($width), $left !== '', $zero !== '');
            },
            substr($format, 0, strcspn($format, "\0")),
        ) ?? throw new \RuntimeException('RawDoFmt: malformed format string');
    }

    /** @internal Convert a numeric argument at the caller's selected operand width. */
    public static function integerText(string $type, int $value, bool $long): string
    {
        return match ($type) {
            'd', 'D' => (string) self::signed($value, $long),
            'u', 'U' => (string) self::unsigned($long ? $value : self::signed($value, false), true),
            'x', 'X' => strtoupper(dechex(self::unsigned($value, $long))),
            'c' => chr($value & 0xFF),
            default => throw new \InvalidArgumentException('RawDoFmt: unknown numeric format'),
        };
    }

    private static function fieldWord(string $digits): int
    {
        $word = 0;
        $length = strlen($digits);
        for ($i = 0; $i < $length; ++$i) {
            $word = ($word * 10 + ord($digits[$i]) - 48) & self::WORD_MASK;
        }

        return $word;
    }

    /**
     * @param list<int|string|null> $data
     * @return array{string, int}|null Source bytes and the field length before applying the limit.
     */
    private static function field(string $type, bool $long, array &$data): ?array
    {
        if ($type !== 's' && $type !== 'b') {
            $text = self::integerText($type, self::number($data), $long);

            return [$text, $text === "\0" ? 0 : strlen($text)];
        }
        $text = self::string($data);
        if ($text === null) {
            return null;
        }
        if ($type === 's') {
            return [$text, strcspn($text, "\0", 0, self::WORD_MASK + 1) & self::WORD_MASK];
        }
        if ($text === '') {
            return null;
        }
        $text = substr($text, 0, 0xFF);
        $length = strlen($text) - (int) str_ends_with($text, "\0");

        return [$text, $length];
    }

    /** @param list<int|string|null> $data */
    private static function number(array &$data): int
    {
        $value = self::take($data);
        if (!is_int($value)) {
            throw new \InvalidArgumentException('RawDoFmt: a number format needs an int');
        }

        return $value;
    }

    /** @param list<int|string|null> $data */
    private static function string(array &$data): ?string
    {
        $value = self::take($data);
        if (is_int($value)) {
            throw new \InvalidArgumentException('RawDoFmt: a string format needs a string or null');
        }

        return $value;
    }

    /** @param list<int|string|null> $data */
    private static function take(array &$data): int|string|null
    {
        if ($data === []) {
            throw new \InvalidArgumentException('RawDoFmt: more formats than data');
        }

        return array_shift($data);
    }

    private static function unsigned(int $value, bool $long): int
    {
        return $value & ($long ? 0xFFFF_FFFF : 0xFFFF);
    }

    private static function signed(int $value, bool $long): int
    {
        $bits = $long ? 32 : 16;
        $value = self::unsigned($value, $long);

        return $value >= 1 << ($bits - 1) ? $value - (1 << $bits) : $value;
    }

    private static function pad(string $text, int $length, int $width, bool $left, bool $zero): string
    {
        $count = ($width - $length) & self::WORD_MASK;
        $padding = str_repeat($zero ? '0' : ' ', $count < 0x8000 ? $count : 0);
        if ($left) {
            $sign = $zero && ($text[$length] ?? '') === '-' ? '-' : '';

            return substr($text, 0, $length) . $sign . $padding;
        }
        if ($zero && str_starts_with($text, '-')) {
            return '-' . $padding . substr($text, 1, ($length - 1) & self::WORD_MASK);
        }

        return $padding . substr($text, 0, $length);
    }
}
