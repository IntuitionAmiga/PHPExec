<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * What a port does when a message arrives (PA_* in exec/ports.h).
 */
enum PortAction
{
    case Signal;
    case SoftInt;
    case Ignore;
}
