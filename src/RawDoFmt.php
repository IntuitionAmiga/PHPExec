<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's RawDoFmt(): C-like formatting with exec's rules. The result is returned as a
 * string instead of being fed to a PutChProc one character at a time.
 *
 * Specs are %[-][0][width][.limit][l]type. Types d/D, u/U, x/X and c read a 16-bit word unless 'l'
 * makes it 32-bit; s and b take a string (null prints nothing). A limit truncates the converted text
 * of any type, numbers included; a limit of 0, or a bare '.', is no limit. Hex is upper case. Zero
 * padding goes between the sign and the digits of d/D, and with '-' the zeros go on the right. Any
 * other type character prints itself and uses no data, which is how %% works; a spec cut off by the
 * end of the format prints nothing. A width above 65535 counts as 65535.
 */
final class RawDoFmt
{
    private const string SPEC = '/%(-?)(0?)(\d*)(?:\.(\d*))?(l?)(.?)/s';

    /** Exec keeps a field width in 16 bits. */
    private const int MAX_WIDTH = 0xFFFF;

    /**
     * @param list<int|string|null> $data
     */
    public static function format(string $format, array $data): string
    {
        return preg_replace_callback(
            self::SPEC,
            static function (array $spec) use (&$data): string {
                [, $left, $zero, $width, $limit, $long, $type] = $spec;
                if ($type === '') {
                    return '';
                }
                $text = match ($type) {
                    'd', 'D' => (string) self::signed(self::number($data), $long !== ''),
                    'u', 'U' => (string) self::unsigned(self::number($data), $long !== ''),
                    'x', 'X' => strtoupper(dechex(self::unsigned(self::number($data), $long !== ''))),
                    'c' => chr(self::number($data) & 0xFF),
                    's', 'b' => self::string($data),
                    default => $type,
                };
                if ((int) $limit > 0) {
                    $text = substr($text, 0, (int) $limit);
                }

                return self::pad($text, min((int) $width, self::MAX_WIDTH), $left !== '', $zero !== '', in_array($type, ['d', 'D'], true));
            },
            $format,
        ) ?? throw new \RuntimeException('RawDoFmt: malformed format string');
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
    private static function string(array &$data): string
    {
        $value = self::take($data);
        if (is_int($value)) {
            throw new \InvalidArgumentException('RawDoFmt: a string format needs a string or null');
        }

        return $value ?? '';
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

    private static function pad(string $text, int $width, bool $left, bool $zero, bool $signed): string
    {
        $count = max(0, $width - strlen($text));
        $padding = str_repeat($zero ? '0' : ' ', $count);
        if ($left) {
            return $text . $padding;
        }
        if ($zero && $signed && str_starts_with($text, '-')) {
            return '-' . $padding . substr($text, 1);
        }

        return $padding . $text;
    }
}
