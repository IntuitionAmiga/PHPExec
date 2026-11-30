<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's TS_* task states (exec/tasks.h) without TS_ADDED and TS_EXCEPT: a task's exception handler
 * runs in the Running state.
 */
enum TaskState
{
    case Invalid;
    case Ready;
    case Running;
    case Waiting;
    case Removed;
}
