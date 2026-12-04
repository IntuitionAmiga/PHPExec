<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

/** @internal Guest instructions for the Exec message port and I/O request lifecycle. */
final class GuestRequestPortCode
{
    public const int DELETE_REQUEST = 0x100;
    public const int UNTRACK_REQUEST = self::DELETE_REQUEST + 4;
    public const int CREATE_REQUEST = 0x120;
    public const int CREATE_PORT = 0x160;
    public const int BIND_PORT = self::CREATE_PORT + 74;
    public const int DELETE_PORT = 0x1C0;
    public const int VALIDATE_ORIGINAL_PORT = self::DELETE_PORT + 10;
    public const int VALIDATE_DELETE_TARGET = self::DELETE_PORT + 18;
    public const int UNBIND_PORT = self::DELETE_PORT + 28;

    public static function append(string $code): string
    {
        $code .= str_repeat("\x4A\xFC", intdiv(self::DELETE_REQUEST - strlen($code), 2));
        $code .= pack(
            'n*',
            0x2008,         // Set the null test and return D0 = 0 on the null path.
            0x6716,         // Skip to RTS for a null request.
            0x4E71,         // Retire the PHP queue record.
            0x70FF,
            0x2080,         // Invalidate the successor.
            0x2140, 20,     // Invalidate io_Device.
            0x4280,         // Zero-extend the length loaded below.
            0x3028, 18,
            0x2248,
            0x4EAE, (-210) & 0xFFFF,
            0x4E75,
        );
        $code .= str_repeat("\x4A\xFC", intdiv(self::CREATE_REQUEST - strlen($code), 2));
        $code .= pack(
            'n*',
            0x48E7, 0x3000, // Save D2/D3 before testing the reply port.
            0x2400, 0x2608, // Hold the size and port through allocation.
            0x6710,
            0x223C, 1, 1,   // MEMF_CLEAR | MEMF_PUBLIC.
            0x4EAE, (-198) & 0xFFFF,
            0x2040, 0x4A80,
            0x6608,         // A non-null result enters record initialisation.
            0x2008,         // Common result and register restore.
            0x4CDF, 0x000C,
            0x4E75,
            0x117C, 7, 8,  // NT_REPLYMSG.
            0x2143, 14,
            0x3142, 18,
            0x60E8,
        );
        $code .= str_repeat("\x4A\xFC", intdiv(self::CREATE_PORT - strlen($code), 2));
        $code .= pack(
            'n*',
            0x7022,         // sizeof(MsgPort).
            0x223C, 1, 1,
            0x4EAE, (-198) & 0xFFFF,
            0x2F00, 0x6722, // Save even a null allocation, then skip signal selection if null.
            0x70FF,
            0x4EAE, (-330) & 0xFFFF,
            0x2057,
            0x117C, 4, 8,  // NT_MSGPORT.
            0x4228, GuestPorts::FLAGS_OFFSET,
            0x1140, GuestPorts::SIGNAL_BIT_OFFSET,
            0x6A0E,         // A nonnegative signal enters list initialisation.
            0x2248, 0x7022,
            0x4EAE, (-210) & 0xFFFF,
            0x4297,
            0x201F, 0x4E75, // Common result from the live stack slot.
            0x216E, GuestExec::THIS_TASK - GuestExec::SYS_BASE, GuestPorts::SIGNAL_TARGET_OFFSET,
            0x43E8, GuestPorts::LIST_OFFSET,
            0x2349, 8,      // Initialise the tail predecessor, tail and head.
            0x5889, 0x4291, 0x2309,
            0x4E71,         // Publish the host port projection.
            0x60E4,
        );
        $code .= str_repeat("\x4A\xFC", intdiv(self::DELETE_PORT - strlen($code), 2));
        $code .= pack(
            'n*',
            0x2F08, 0x6720, // Save A0 and skip disposal on null.
            0x7000,
            0x1028, GuestPorts::SIGNAL_BIT_OFFSET,
            0x4E71,         // Check the port's host ownership and queue before freeing its signal.
            0x4EAE, (-336) & 0xFFFF,
            0x2257,         // FreeSignal may have edited the saved pointer.
            0x4E71,         // Check the record actually being invalidated.
            0x70FF,
            0x2340, GuestPorts::LIST_OFFSET,
            0x2280,
            0x4E71,         // Remove its host projection after successful stores.
            0x7022,
            0x4EAE, (-210) & 0xFFFF,
            0x588F, 0x4E75,
        );

        return $code;
    }
}
