<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's struct Interrupt, used as a software interrupt. is_Data is not ported: the closure captures
 * what it needs.
 */
final class Interrupt implements Node
{
    /** Queued by Cause() and not yet run (ln_Type NT_SOFTINT). */
    public private(set) bool $pending = false;

    /**
     * @param (\Closure(): void)|null $code
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly int $priority = 0,
        public ?\Closure $code = null,
    ) {}

    /** @internal Called by Interrupts when the interrupt is queued or about to run. */
    public function markPending(bool $pending): void
    {
        $this->pending = $pending;
    }
}
