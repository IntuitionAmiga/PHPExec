<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Shared by the library and device lists: a library that expunged itself leaves its system list.
 */
trait LeavesOnExpunge
{
    /**
     * @template L of Library
     * @param NodeList<L> $list
     * @param L $library
     */
    private static function leaveIf(NodeList $list, Library $library, bool $expunged): bool
    {
        if ($expunged && $list->contains($library)) {
            $list->remove($library);
        }

        return $expunged;
    }
}
