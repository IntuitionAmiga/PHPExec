<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * A message's node type (exec/nodes.h): never sent; sent (it stays so after GetMsg, and an IO
 * request is so while in progress); replied; or finished with nowhere to reply to (free).
 */
enum MessageState
{
    case Unused;
    case Queued;
    case Replied;
    case Free;
}
