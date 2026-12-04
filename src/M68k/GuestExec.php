<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Exec;
use PHPExec\Interrupt;
use PHPExec\Interrupts;
use PHPExec\Message;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\PortAction;
use PHPExec\Semaphores;
use PHPExec\SemaphoreWaiter;
use PHPExec\SignalSemaphore;
use PHPExec\Task;
use PHPExec\TaskState;

/**
 * @internal The Exec V40 vectors and the records owned by one guest task.
 * @phpstan-type Callback \Closure(array<string, int>): array<string, int>
 * @phpstan-type ScheduledTask array{node: int, exception: bool, canonical: bool, earlier: \WeakMap<Task, true>}
 * @phpstan-type PreparedSwitch array{frame: int, base: int, d0: int}
 * @phpstan-import-type PortNotification from MsgPort
 * @phpstan-import-type SemaphoreHandoff from Semaphores
 * @phpstan-import-type SemaphoreRequests from Semaphores
 */
final class GuestExec
{
    public const int RETURN_PC = 0x800;
    private const int SUM_KICK_DATA_START = 0x404;
    public const int PUT_MSG_START = 0x460;
    private const int PORT_APPEND_START = self::PUT_MSG_START + 4;
    private const int PORT_APPEND_LINKED = self::PUT_MSG_START + 42;
    public const int PUT_MSG_END = self::PUT_MSG_START + 140;
    public const int GET_MSG_START = self::PUT_MSG_END;
    public const int GET_MSG_END = self::GET_MSG_START + 20;
    private const int ALLOC_VEC_START = 0x514;
    private const int FREE_VEC_START = self::ALLOC_VEC_START + 28;
    public const int ADD_PORT_START = 0x540;
    private const int ADD_PORT_QUEUE_INITIALISED = self::ADD_PORT_START + 6;
    private const int ADD_PORT_ENQUEUE = self::ADD_PORT_START + 16;
    private const int ADD_PORT_PUBLISHED = self::ADD_PORT_ENQUEUE + 6;
    public const int ADD_PORT_END = self::ADD_PORT_START + 40;
    private const int SUPER_STATE_READ_ATTENTION = self::ADD_PORT_END;
    private const int MAKE_LIBRARY_CALL_INIT = 0x576;
    public const int ADD_SEMAPHORE_START = 0x580;
    private const int ADD_SEMAPHORE_ENQUEUE = self::ADD_SEMAPHORE_START + 18;
    private const int ADD_SEMAPHORE_PUBLISHED = self::ADD_SEMAPHORE_ENQUEUE + 6;
    public const int ADD_SEMAPHORE_END = self::ADD_SEMAPHORE_PUBLISHED + 6;
    private const int INIT_SEMAPHORE_START = 0x5A0;
    public const int INIT_SEMAPHORE_BIND = self::INIT_SEMAPHORE_START + 34;
    private const int MAKE_FUNCTIONS_CALL_CACHE = 0x5C4;
    public const int FIND_PUBLIC_START = 0x5D0;
    private const int FIND_PORT_START = self::FIND_PUBLIC_START;
    private const int FIND_SEMAPHORE_START = self::FIND_PORT_START + 18;
    private const int FIND_PORT_RETAIN = self::FIND_PORT_START + 12;
    private const int FIND_SEMAPHORE_RETAIN = self::FIND_SEMAPHORE_START + 12;
    public const int FIND_PUBLIC_END = self::FIND_SEMAPHORE_START + 18;
    private const int MAKE_LIBRARY_CALL_ALLOC = self::FIND_PUBLIC_END;
    private const int MAKE_LIBRARY_AFTER_ALLOC = self::MAKE_LIBRARY_CALL_ALLOC + 4;
    private const int MAKE_LIBRARY_CALL_STRUCT = self::MAKE_LIBRARY_AFTER_ALLOC + 2;
    private const int MAKE_LIBRARY_AFTER_STRUCT = self::MAKE_LIBRARY_CALL_STRUCT + 4;
    private const int MAKE_LIBRARY_CALL_FUNCTIONS = self::MAKE_LIBRARY_AFTER_STRUCT + 2;
    private const int MAKE_LIBRARY_AFTER_FUNCTIONS = self::MAKE_LIBRARY_CALL_FUNCTIONS + 4;
    public const int MAKE_LIBRARY_CALL_END = self::MAKE_LIBRARY_AFTER_FUNCTIONS + 2;
    public const int LOW_STUB_START = 0x608;
    public const int LOW_STUB_END = self::RETURN_PC;
    public const int DEBUG_TRACE_PC = 0x804;
    private const int CALLBACK_RETURN_OFFSET = 2;
    private const int SUPERVISOR_OFFSET = 30;
    private const int SUPERVISOR_RETURN_OFFSET = 32;
    public const int SUPERVISOR_RETURN_PC = self::RETURN_PC + self::SUPERVISOR_RETURN_OFFSET;
    private const int EXIT_INTERRUPT_OFFSET = 36;
    private const int SCHEDULE_OFFSET = 42;
    private const int RESCHEDULE_OFFSET = 48;
    private const int SWITCH_OFFSET = 54;
    private const int DISPATCH_OFFSET = 60;
    private const int INIT_CODE_OFFSET = 72;
    public const int ALERT_OFFSET = 108;
    private const int CAUSE_OFFSET = 180;
    private const int FORBID_OFFSET = 132;
    public const int ALLOC_ENTRY_OFFSET = 222;
    public const int ADD_HEAD_OFFSET = 240;
    private const int REMOVE_OFFSET = 252;
    private const int FIND_NAME_OFFSET = 276;
    public const int ADD_TASK_OFFSET = 282;
    private const int PERMIT_OFFSET = 138;
    private const int PERMIT_START = 0x6C0;
    private const int PERMIT_CALL_SUPERVISOR = 0x6D4;
    private const int PERMIT_BEGIN_SCHEDULE = 0x6DA;
    private const int PERMIT_FINISH_SCHEDULE = 0x6E2;
    private const int PERMIT_USER_SCHEDULE = 0x6E6;
    private const int PERMIT_STUB_END = 0x6F2;
    private const int WAIT_OFFSET = 318;
    private const int WAIT_PC = self::RETURN_PC + self::WAIT_OFFSET;
    private const int SIGNAL_OFFSET = 324;
    private const int REPLY_MSG_OFFSET = 378;
    private const int GET_CC_OFFSET = 528;
    public const int SUM_LIBRARY_OFFSET = 426;
    private const int RELEASE_SEMAPHORE_OFFSET = 570;
    private const int INT_SERVER_CHAIN_OFFSET = 824;
    public const int INT_SERVER_CHAIN_PC = self::RETURN_PC + self::INT_SERVER_CHAIN_OFFSET;
    private const int SOFTWARE_INTERRUPT_OFFSET = 826;
    public const int SOFTWARE_INTERRUPT_PC = self::RETURN_PC + self::SOFTWARE_INTERRUPT_OFFSET;
    private const int AUTOVECTOR_OFFSET = 828;
    public const int AUTOVECTOR_PC = self::RETURN_PC + self::AUTOVECTOR_OFFSET;
    private const int BAD_QUICK_INTERRUPT_OFFSET = 830;
    public const int BAD_QUICK_INTERRUPT_PC = self::RETURN_PC + self::BAD_QUICK_INTERRUPT_OFFSET;
    public const int NMI_DEFAULT_PC = self::RETURN_PC + 832;
    private const int NMI_DEBUG_OFFSET = 834;
    private const int SET_SR_HANDLER_OFFSET = 836;
    private const int SUPER_STATE_HANDLER_OFFSET = 838;
    private const int USER_SCHEDULE_OFFSET = 840;
    private const int USER_SCHEDULE_RETURN_OFFSET = 842;
    private const int INTERRUPT_CALL_RETURN_OFFSET = 844;
    private const int READ_GAYLE_HANDLER_OFFSET = 848;
    private const int DEBUG_SUPERVISOR_OFFSET = 862;
    private const int TRACE_VECTOR = 9;
    private const int CPU_VECTOR_OFFSET = 864;
    private const int DEFAULT_TRAP_OFFSET = self::CPU_VECTOR_OFFSET + 2 * 48;
    private const int DEFAULT_TRAP_PC = self::RETURN_PC + self::DEFAULT_TRAP_OFFSET;
    private const int BOOT_INIT_OFFSET = self::DEFAULT_TRAP_OFFSET + 2;
    public const int BOOT_INIT_PC = self::RETURN_PC + self::BOOT_INIT_OFFSET;
    private const int DEFAULT_TASK_EXIT_OFFSET = self::BOOT_INIT_OFFSET + 2;
    public const int DEFAULT_TASK_EXIT_PC = self::RETURN_PC + self::DEFAULT_TASK_EXIT_OFFSET;
    private const int LAUNCH_OFFSET = self::DEFAULT_TASK_EXIT_OFFSET + 2;
    public const int LAUNCH_PC = self::RETURN_PC + self::LAUNCH_OFFSET;
    private const int COLD_REBOOT_ENTRY_OFFSET = self::LAUNCH_OFFSET + 2;
    private const int COLD_CAPTURE_RETURN_OFFSET = self::COLD_REBOOT_ENTRY_OFFSET + 2;
    public const int COLD_CAPTURE_RETURN_PC = self::RETURN_PC + self::COLD_CAPTURE_RETURN_OFFSET;
    private const int REM_TASK_DISPATCH_OFFSET = self::COLD_CAPTURE_RETURN_OFFSET + 2;
    private const int TASK_EXCEPTION_RETURN_OFFSET = self::REM_TASK_DISPATCH_OFFSET + 2;
    public const int TASK_EXCEPTION_RETURN_PC = self::RETURN_PC + self::TASK_EXCEPTION_RETURN_OFFSET;
    private const int TASK_EXCEPTION_SUPERVISOR_OFFSET = self::TASK_EXCEPTION_RETURN_OFFSET + 2;
    private const int TASK_LAUNCH_HOOK_RETURN_OFFSET = self::TASK_EXCEPTION_SUPERVISOR_OFFSET + 2;
    public const int TASK_LAUNCH_HOOK_RETURN_PC = self::RETURN_PC + self::TASK_LAUNCH_HOOK_RETURN_OFFSET;
    private const int TASK_LAUNCH_OPTIONS_RETURN_OFFSET = self::TASK_LAUNCH_HOOK_RETURN_OFFSET + 2;
    public const int TASK_LAUNCH_OPTIONS_RETURN_PC = self::RETURN_PC + self::TASK_LAUNCH_OPTIONS_RETURN_OFFSET;
    private const int BOOT_TASK_REGISTERED_OFFSET = self::TASK_LAUNCH_OPTIONS_RETURN_OFFSET + 4;
    public const int BOOT_TASK_REGISTERED_PC = self::RETURN_PC + self::BOOT_TASK_REGISTERED_OFFSET;
    private const int BAD_QUICK_ALERT_RETURN_OFFSET = self::BOOT_TASK_REGISTERED_OFFSET + 6;
    private const int DEBUG_SAVE_START = 0x2320;
    private const int DEBUG_SAVED = self::DEBUG_SAVE_START + 2;
    private const int DEBUG_RESTORE_START = self::DEBUG_SAVE_START + 4;
    private const int DEBUG_RESTORED = self::DEBUG_RESTORE_START + 2;
    private const int COLD_START = 1;
    public const int END_STUBS = 0x1000;
    public const int EXTRA_STUB_START = 0x1404;
    public const int EXTRA_STUB_END = 0x14CA;
    public const int CLOSE_DEVICE_START = 0x1A80;
    private const int CLOSE_DEVICE_PIN = self::CLOSE_DEVICE_START + 12;
    private const int CLOSE_DEVICE_DONE = self::CLOSE_DEVICE_START + 20;
    private const int CHECK_IO_START = self::CLOSE_DEVICE_START + 28;
    private const int CLOSE_LIBRARY_START = self::CHECK_IO_START + 24;
    private const int CLOSE_LIBRARY_PIN = self::CLOSE_LIBRARY_START + 12;
    private const int CLOSE_LIBRARY_DONE = self::CLOSE_LIBRARY_START + 18;
    private const int EXPUNGE_MODULE_START = self::CLOSE_LIBRARY_START + 28;
    private const int EXPUNGE_MODULE_PIN = self::EXPUNGE_MODULE_START + 10;
    private const int EXPUNGE_MODULE_DONE = self::EXPUNGE_MODULE_START + 16;
    private const int ABORT_IO_START = self::EXPUNGE_MODULE_START + 24;
    private const int ABORT_IO_PIN = self::ABORT_IO_START + 6;
    private const int ABORT_IO_DONE = self::ABORT_IO_START + 12;
    public const int MODULE_CALL_END = self::ABORT_IO_START + 18;
    public const int SEND_IO_START = 0x1B68;
    private const int SEND_IO_PREPARE = self::SEND_IO_START + 10;
    private const int SEND_IO_DONE = self::SEND_IO_START + 16;
    public const int SEND_IO_END = self::SEND_IO_START + 22;
    public const int WAIT_PORT_START = 0x1BC0;
    private const int WAIT_PORT_DISCOVER = self::WAIT_PORT_START + 6;
    public const int WAIT_PORT_END = self::WAIT_PORT_START + 42;
    private const int REPLY_MSG_START = self::WAIT_PORT_END;
    private const int REPLY_MSG_FREED = self::REPLY_MSG_START + 16;
    private const int REPLY_MSG_RETURN = self::REPLY_MSG_START + 18;
    private const int REPLY_MSG_DELIVER = self::REPLY_MSG_START + 20;
    public const int ENQUEUE_STUB_START = 0x1C00;
    private const int DISABLE_UPDATE_NEST = 0x1C72;
    private const int ENABLE_UPDATE_NEST = 0x1C78;
    private const int ENABLE_CHECK_NEST = 0x1C7C;
    public const int UPPER_STUB_END = 0x1C80;
    public const int STACK_SWAP_START = 0x1CA0;
    public const int STACK_SWAP_END = 0x1CDE;
    private const int GET_MSG_LINKS = self::STACK_SWAP_END;
    private const int GET_MSG_EXCHANGE = self::GET_MSG_LINKS + 8;
    private const int GET_MSG_UNLINKED = self::GET_MSG_LINKS + 14;
    public const int GET_MSG_LINKS_END = self::GET_MSG_LINKS + 18;
    public const int SIGNAL_ALLOC_START = 0x1E80;
    private const int SIGNAL_ALLOC_END = 0x1EAE;
    private const int FIND_TASK_NAMED = 0x1FBC;
    private const int FIND_TASK_DISABLE = 0x1FC4;
    private const int FIND_TASK_RESTORE_NEST = 0x1FE4;
    private const int FIND_TASK_ENABLE = 0x1FEA;
    private const int FIND_TASK_RETURN = 0x1FEC;
    private const int FIND_TASK_END = 0x1FF0;
    private const int WAIT_START = 0x1F90;
    private const int WAIT_MASK_INTERRUPTS = self::WAIT_START + 8;
    private const int WAIT_CONSUME = self::WAIT_START + 0x10;
    private const int WAIT_FAST_EXIT = self::WAIT_START + 0x18;
    private const int WAIT_SLEEP = self::WAIT_START + 0x20;
    private const int WAIT_SUPERVISOR_CALL = 0x1FB2;
    private const int WAIT_SUPERVISOR_RETURN = self::WAIT_SUPERVISOR_CALL + 4;
    private const int WAIT_RESTORE_NEST = 0x7EC;
    private const int WAIT_RECHECK = self::WAIT_RESTORE_NEST + 4;
    private const int WAIT_RECHECK_RESULT = self::WAIT_RECHECK + 8;
    private const int WAIT_PERMIT = self::WAIT_RECHECK_RESULT + 2;
    private const int WAIT_AFTER_PERMIT = self::WAIT_PERMIT + 4;
    public const int WAIT_LINK = 0x1D20;
    private const int WAIT_LINK_DONE = 0x1D3A;
    public const int WAIT_LINK_END = self::WAIT_LINK_DONE + 2;
    public const int OPEN_LIBRARY_START = 0x1DB0;
    private const int OPEN_LIBRARY_PIN = self::OPEN_LIBRARY_START + 36;
    private const int OPEN_LIBRARY_OPENED = self::OPEN_LIBRARY_START + 44;
    public const int OPEN_LIBRARY_END = self::OPEN_LIBRARY_START + 58;
    private const int WAIT_SAVE_NEST = 0x1FF0;
    private const int WAIT_PARK = self::WAIT_SAVE_NEST + 10;
    public const int WAIT_PARK_END = self::WAIT_PARK + 2;
    private const int SET_SIGNAL_START = 0x1EF2;
    private const int SET_EXCEPT_START = self::SET_SIGNAL_START + 0xA;
    private const int SET_SIGNAL_DISABLE = self::SET_SIGNAL_START + 0x16;
    private const int SET_SIGNAL_PENDING = self::SET_SIGNAL_START + 0x32;
    private const int SET_SIGNAL_COMPLETE = self::SET_SIGNAL_START + 0x34;
    private const int POST_SIGNAL_RETURN = 0x1F28;
    private const int POST_SIGNAL_RELOAD = 0x1F2C;
    private const int POST_SIGNAL_RESCHEDULE = 0x1F2E;
    private const int SIGNAL_START = 0x1F30;
    private const int SIGNAL_DISABLE = self::SIGNAL_START + 4;
    private const int SIGNAL_EXCEPTION = self::SIGNAL_START + 0x18;
    private const int SIGNAL_WAKE = self::SIGNAL_START + 0x28;
    private const int SIGNAL_DONE = self::SIGNAL_START + 0x2A;
    private const int SIGNAL_READY_ATTENTION = 0x1F66;
    private const int SIGNAL_READY_MODE = self::SIGNAL_READY_ATTENTION + 6;
    private const int SIGNAL_READY_COMPARE = self::SIGNAL_READY_ATTENTION + 8;
    private const int SIGNAL_READY_FINISH = self::SIGNAL_READY_ATTENTION + 12;
    private const int SIGNAL_UNLINK = 0x1F74;
    private const int SIGNAL_UNLINK_DONE = self::SIGNAL_UNLINK + 14;
    private const int SIGNAL_ENQUEUE = 0x1F84;
    private const int SIGNAL_ENQUEUE_DONE = self::SIGNAL_ENQUEUE + 10;
    private const int ALLOC_TRAP_START = self::SIGNAL_ALLOC_END;
    private const int ALLOC_TRAP_SELECT = self::ALLOC_TRAP_START + 8;
    private const int FREE_TRAP_START = self::ALLOC_TRAP_START + 0xA;
    private const int FREE_TRAP_CLEAR = self::ALLOC_TRAP_START + 0x12;
    private const int TRAP_WRITE_WORD = self::ALLOC_TRAP_START + 0x2C;
    private const int ALLOC_SIGNAL_SELECT = 0x1E88;
    private const int ALLOC_SIGNAL_STORE = 0x1E8A;
    private const int ALLOC_SIGNAL_MASK = 0x1E8E;
    private const int ALLOC_SIGNAL_CLEAR = 0x1E90;
    private const int ALLOC_SIGNAL_RETURN = 0x1E9C;
    private const int FREE_SIGNAL_START = 0x1E9E;
    private const int FREE_SIGNAL_CLEAR = 0x1EA6;
    private const int FREE_SIGNAL_STORE = 0x1EA8;
    private const int STACK_SWAP_DISABLE = self::STACK_SWAP_START + 4;
    private const int STACK_SWAP_ENABLE = self::STACK_SWAP_START + 58;
    private const int REM_HEAD_START = 0x1C26;
    private const int REM_HEAD_CHECK = 0x1C2A;
    private const int REM_HEAD_WRITE = 0x1C2C;
    private const int REM_HEAD_EXCHANGE = 0x1C2E;
    private const int REM_HEAD_FINISH = 0x1C34;
    private const int REM_HEAD_RETURN = 0x1C36;
    private const int REM_TAIL_START = 0x1C38;
    private const int REM_TAIL_CHECK = 0x1C40;
    private const int REM_TAIL_WRITE = 0x1C42;
    private const int REM_TAIL_EXCHANGE = 0x1C46;
    private const int REM_TAIL_FINISH = 0x1C4C;
    private const int REM_TAIL_RETURN = 0x1C4E;
    private const int REMOVE_START = 0x1C50;
    private const int REMOVE_ADVANCE = 0x1C52;
    private const int REMOVE_READ_PREDECESSOR = 0x1C54;
    private const int REMOVE_FINISH = 0x1C5C;
    private const int REMOVE_RETURN = 0x1C5E;
    private const int REMOVE_END = 0x1C60;
    private const int INTERRUPT_RTE = GuestInterrupts::STACK_TOP;

    public const int SYS_BASE = 0x1800;
    private const int SOFT_VERSION_OFFSET = 0x22;
    private const int CHK_BASE_OFFSET = 0x26;
    private const int COLD_CAPTURE_OFFSET = 0x2A;
    private const int COOL_CAPTURE_OFFSET = 0x2E;
    private const int WARM_CAPTURE_OFFSET = 0x32;
    private const int CHK_SUM_OFFSET = 0x52;
    public const int COOL_CAPTURE = self::SYS_BASE + self::COOL_CAPTURE_OFFSET;
    public const int THIS_TASK = self::SYS_BASE + 0x114;
    private const int IDLE_COUNT = self::SYS_BASE + 0x118;
    private const int DISPATCH_COUNT = self::SYS_BASE + 0x11C;
    private const int QUANTUM = self::SYS_BASE + 0x120;
    private const int QUANTUM_REMAINING = self::SYS_BASE + 0x122;
    private const int DEFAULT_QUANTUM_TICKS = 4;
    public const int SYS_FLAGS = self::SYS_BASE + 0x124;
    private const int INTERRUPT_DISABLE_NEST = self::SYS_BASE + 0x126;
    private const int TASK_DISABLE_NEST = self::SYS_BASE + 0x127;
    private const int ATTN_FLAGS_OFFSET = 0x128;
    private const int ATTN_68010 = 1;
    private const int SCHEDULE_ATTENTION = 1 << 15;
    private const int QUANTUM_EXPIRED = 1 << 14;
    public const int TASK_TRAP_CODE = self::SYS_BASE + 0x130;
    public const int TASK_EXCEPT_CODE = self::SYS_BASE + 0x134;
    public const int TASK_EXIT_CODE = self::SYS_BASE + 0x138;
    public const int TASK_SIG_ALLOC = self::SYS_BASE + 0x13C;
    public const int TASK_TRAP_ALLOC = self::SYS_BASE + 0x140;
    private const int MEM_LIST_OFFSET = 0x142;
    private const int MEM_LIST = self::SYS_BASE + self::MEM_LIST_OFFSET;
    public const int LAST_ALERT = self::SYS_BASE + 0x202;
    public const int LAUNCH_POINT = self::SYS_BASE + 0x230;
    private const int ALERT_TIMEOUT = self::LAST_ALERT + 12;
    private const int DEFAULT_ALERT_TIMEOUT = 540;
    private const int ALERT_IN_PROGRESS = 0x48454C50; // HELP at address zero
    private const int DEAD_END = 0x80000000;
    private const int BAD_QUICK_INTERRUPT_ALERT = 0x810000FF;
    private const int INTUITION_TAG = 3;
    private const int TIMED_DISPLAY_ALERT = 822;
    private const int VERSION = 40;
    private const int LIB_OPEN_COUNT = 32;
    public const int LIB_NAME = 0x1B00;
    private const string LIBRARY_SUFFIX = '.library';
    private const int LIBRARY_SUFFIX_ADDRESS = self::LIB_NAME + 4;
    private const int VERSION_STRINGS = 0x1B20;
    private const int LIB_ID_STRING = 0x1B80;
    private const int TIMER_NAME = 0x1C80;
    private const int INPUT_NAME = 0x1C90;
    private const array VERSION_TEXT = [
        'PHPExec', 'Exec V40', 'PHPExec contributors', 'AGPL-3.0-or-later', '68k guest ABI',
    ];
    private const int IO_SIZE = 32;
    private const int IO_DEVICE = 20;
    private const int IO_FLAGS = 30;
    private const int IO_QUICK = 1;
    private const int IO_BEGIN = 30;
    private const int IO_ABORT = 36;
    private const int POOL_INIT_PUDDLE = 0xBE2;
    private const int POOL_INIT_PUDDLE_END = 0xC00;
    private const int POOL_LINK_SMALL = 0xC2A;
    private const int POOL_LINK_SMALL_DONE = 0xC38;
    private const int POOL_ALLOC_SAVE_FRAME = 0xC7A;
    private const int POOL_ALLOC_AFTER_SAVE = 0xC7E;
    private const int INIT_CODE_SAVE_FRAME = 0xCA8;
    private const int INIT_CODE_AFTER_SAVE = 0xCAC;
    private const int INIT_CODE_RESTORE_FRAME = 0xCAE;
    private const int INIT_CODE_RETURN = 0xCB2;
    private const int INIT_CODE_LOAD_TABLE = 0xD54;
    private const int INIT_CODE_READ_CELL = 0xD5C;
    private const int INIT_CODE_CHECK_CELL = 0xD5E;
    private const int ENQUEUE_SCAN_LOOP = self::ENQUEUE_STUB_START + 6;
    private const int ENQUEUE_AFTER_NEXT = self::ENQUEUE_STUB_START + 10;
    private const int ENQUEUE_COMPARE = self::ENQUEUE_STUB_START + 12;
    private const int ENQUEUE_AFTER_COMPARE = self::ENQUEUE_STUB_START + 16;
    private const int ENQUEUE_INSERT = self::ENQUEUE_STUB_START + 18;
    private const int INIT_CODE_TEST_VERSION = 0xD98;
    private const int INIT_CODE_CHECK_VERSION = 0xD9C;
    private const int INIT_CODE_READ_FLAGS = 0xDEA;
    private const int INIT_CODE_CHECK_FLAGS = 0xDF0;
    private const int INIT_CODE_CLEAR_LINK = 0xDF2;
    private const int INIT_CODE_NEXT_AFTER_LINK = 0xDF8;
    private const int INIT_CODE_CALL_RESIDENT = 0x1DEC;
    private const int INIT_RESIDENT_TEST_FLAGS = 0x1404;
    private const int INIT_RESIDENT_AFTER_TEST = 0x140A;
    private const int INIT_RESIDENT_DIRECT_ENTRY = 0x140C;
    private const int INIT_RESIDENT_AUTO_SAVE = 0x1416;
    private const int INIT_RESIDENT_AUTO_CALL_MAKE_LIBRARY = 0x1424;
    private const int INIT_RESIDENT_AUTO_RESTORE = 0x1426;
    private const int INIT_RESIDENT_AUTO_AFTER_RESULT_SAVE = 0x142C;
    private const int INIT_RESIDENT_AUTO_COPY_BASE = 0x142E;
    private const int INIT_RESIDENT_AUTO_AFTER_INIT_READ = 0x1458;
    private const int INIT_RESIDENT_AUTO_RETURN = 0x145A;
    private const int INIT_RESIDENT_AUTO_STORE_RESULT = 0x145E;
    private const int INIT_RESIDENT_AUTO_PUBLISH = 0x1462;
    private const int INIT_RESIDENT_AUTO_AFTER_BASE_READ = 0x1466;
    private const int INIT_RESIDENT_AUTO_AFTER_TYPE_READ = 0x146E;
    private const int INIT_RESIDENT_MAKE_LIBRARY_CALL = 0x1DF6;
    private const int INIT_RESIDENT_DELAYED_CALL = 0x1E60;
    private const int INIT_RESIDENT_ADD_DEVICE_CALL = self::INIT_RESIDENT_DELAYED_CALL + 10;
    private const int INIT_RESIDENT_ADD_LIBRARY_CALL = self::INIT_RESIDENT_DELAYED_CALL + 16;
    private const int INIT_RESIDENT_ADD_RESOURCE_CALL = self::INIT_RESIDENT_DELAYED_CALL + 22;
    private const int MAKE_LIBRARY_WRITE_NEGSIZE = 0x1470;
    private const int MAKE_LIBRARY_AFTER_HEADER = 0x1478;
    private const int MAKE_LIBRARY_TEST_TABLE = 0x147A;
    private const int MAKE_LIBRARY_AFTER_TABLE_TEST = 0x147C;
    private const int MAKE_LIBRARY_READ_RELATIVE = 0x147E;
    private const int MAKE_LIBRARY_AFTER_RELATIVE_READ = 0x1480;
    private const int MAKE_LIBRARY_READ_ABSOLUTE = 0x1482;
    private const int MAKE_LIBRARY_AFTER_ABSOLUTE_READ = 0x1484;
    private const int MAKE_LIBRARY_TEST_MODE = 0x1486;
    private const int MAKE_LIBRARY_AFTER_MODE_TEST = 0x148A;
    private const int MAKE_FUNCTIONS_READ_ABSOLUTE = 0x148C;
    private const int MAKE_FUNCTIONS_AFTER_ABSOLUTE_READ = 0x1494;
    private const int MAKE_FUNCTIONS_READ_RELATIVE = 0x1496;
    private const int MAKE_FUNCTIONS_AFTER_RELATIVE_READ = 0x149C;
    private const int MAKE_FUNCTIONS_WRITE_ABSOLUTE = 0x149E;
    private const int MAKE_FUNCTIONS_AFTER_ABSOLUTE_WRITE = 0x14A0;
    private const int MAKE_FUNCTIONS_WRITE_RELATIVE = 0x14A2;
    private const int MAKE_FUNCTIONS_AFTER_RELATIVE_WRITE = 0x14A4;
    private const int MAKE_FUNCTIONS_WRITE_ABSOLUTE_JUMP = 0x14A6;
    private const int MAKE_FUNCTIONS_AFTER_ABSOLUTE_JUMP = 0x14AA;
    private const int MAKE_FUNCTIONS_WRITE_RELATIVE_JUMP = 0x14AC;
    private const int MAKE_FUNCTIONS_AFTER_RELATIVE_JUMP = 0x14B0;
    private const int MAKE_FUNCTIONS_SAVE_A3 = 0x14B2;
    private const int MAKE_FUNCTIONS_AFTER_SAVE = 0x14B4;
    private const int MAKE_FUNCTIONS_RESTORE_A3 = 0x14B6;
    private const int MAKE_FUNCTIONS_RETURN = 0x14B8;
    private const int MAKE_LIBRARY_SAVE_FRAME = 0x14BA;
    private const int MAKE_LIBRARY_AFTER_SAVE = 0x14BE;
    private const int MAKE_LIBRARY_RESTORE_FRAME = 0x14C0;
    private const int MAKE_LIBRARY_RETURN = 0x14C4;
    private const int INIT_STRUCT_CLEAR_WORD = 0x14C6;
    private const int INIT_STRUCT_AFTER_CLEAR = 0x14C8;
    private const int INIT_STRUCT_READ_COMMAND = 0x700;
    private const int INIT_STRUCT_AFTER_COMMAND = self::INIT_STRUCT_READ_COMMAND + 2;
    private const int INIT_STRUCT_READ_BYTE = 0x704;
    private const int INIT_STRUCT_AFTER_BYTE = 0x706;
    private const int INIT_STRUCT_READ_WORD = 0x708;
    private const int INIT_STRUCT_AFTER_WORD = 0x70A;
    private const int INIT_STRUCT_READ_LONG = 0x70C;
    private const int INIT_STRUCT_AFTER_LONG = 0x70E;
    private const int INIT_STRUCT_WRITE_BYTE = 0x710;
    private const int INIT_STRUCT_AFTER_WRITE_BYTE = 0x712;
    private const int INIT_STRUCT_WRITE_WORD = 0x714;
    private const int INIT_STRUCT_AFTER_WRITE_WORD = 0x716;
    private const int INIT_STRUCT_WRITE_LONG = 0x718;
    private const int INIT_STRUCT_AFTER_WRITE_LONG = 0x71A;
    private const int INIT_STRUCT_COPY_BYTE = 0x71C;
    private const int INIT_STRUCT_AFTER_COPY_BYTE = 0x71E;
    private const int INIT_STRUCT_COPY_WORD = 0x720;
    private const int INIT_STRUCT_AFTER_COPY_WORD = 0x722;
    private const int RAW_PUT_SAVE_NEWLINE = 0x724;
    private const int RAW_PUT_AFTER_SAVE = 0x726;
    private const int RAW_PUT_RESTORE_NEWLINE = 0x728;
    private const int RAW_PUT_AFTER_RESTORE = 0x72A;
    public const int RAW_PUT_SELECT_START = 0x1B0E;
    private const int RAW_PUT_SEND_CR = self::RAW_PUT_SELECT_START + 14;
    public const int RAW_PUT_SELECT_END = self::RAW_PUT_SELECT_START + 18;
    private const int OPEN_RESOURCE_START = self::LOW_STUB_START;
    private const int REMOVE_PUBLIC_START = 0x618;
    private const int REMOVE_PUBLIC_ADVANCE = 0x61E;
    private const int REMOVE_PUBLIC_FINISH = 0x628;
    private const int REMOVE_PUBLIC_END = 0x62E;
    private const int ADD_LIBRARY_START = 0x630;
    private const int ADD_DEVICE_START = 0x64A;
    private const int ADD_RESOURCE_START = 0x664;
    private const int ADD_LIBRARY_ENQUEUE = self::ADD_LIBRARY_START + 14;
    private const int ADD_DEVICE_ENQUEUE = self::ADD_DEVICE_START + 14;
    private const int ADD_RESOURCE_ENQUEUE = self::ADD_RESOURCE_START + 8;
    private const int ADD_LIBRARY_PUBLISHED = self::ADD_LIBRARY_ENQUEUE + 6;
    private const int ADD_DEVICE_PUBLISHED = self::ADD_DEVICE_ENQUEUE + 6;
    private const int ADD_RESOURCE_PUBLISHED = self::ADD_RESOURCE_ENQUEUE + 6;
    private const int ADD_MODULE_END = self::ADD_RESOURCE_START + 20;
    private const int SET_FUNCTION_START = 0x680;
    private const int SET_FUNCTION_RETURN = 0x6AC;
    private const int SUPER_STATE_MARK_FRAME = 0x6B0;
    private const int SUPER_STATE_PROMOTE = self::SUPER_STATE_MARK_FRAME + 8;
    private const int SUPER_STATE_RETURN = self::SUPER_STATE_PROMOTE + 2;
    private const int SUM_LIBRARY_START = 0x72C;
    private const int SUM_LIBRARY_RETURN = 0x778;
    private const int USER_STATE_START = 0x77A;
    private const int USER_STATE_JUMP = self::USER_STATE_START + 2;
    private const int SET_SR_START = self::USER_STATE_JUMP + 2;
    private const int SET_SR_RETURN = self::SET_SR_START + 10;
    private const int LIB_CLOSE_COUNT_UPDATE = 0x790;
    private const int ADD_HEAD_START = 0x798;
    private const int ADD_TAIL_START = 0x7A8;
    private const int ADD_TAIL_RETURN = 0x7BA;
    private const int INSERT_START = 0x7BC;
    private const int INSERT_AFTER_PREDECESSOR = 0x7BE;
    private const int INSERT_READ_NEXT = 0x7C0;
    private const int INSERT_AFTER_NEXT = 0x7C2;
    private const int INSERT_NORMAL = 0x7C4;
    private const int INSERT_TAIL = 0x7D2;
    private const int INSERT_RETURN = 0x7E2;
    private const int LIB_OPEN_START = 0x7E4;
    private const int LIB_OPEN_RETURN = 0x7EA;
    private const array INIT_STRUCT_TRANSFER_RETURNS = [
        self::INIT_STRUCT_AFTER_BYTE,
        self::INIT_STRUCT_AFTER_WORD,
        self::INIT_STRUCT_AFTER_LONG,
        self::INIT_STRUCT_AFTER_WRITE_BYTE,
        self::INIT_STRUCT_AFTER_WRITE_WORD,
        self::INIT_STRUCT_AFTER_WRITE_LONG,
        self::INIT_STRUCT_AFTER_COPY_BYTE,
        self::INIT_STRUCT_AFTER_COPY_WORD,
    ];
    private const int POOL_READ_HEAD = 0xF00;
    private const int POOL_SELECT_NODE = 0xF02;
    private const int POOL_READ_NEXT = 0xF04;
    private const int POOL_CHECK_NEXT = 0xF06;
    private const int POOL_READ_FLAG = 0xF08;
    private const int POOL_TRY_ALLOCATE = 0xF0C;
    private const int POOL_CHECK_ALLOCATION = 0xF0E;
    private const int POOL_READ_REQUIREMENTS = 0xF10;
    private const int POOL_FINISH_ALLOCATION = 0xF14;
    private const int POOL_RETURN = 0xF16;
    private const int POOL_WRITE_LARGE_FLAG = 0xF18;
    private const int POOL_FINISH_LARGE = 0xF1A;
    private const int POOL_LINK_LARGE = 0xF20;
    private const int POOL_FINISH_LINK = 0xF32;
    private const int POOL_INIT_SMALL = 0xF34;
    private const int POOL_AFTER_SMALL_NAME = 0xF46;
    private const int POOL_INIT_SMALL_REST = 0xF4C;
    private const int POOL_FINISH_SMALL = 0xF64;
    private const int POOL_FREE_SAVE_A3 = 0xF66;
    private const int POOL_FREE_AFTER_SAVE = 0xF68;
    private const int POOL_READ_ALLOC_THRESHOLD = 0xF6A;
    private const int POOL_SELECT_ALLOC_SIZE = 0xF6E;
    private const int POOL_FREE_READ_THRESHOLD = 0xF70;
    private const int POOL_FREE_AFTER_THRESHOLD = 0xF74;
    private const int POOL_FREE_READ_HEAD = 0xF76;
    private const int POOL_FREE_SELECT_NODE = 0xF78;
    private const int POOL_FREE_READ_NEXT = 0xF7A;
    private const int POOL_FREE_CHECK_NEXT = 0xF7C;
    private const int POOL_FREE_READ_FLAG = 0xF7E;
    private const int POOL_FREE_CHECK_FLAG = 0xF82;
    private const int POOL_FREE_COMPARE_LOWER = 0xF84;
    private const int POOL_FREE_CHECK_LOWER = 0xF88;
    private const int POOL_FREE_COMPARE_UPPER = 0xF8A;
    private const int POOL_FREE_CHECK_UPPER = 0xF8E;
    private const int POOL_FREE_READ_SUCCESSOR = 0xF90;
    private const int POOL_FREE_READ_PREDECESSOR = 0xF92;
    private const int POOL_FREE_WRITE_PREDECESSOR = 0xF94;
    private const int POOL_FREE_WRITE_SUCCESSOR = 0xF96;
    private const int POOL_FREE_FINISH_UNLINK = 0xF9A;
    private const int POOL_FREE_READ_BUBBLE_PREV = 0xF9C;
    private const int POOL_FREE_READ_BUBBLE_BEFORE = 0xFA0;
    private const int POOL_FREE_CHECK_BUBBLE = 0xFA4;
    private const int POOL_FREE_WRITE_BUBBLE_BEFORE = 0xFA6;
    private const int POOL_FREE_WRITE_BUBBLE_NODE_PREV = 0xFA8;
    private const int POOL_FREE_WRITE_BUBBLE_PREV_PREV = 0xFAC;
    private const int POOL_FREE_READ_BUBBLE_NEXT = 0xFB0;
    private const int POOL_FREE_WRITE_BUBBLE_PREV_NEXT = 0xFB2;
    private const int POOL_FREE_WRITE_BUBBLE_NEXT_PREV = 0xFB4;
    private const int POOL_FREE_WRITE_BUBBLE_NODE_NEXT = 0xFB8;
    private const int POOL_FREE_FINISH_BUBBLE = 0xFBA;
    private const int POOL_FREE_RESTORE_A3 = 0xFBC;
    private const int POOL_FREE_READ_RELEASE_SIZE = 0xFBE;
    private const int POOL_FREE_ADD_RELEASE_LOWER = 0xFC2;
    private const int POOL_FREE_SUB_RELEASE_UPPER = 0xFC6;
    private const int POOL_FREE_CHECK_RELEASE = 0xFCA;
    private const int POOL_FREE_BAD_RESTORE_A3 = 0xFCC;
    private const int POOL_FREE_BAD_AFTER_RESTORE = 0xFCE;
    private const array CALLBACK_SAVED_REGISTERS = ['d2', 'd3', 'd4', 'd5', 'd6', 'd7', 'a2', 'a3', 'a4', 'a5', 'a6'];
    private const array ALERT_SAVED_REGISTERS = ['d0', 'd1', 'a0', 'a1', 'a5', 'a6'];
    private const array BAD_QUICK_ALERT_SAVED_REGISTERS = ['d7', 'a5', 'a6'];
    private const array INTERRUPT_SAVED_REGISTERS = ['d0', 'd1', 'a0', 'a1', 'a5', 'a6'];

    private readonly GuestMemoryCopy $memoryCopy;
    private readonly GuestNameSearch $nameSearch;
    private readonly GuestMemoryAvailability $memoryAvailability;
    private readonly GuestMemoryLookup $memoryLookup;
    private readonly GuestAbsoluteAllocation $absoluteAllocation;
    private readonly GuestAllocation $allocation;
    private readonly GuestDeallocation $deallocation;
    /** @var array<int, array{pool: int, node: int, address: int, length: int, alert: int}> */
    private array $poolDeallocations = [];
    /** @var list<int> Backing nodes linked before their flag store. */
    private array $largePoolBackings = [];
    /** @var list<array{mode: int, width: int, phase: string}> */
    private array $initStructFrames = [];
    private readonly GuestSupervisor $supervisor;
    private ?GuestDebugger $debugger = null;
    /** @var array{number: int, taskAddress: int}|null */
    private ?array $fatalAlert = null;

    /** @var array{number: int, taskAddress: int}|null */
    private ?array $activeAlert = null;
    /** @var array{number: int, pc: int, d7: int, ccr: int}|null The interrupted context for a CPU alert. */
    private ?array $exceptionAlertContext = null;
    private ?int $alertEntryNumber = null;
    private bool $alertStackFailed = false;
    private ?int $coldCaptureBase = null;
    private bool $bootInitActive = false;
    /** @var list<list<int>> Backing blocks for guest low-memory handler calls. */
    private array $memoryHandlerPins = [];

    public static function isStubPc(int $pc): bool
    {
        return ($pc >= self::PUT_MSG_START && $pc < self::GET_MSG_END)
            || ($pc >= self::ADD_PORT_START && $pc < self::ADD_PORT_END)
            || ($pc >= self::ADD_SEMAPHORE_START && $pc < self::ADD_SEMAPHORE_END)
            || $pc === self::INIT_SEMAPHORE_BIND
            || ($pc >= self::FIND_PUBLIC_START && $pc < self::FIND_PUBLIC_END)
            || ($pc >= self::MAKE_LIBRARY_CALL_ALLOC && $pc < self::MAKE_LIBRARY_CALL_END)
            || ($pc >= self::LOW_STUB_START && $pc < self::LOW_STUB_END)
            || ($pc >= self::RETURN_PC && $pc < self::END_STUBS)
            || ($pc >= self::EXTRA_STUB_START && $pc < self::EXTRA_STUB_END)
            || ($pc >= self::CLOSE_DEVICE_START && $pc < self::MODULE_CALL_END)
            || ($pc >= self::SEND_IO_START && $pc < self::SEND_IO_END)
            || ($pc >= self::RAW_PUT_SELECT_START && $pc < self::RAW_PUT_SELECT_END)
            || ($pc >= self::WAIT_PORT_START && $pc <= self::REPLY_MSG_DELIVER)
            || ($pc >= self::ENQUEUE_STUB_START && $pc < self::UPPER_STUB_END)
            || ($pc >= self::STACK_SWAP_START && $pc < self::GET_MSG_LINKS_END)
            || ($pc >= self::WAIT_LINK && $pc < self::WAIT_LINK_END)
            || ($pc >= self::OPEN_LIBRARY_START && $pc < self::OPEN_LIBRARY_END)
            || ($pc >= self::SIGNAL_ALLOC_START && $pc < self::WAIT_PARK_END);
    }
    private bool $removalSupervisorHandoff = false;
    /** @var list<int> User stack pointers for task exception returns entering Supervisor. */
    private array $taskExceptionReturnStacks = [];
    /** @var list<array{d7: int, ccr: int}> Registers preserved across supervisor frame stores. */
    private array $taskExceptionFrameBuilds = [];
    private int $interruptDepth = 0;
    /** Signed IDNestCnt plus one. Positive values hold the scheduler. */
    private int $disableDepth = 0;
    /** Signed TDNestCnt plus one. Positive values hold the scheduler. */
    private int $forbidDepth = 0;
    private int $interruptPermits = 0;
    /** @var array<int, ScheduledTask> */
    private array $scheduleReturns = [];
    /** @var ScheduledTask|null */
    private ?array $scheduleAfterReturn = null;
    private int $dispatchDeferrals = 0;
    /** @var list<int> */
    private array $pendingMemoryListLengths = [];
    /** @var list<array{slot: int, mode: int}> */
    private array $signalRescheduleReturns = [];
    /** @var list<bool> Whether a pending scheduling call started without a guest supervisor stack. */
    private array $userScheduleFrames = [];
    private ?int $switchPatchFrame = null;
    private ?int $standaloneSwitchFrame = null;
    /** @var PreparedSwitch|null */
    private ?array $preparedSwitchFrame = null;
    /** @var array{nest: int, master: \Closure(): void}|null */
    private ?array $pendingSwitchReset = null;
    private ?int $waitSwitchVector = null;
    /** @var list<array{frame: int, source: int}> */
    private array $rawInterruptFrames = [];
    /** @var list<array{frame: int, depth: int, callbackDepth: int}> */
    private array $stockInterruptFrames = [];
    /** @var list<int> */
    private array $cpuExceptionFrames = [];

    /** @var array<int, int> Removed nodes keyed by their guest return slot. */
    private array $listRemovals = [];
    /** @var list<int> Lists selected by insertions awaiting their guest link writes. */
    private array $publicationLists = [];
    /** @var list<list<int>> Backing blocks pinned by in-flight guest OpenLibrary calls. */
    private array $libraryOpenPins = [];
    /** @var list<array{base: int, request: int|null, pins: list<int>}> Modules held during guest vector calls. */
    private array $moduleCalls = [];
    /** @var array<int, int> Ready insertions keyed by the signaler's guest stack. */
    private array $signalReadyInsertions = [];
    private int $sleepingGuestWaits = 0;
    /** @var list<array{locked: list<array{SignalSemaphore, int}>, pending: SemaphoreRequests}> */
    private array $obtainingSemaphoreLists = [];
    /** @var array<int, GuestSemaphoreMessage> Bids retained across a guest Vacate callback. */
    private array $vacatingSemaphoreBids = [];
    /** @var array<int, int> Outer wait masks saved while a nested Wait uses the task record. */
    private array $nestedWaitMasks = [];
    /** @var array{vector: int, address: int}|null */
    private ?array $exceptionEntry = null;

    /** @var array<int, true> */
    private array $portViews = [];

    /** @var array<int, true> */
    private array $semaphoreViews = [];

    /** @var array<int, bool> Port address to whether CreateMsgPort owns its storage and signal. */
    private array $ownedPorts = [];

    /** @var array<int, Interrupt> */
    private array $portInterrupts = [];

    /** @var array<int, GuestMessage> */
    private array $outgoing = [];

    /** @var array<int, GuestMessage> */
    private array $ioRequests = [];

    /** @var array<int, array{message: Message, native: bool}> */
    private array $received = [];

    /** @var list<array{saved: array<string, int>, pins: list<int>, complete: Callback|null, forbid: bool, permit: (\Closure(): void)|null}> */
    private array $callbackFrames = [];
    private bool $released = false;

    /**
     * @param list<int> $segmentsAndStack
     * @param list<int> $image
     * @param \Closure(int, int): Task $addGuestTask
     * @param \Closure(): void $wakeGuestInterrupts
     * @param \Closure(int, int): void $runPortCallback
     * @param \Closure(int, int, ?array{task: int, a0: int, a1: int, d0: int, canonical: bool}, ?array<string, int>): (\Closure(): void) $latchLaunchEntry
     * @param \Closure(): int $vectorBase Reads the shared CPU's vector base register.
     * @param \Closure(self, int|null, array<string, int>, bool=): array<string, int> $runSubroutine
     * @param \Closure(Task): ?self $activeBridge
     */
    public function __construct(
        private readonly Exec $exec,
        private readonly InterpreterBus $memory,
        private readonly GuestTasks $tasks,
        private readonly GuestPorts $ports,
        private readonly GuestSemaphores $semaphores,
        private readonly GuestAllocations $allocations,
        private readonly GuestModules $modules,
        private readonly GuestPools $pools,
        private readonly GuestMemoryHandlers $memoryHandlers,
        private readonly GuestInterrupts $guestInterrupts,
        private readonly SerialPort $serial,
        private readonly Task $task,
        private readonly array $segmentsAndStack,
        private readonly array $image,
        private readonly \Closure $addGuestTask,
        private readonly \Closure $wakeGuestInterrupts,
        private readonly \Closure $runPortCallback,
        private readonly \Closure $latchLaunchEntry,
        private readonly \Closure $vectorBase,
        private readonly \Closure $runSubroutine,
        private readonly \Closure $activeBridge,
        private readonly int $gayleId,
    ) {
        $this->memoryCopy = new GuestMemoryCopy($memory);
        $this->nameSearch = new GuestNameSearch($memory);
        $this->memoryAvailability = new GuestMemoryAvailability($memory);
        $this->memoryLookup = new GuestMemoryLookup($memory);
        $this->absoluteAllocation = new GuestAbsoluteAllocation($memory);
        $this->allocation = new GuestAllocation($memory);
        $this->deallocation = new GuestDeallocation($memory);
        $this->supervisor = new GuestSupervisor($memory);
    }

    public static function installBridgeCode(InterpreterBus $memory): void
    {
        $code = GuestRequestPortCode::append(GuestWaitIO::code());
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_LIST, "\0")
            . GuestSemaphoreVectors::image(self::TASK_DISABLE_NEST - self::SYS_BASE, self::PERMIT_START);
        $code = GuestSemaphoreVectors::appendObtain($code, self::TASK_DISABLE_NEST - self::SYS_BASE, self::PERMIT_START, self::ADD_TAIL_START);
        $code = str_pad($code, GuestOpenDevice::START, "\0") . GuestOpenDevice::code(
            self::TIMER_NAME,
            self::INPUT_NAME,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            self::PERMIT_START,
        );
        $code = GuestEntryVectors::append($code);
        $code = GuestHandlerVectors::append(
            $code, self::TASK_DISABLE_NEST - self::SYS_BASE, self::ENQUEUE_STUB_START, self::PERMIT_START,
        );
        $code = str_pad($code, GuestTaggedLibrary::START, "\0") . GuestTaggedLibrary::code(
            self::LIBRARY_SUFFIX_ADDRESS,
            self::VERSION_STRINGS,
            self::RETURN_PC + 408,
        );
        $code = GuestSemaphoreVectors::appendRelease(
            $code, self::TASK_DISABLE_NEST - self::SYS_BASE, self::PERMIT_START, self::INIT_SEMAPHORE_START,
        );
        $code = GuestSemaphoreVectors::appendObtainList(
            $code, self::TASK_DISABLE_NEST - self::SYS_BASE, self::PERMIT_START, self::ADD_TAIL_START,
        );
        $code = str_pad($code, GuestQuickVector::START, "\0")
            . GuestQuickVector::code(self::ATTN_FLAGS_OFFSET, self::BAD_QUICK_INTERRUPT_PC);
        $code = str_pad($code, GuestCacheControl::START, "\0") . GuestCacheControl::code(self::ATTN_FLAGS_OFFSET);
        $code = str_pad($code, GuestChildVectors::STATUS, "\0")
            . GuestChildVectors::code(self::THIS_TASK - self::SYS_BASE);
        $code = str_pad($code, GuestRawFormat::START, "\0") . GuestRawFormat::code();
        $code = str_pad($code, GuestTaskPriority::START, "\0") . GuestTaskPriority::code(
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            self::THIS_TASK - self::SYS_BASE,
            GuestTasks::READY_LIST - self::SYS_BASE,
            self::ENQUEUE_STUB_START,
        );
        $code = str_pad($code, GuestTaskCreation::START, "\0") . GuestTaskCreation::code(
            self::THIS_TASK - self::SYS_BASE,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x240,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            GuestTasks::READY_LIST - self::SYS_BASE,
            self::ENQUEUE_STUB_START,
        );
        $code = str_pad($code, GuestTaskRemoval::START, "\0") . GuestTaskRemoval::code(
            self::THIS_TASK - self::SYS_BASE,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            GuestTasks::MEMORY_LIST,
            self::RETURN_PC,
        );
        $code = str_pad($code, GuestTaskCreation::INITIALISE, "\0") . GuestTaskCreation::initialisation(
            self::TASK_SIG_ALLOC - self::SYS_BASE,
            self::TASK_TRAP_ALLOC - self::SYS_BASE,
            self::TASK_TRAP_CODE - self::SYS_BASE,
            self::TASK_EXCEPT_CODE - self::SYS_BASE,
            self::TASK_EXIT_CODE - self::SYS_BASE,
        );
        $code = GuestInterruptVectors::append($code, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::ENQUEUE_STUB_START);
        $code = str_pad($code, GuestInterruptVectors::EXIT, "\0") . GuestInterruptVectors::exitCode(
            self::TASK_DISABLE_NEST - self::SYS_BASE, GuestSchedule::CHECK_CURRENT,
        );
        $code = GuestSemaphoreBidVectors::append($code, self::TASK_DISABLE_NEST - self::SYS_BASE, self::ADD_TAIL_START, self::PERMIT_START);
        $code = str_pad($code, GuestSchedule::START, "\0") . GuestSchedule::code(
            self::THIS_TASK - self::SYS_BASE, self::SYS_FLAGS - self::SYS_BASE, GuestTasks::READY_LIST - self::SYS_BASE,
        );
        $code = str_pad($code, GuestSchedule::RESCHEDULE, "\0") . GuestSchedule::rescheduleCode(
            self::SYS_FLAGS - self::SYS_BASE, self::TASK_DISABLE_NEST - self::SYS_BASE,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::PERMIT_CALL_SUPERVISOR,
        );
        $code = str_pad($code, GuestSchedule::REQUEUE, "\0") . GuestSchedule::requeueCode(
            GuestTasks::READY_LIST - self::SYS_BASE, self::ENQUEUE_STUB_START, 2 - self::SWITCH_OFFSET,
        );
        $code = str_pad($code, GuestSupervisorVectors::BASELINE, "\0")
            . GuestSupervisorVectors::code(self::RETURN_PC + self::SUPERVISOR_RETURN_OFFSET);
        $code = str_pad($code, GuestAddMemList::START, "\0") . GuestAddMemList::code(
            self::MEM_LIST_OFFSET, self::TASK_DISABLE_NEST - self::SYS_BASE, self::ENQUEUE_STUB_START, self::PERMIT_START,
        );
        $code = str_pad($code, GuestPoolLifecycle::CREATE, "\0") . GuestPoolLifecycle::code();
        $code = str_pad($code, GuestPoolBacking::GROW_LARGE, "\0") . GuestPoolBacking::code(
            self::POOL_LINK_LARGE,
            self::POOL_LINK_SMALL,
            GuestMemoryClear::RESTORE_POOL,
            self::RETURN_PC + 186,
            self::POOL_CHECK_ALLOCATION,
            GuestDeallocation::ENTRY_PC,
        );
        $code = str_pad($code, GuestSwitch::START, "\0") . GuestSwitch::code(self::INTERRUPT_DISABLE_NEST - self::SYS_BASE);
        $code = str_pad($code, GuestSwitch::PUBLISH, "\0") . GuestSwitch::publication(
            self::THIS_TASK - self::SYS_BASE, self::LAUNCH_POINT - self::SYS_BASE, self::RETURN_PC,
        );
        $code = str_pad($code, GuestDispatch::START, "\0") . GuestDispatch::code(
            self::LAUNCH_POINT - self::SYS_BASE, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            GuestTasks::READY_LIST - self::SYS_BASE, self::RETURN_PC,
        );
        $code = str_pad($code, GuestDispatch::SELECTED, "\0") . GuestDispatch::selected(
            self::THIS_TASK - self::SYS_BASE, self::QUANTUM - self::SYS_BASE,
            self::QUANTUM_REMAINING - self::SYS_BASE, self::SYS_FLAGS - self::SYS_BASE,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::DISPATCH_COUNT - self::SYS_BASE, self::RETURN_PC,
        );
        $code = str_pad($code, GuestDispatch::UNLINK_READY, "\0") . GuestDispatch::unlinkReady(self::RETURN_PC);
        $code = str_pad($code, GuestDispatch::IDLE, "\0") . GuestDispatch::idle(
            self::IDLE_COUNT - self::SYS_BASE, self::SYS_FLAGS - self::SYS_BASE, self::RETURN_PC,
        );
        $code = str_pad($code, GuestAlertVectors::START, "\0") . GuestAlertVectors::code(
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::LAST_ALERT - self::SYS_BASE,
            self::ALERT_TIMEOUT - self::SYS_BASE, self::INTUITION_TAG, self::TIMED_DISPLAY_ALERT,
        );
        $code = str_pad($code, GuestExceptionReturn::START, "\0") . GuestExceptionReturn::code(
            self::LAUNCH_POINT - self::SYS_BASE, self::ATTN_FLAGS_OFFSET, self::THIS_TASK - self::SYS_BASE,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::RETURN_PC,
        );
        $code = str_pad($code, GuestExceptionReturn::SAVED_ENTRY, "\0") . GuestExceptionReturn::entry(
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::ATTN_FLAGS_OFFSET, self::TASK_EXCEPTION_RETURN_PC,
        );
        $code = str_pad($code, GuestExceptionReturn::SELECT, "\0") . GuestExceptionReturn::select(
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, self::RETURN_PC,
        );
        $code = str_pad($code, GuestColdReboot::START, "\0") . GuestColdReboot::code(
            self::RETURN_PC + self::COLD_REBOOT_ENTRY_OFFSET, 648, self::SUPERVISOR_OFFSET,
        );
        $code = str_pad($code, self::DEBUG_SAVE_START, "\0") . pack('n*', 0x2F0D, 0x4E71, 0x2A5F, 0x4E71);
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_DESTINATION, "\0")
            . GuestSemaphoreVectors::destinationRead();
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_CURSOR, "\0")
            . GuestSemaphoreVectors::cursorRead();
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_OWNER, "\0")
            . GuestSemaphoreVectors::ownerRead();
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_WAITER_FIELD, "\0")
            . GuestSemaphoreVectors::candidateReads();
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_SHARED_BID_RESULT, "\0")
            . GuestSemaphoreVectors::bidResultStores();
        $code = str_pad($code, GuestSemaphoreVectors::RELEASE_TASK_OWNER, "\0")
            . GuestSemaphoreVectors::lockGrantStores();
        $code = str_pad($code, GuestExceptionReturn::AFTER_USER, "\0") . GuestExceptionReturn::afterUser(
            self::RETURN_PC + self::TASK_EXCEPTION_SUPERVISOR_OFFSET, self::SUPERVISOR_OFFSET,
        );
        $code = str_pad($code, GuestExceptionReturn::RETURN_BASELINE, "\0") . GuestExceptionReturn::supervisorReturnFrame(
            self::RETURN_PC + self::INTERRUPT_CALL_RETURN_OFFSET,
        );
        $code = str_pad($code, GuestAlertVectors::PUBLISH, "\0") . GuestAlertVectors::publication(self::LAST_ALERT - self::SYS_BASE);
        $code = str_pad($code, GuestAlertVectors::SAVE_ALERT, "\0") . GuestAlertVectors::saveAlert(self::ALERT_IN_PROGRESS);
        $code = str_pad($code, GuestAlertVectors::SAVE_TASK, "\0") . GuestAlertVectors::saveTask(self::THIS_TASK - self::SYS_BASE);
        $code = str_pad($code, GuestMemoryLookup::FREE_ENTRY, "\0") . GuestMemoryLookup::freeCode(
            self::MEM_LIST_OFFSET, self::TASK_DISABLE_NEST - self::SYS_BASE, self::RETURN_PC + self::PERMIT_OFFSET, self::ALERT_OFFSET,
        );
        $code = str_pad($code, GuestMemoryLookup::ABSOLUTE_ENTRY, "\0") . GuestMemoryLookup::absoluteCode(
            self::MEM_LIST_OFFSET, self::TASK_DISABLE_NEST - self::SYS_BASE,
        );
        $code = GuestAllocationSearch::append(
            $code, self::MEM_LIST_OFFSET, self::TASK_DISABLE_NEST - self::SYS_BASE, self::THIS_TASK - self::SYS_BASE,
            self::RETURN_PC + self::PERMIT_OFFSET,
        );
        $memory->installBridgeCode($code, [
            GuestAllocationSearch::RECOVERY_READY,
            GuestAllocationSearch::RECOVERY_BEGUN,
            GuestAllocationSearch::RECOVERY_PIN,
            GuestAllocationSearch::RECOVERY_UNPIN,
            GuestAllocationSearch::RECOVERY_COMPLETE,
            GuestAllocationSearch::AFTER_PERMIT,
            GuestMemoryLookup::FREE_SCAN,
            GuestMemoryLookup::ABSOLUTE_SAVE_LENGTH,
            GuestMemoryLookup::ABSOLUTE_SCAN,
            GuestAlertVectors::VALIDATE_BASE,
            GuestAlertVectors::TASK_STORED,
            GuestAlertVectors::STACK_PROBED,
            GuestExceptionReturn::RETURN_BASELINE_READY,
            GuestExceptionReturn::RETURN_EXTENDED_READY,
            self::DEBUG_SAVED,
            self::DEBUG_RESTORED,
            GuestExceptionReturn::DISCARD_FRAME,
            GuestExceptionReturn::TRACK_EXTENDED,
            GuestExceptionReturn::TRACK_BASELINE,
            GuestAlertVectors::ACCEPT,
            GuestAlertVectors::ENABLE,
            GuestAlertVectors::BANNER,
            GuestAlertVectors::VALIDATE_DISPLAY,
            GuestAlertVectors::CLEARED,
            GuestWaitIO::COMPLETE_QUICK,
            GuestWaitIO::PORT_READY,
            GuestWaitIO::UNLINK,
            GuestWaitIO::UNLINKED,
            GuestWaitIO::PIN_DRIVER,
            GuestWaitIO::UNPIN_DRIVER,
            GuestRawFormat::SELECT,
            GuestSchedule::CHECK_CURRENT,
            GuestSchedule::MASK_INTERRUPTS,
            GuestSchedule::READY,
            GuestSchedule::EXCEPTION,
            GuestSchedule::REQUEUE_LINKED,
            GuestSwitch::SELECT_FRAME,
            GuestSwitch::CAPTURE_NESTING,
            GuestSwitch::FRAME_SAVED,
            GuestSwitch::NESTING_RESET,
            GuestDispatch::HANDOFF,
            GuestSupervisorVectors::BASELINE_READY,
            GuestSupervisorVectors::EXTENDED_READY,
            GuestAddMemList::PREPARED,
            GuestAddMemList::REGISTERED,
            GuestPoolLifecycle::SHARE,
            GuestPoolLifecycle::FORGET_BACKING,
            GuestPoolLifecycle::FORGET_POOL,
            GuestPoolBacking::DEALLOCATED,
            GuestSemaphoreBidVectors::GRANTED,
            GuestSemaphoreBidVectors::QUEUE_BID,
            GuestSemaphoreBidVectors::VACATE_RETAIN,
            GuestSemaphoreBidVectors::VACATE_RELEASE,
            GuestSemaphoreBidVectors::VACATE_REPLY,
            GuestSemaphoreBidVectors::VACATE_DONE,
            GuestTaskPriority::START,
            GuestTaskPriority::SYNC_PRIORITY,
            GuestTaskPriority::UNMASK,
            GuestTaskCreation::MASK,
            GuestTaskCreation::REGISTER,
            GuestTaskCreation::PUBLISH,
            GuestTaskCreation::UNMASK,
            GuestTaskCreation::DISPATCH,
            GuestTaskRemoval::DETACH_EXTENSION,
            GuestTaskRemoval::SHARE_MEMORY,
            GuestTaskRemoval::UNLINK,
            GuestTaskRemoval::UNMASK,
            GuestInterruptVectors::SET_PUBLISHED,
            GuestInterruptVectors::ADDED,
            GuestInterruptVectors::UNLINK,
            GuestInterruptVectors::UNLINKED,
            GuestInterruptVectors::CAUSE_QUEUED,
            GuestQuickVector::PUBLISHED,
            GuestCacheControl::APPLY,
            GuestHandlerVectors::ADDED,
            GuestHandlerVectors::UNLINK,
            GuestHandlerVectors::UNLINKED,
            GuestOpenDevice::PIN_DRIVER,
            GuestOpenDevice::COMPLETE,
            GuestRequestPortCode::UNTRACK_REQUEST,
            GuestRequestPortCode::BIND_PORT,
            GuestRequestPortCode::VALIDATE_ORIGINAL_PORT,
            GuestRequestPortCode::VALIDATE_DELETE_TARGET,
            GuestRequestPortCode::UNBIND_PORT,
            GuestSemaphoreVectors::REQUEST_LINKED,
            GuestSemaphoreVectors::RELEASE_HANDOFF,
            GuestSemaphoreVectors::RELEASE_UNDERFLOW,
            GuestSemaphoreVectors::OBTAIN_LIST_START,
            GuestSemaphoreVectors::OBTAIN_LIST_PENDING,
            GuestSemaphoreVectors::OBTAIN_LIST_ACQUIRED,
            GuestSemaphoreVectors::OBTAIN_LIST_FINISH,
        ]);
    }

    /** @param array<string, int> $registers */
    public function callBridgeCode(int $offset, array &$registers): void
    {
        match ($offset) {
            GuestAllocationSearch::RECOVERY_READY => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAllocationSearch::RECOVERY_WALK),
            GuestAllocationSearch::RECOVERY_BEGUN => $this->memoryHandlers->trackPass($this->task, $registers['a6'] ?? 0),
            GuestAllocationSearch::RECOVERY_PIN => $this->memoryHandlerPins[] = $this->memoryHandlers->retain($registers['a2'] ?? 0),
            GuestAllocationSearch::RECOVERY_UNPIN => $this->unpinAllocationHandler(),
            GuestAllocationSearch::RECOVERY_COMPLETE => $this->memoryHandlers->completePass($this->task, $registers['a6'] ?? 0),
            GuestAllocationSearch::AFTER_PERMIT => $this->finishSelectedAllocation($registers),
            GuestMemoryLookup::FREE_SCAN => $this->memoryLookup->startFreeMem($registers),
            GuestMemoryLookup::ABSOLUTE_SAVE_LENGTH => $this->absoluteAllocation->rememberLength($registers['a7'] ?? 0, $registers['d0'] ?? 0),
            GuestMemoryLookup::ABSOLUTE_SCAN => $this->memoryLookup->startAllocAbs($registers),
            GuestWaitIO::COMPLETE_QUICK => $this->finishQuickIO($registers['a1'] ?? 0),
            GuestWaitIO::PORT_READY => $this->prepareWaitIOPort($registers['a2'] ?? 0, $registers['a0'] ?? 0),
            GuestWaitIO::UNLINK => $this->listRemovals[$registers['a7'] ?? 0] = $registers['a1'] ?? 0,
            GuestWaitIO::UNLINKED => $this->finishWaitIODequeue($registers['a7'] ?? 0),
            GuestTaskPriority::START, GuestTaskRemoval::UNLINK, GuestTaskCreation::MASK => $this->maskInlineInterrupts($registers),
            GuestTaskPriority::SYNC_PRIORITY => $this->syncGuestTaskPriority($registers),
            GuestTaskPriority::UNMASK, GuestTaskRemoval::UNMASK, GuestTaskCreation::UNMASK => $this->unmaskInlineInterrupts($registers),
            GuestTaskCreation::REGISTER => $this->queueGuestTask($registers),
            GuestTaskCreation::PUBLISH => $this->tasks->finishNewTaskInsertion(
                $registers['a1'] ?? 0,
                ($registers['a6'] ?? self::SYS_BASE) === self::SYS_BASE,
            ),
            GuestTaskCreation::DISPATCH => $this->permitGuestDispatch(),
            GuestTaskRemoval::DETACH_EXTENSION => $this->tasks->detachExtension($registers['d3'] ?? 0),
            GuestTaskRemoval::SHARE_MEMORY => $this->allocations->shareEntries($this->tasks->memoryEntries($registers['a1'] ?? 0)),
            GuestInterruptVectors::SET_PUBLISHED => $this->guestInterrupts->publishVector($registers['a0'] ?? 0, $this->image),
            GuestInterruptVectors::ADDED => $this->guestInterrupts->publishServer($registers['a1'] ?? 0, $this->image),
            GuestInterruptVectors::UNLINK => $this->listRemovals[$registers['a7'] ?? 0] = (($registers['a1'] ?? 0) - 4) & 0xFFFFFFFF,
            GuestInterruptVectors::UNLINKED => $this->finishInterruptServerRemoval($registers['a7'] ?? 0),
            GuestInterruptVectors::CAUSE_QUEUED => $this->guestInterrupts->publishSoftwareInterrupt(
                $registers['d0'] ?? 0, $registers['a1'] ?? 0, $this->image, $this->exec->interrupts->nextSequence(),
            ),
            GuestWaitIO::PIN_DRIVER => $this->pinBeginIODriver($registers['a1'] ?? 0, $registers['a6'] ?? 0),
            GuestWaitIO::UNPIN_DRIVER => $this->finishModuleCall(closeLibrary: false),
            GuestRawFormat::SELECT => GuestRawFormat::select($this->memory, $registers),
            GuestSchedule::CHECK_CURRENT => ($registers['a6'] ?? 0) === self::SYS_BASE ? $this->tasks->publishReadyHead() : null,
            GuestSchedule::MASK_INTERRUPTS => $registers = array_replace($registers, ['sr' => GuestSupervisor::SUPERVISOR | 7, 'ccr' => 0]),
            GuestSupervisorVectors::BASELINE_READY, GuestSupervisorVectors::EXTENDED_READY => $this->supervisor->trackFrame(
                $registers['a7'] ?? 0,
                $offset === GuestSupervisorVectors::EXTENDED_READY,
            ),
            GuestAddMemList::PREPARED => $this->registerPreparedMemoryList($registers['a1'] ?? 0),
            GuestAddMemList::REGISTERED => $this->completeMemoryListRegistration(),
            GuestPoolLifecycle::SHARE => $this->allocations->share($registers['a0'] ?? 0),
            GuestPoolLifecycle::FORGET_BACKING => $this->pools->forgetBacking($registers['a1'] ?? 0),
            GuestPoolLifecycle::FORGET_POOL => $this->pools->forgetPool($registers['a1'] ?? 0),
            GuestPoolBacking::DEALLOCATED => $this->completeSmallPooledDeallocation($registers),
            GuestSchedule::READY, GuestSchedule::EXCEPTION => $this->beginScheduleRequeue($registers, $offset === GuestSchedule::EXCEPTION),
            GuestSchedule::REQUEUE_LINKED => $this->recordScheduleRequeue($registers),
            GuestSwitch::SELECT_FRAME => $this->selectSwitchFrame($registers),
            GuestSwitch::CAPTURE_NESTING => $this->pendingSwitchReset = [
                'nest' => $this->nestingWord(), 'master' => $this->guestInterrupts->preserveMasterState(),
            ],
            GuestSwitch::FRAME_SAVED => $this->preparedSwitchFrame = [
                'frame' => $registers['a5'] ?? 0, 'base' => $registers['a6'] ?? 0, 'd0' => $registers['d0'] ?? 0,
            ],
            GuestSwitch::NESTING_RESET => null,
            GuestDispatch::HANDOFF => $this->finishDispatch($registers),
            self::DEBUG_SAVED => $this->continueEnterDebug($registers),
            self::DEBUG_RESTORED => $this->debug($registers),
            GuestExceptionReturn::DISCARD_FRAME => $this->discardTaskExceptionFrame($registers),
            GuestExceptionReturn::RETURN_BASELINE_READY, GuestExceptionReturn::RETURN_EXTENDED_READY
                => $this->trackTaskExceptionReturnFrame($registers, $offset === GuestExceptionReturn::RETURN_EXTENDED_READY),
            GuestExceptionReturn::TRACK_EXTENDED, GuestExceptionReturn::TRACK_BASELINE => $this->supervisor->trackFrame(
                $registers['a7'] ?? 0, $offset === GuestExceptionReturn::TRACK_EXTENDED,
            ),
            GuestAlertVectors::ACCEPT => $this->acceptAlert($registers),
            GuestAlertVectors::VALIDATE_BASE => $this->validateAlertBase($registers),
            GuestAlertVectors::TASK_STORED => $this->activeAlert = [
                'number' => $registers['d7'] ?? 0,
                'taskAddress' => $registers['a5'] ?? 0,
            ],
            GuestAlertVectors::STACK_PROBED => $this->finishAlertTaskRecord($registers),
            GuestAlertVectors::ENABLE => $this->enableAlertInterrupts($registers),
            GuestAlertVectors::BANNER => $this->selectAlertBanner($registers),
            GuestAlertVectors::VALIDATE_DISPLAY => $this->validateAlertDisplay($registers),
            GuestAlertVectors::CLEARED => $this->activeAlert = null,
            GuestSemaphoreBidVectors::GRANTED => $this->recordProcureGrant($registers),
            GuestSemaphoreBidVectors::QUEUE_BID => $this->discoverBidReplyPort($registers['a1'] ?? 0),
            GuestSemaphoreBidVectors::VACATE_RETAIN => $this->retainVacatedBid($registers['a7'] ?? 0, $registers['a1'] ?? 0),
            GuestSemaphoreBidVectors::VACATE_RELEASE, GuestSemaphoreBidVectors::VACATE_REPLY
                => ($this->vacatingSemaphoreBids[$registers['a7'] ?? 0] ?? null)?->discardSemaphoreState(),
            GuestSemaphoreBidVectors::VACATE_DONE => $this->finishVacatedBid($registers['a7'] ?? 0),
            GuestQuickVector::PUBLISHED => $this->guestInterrupts->pinQuickVectorEntry($registers['a0'] ?? 0, $this->image),
            GuestCacheControl::APPLY => $this->applyGuestCacheControl($registers),
            GuestHandlerVectors::ADDED => $this->memoryHandlers->publishLinked($registers['a1'] ?? 0, $this->image),
            GuestHandlerVectors::UNLINK => $this->listRemovals[$registers['a7'] ?? 0] = $registers['a1'] ?? 0,
            GuestHandlerVectors::UNLINKED => $this->finishMemoryHandlerRemoval($registers['a7'] ?? 0),
            GuestOpenDevice::PIN_DRIVER => $this->pinOpeningDevice($registers['a6'] ?? 0),
            GuestOpenDevice::COMPLETE => $this->recordDeviceOpen($registers['a2'] ?? 0, $registers['d0'] ?? 0),
            GuestRequestPortCode::UNTRACK_REQUEST => $this->untrackDeletedIORequest($registers['a0'] ?? 0),
            GuestRequestPortCode::BIND_PORT => $this->bindCreatedMsgPort($registers['a0'] ?? 0, $registers['d0'] ?? 0),
            GuestRequestPortCode::VALIDATE_ORIGINAL_PORT => $this->deletableMsgPort($registers['a0'] ?? 0)
                ?? throw new \LogicException('DeleteMsgPort needs a port created by this guest'),
            GuestRequestPortCode::VALIDATE_DELETE_TARGET => $this->deletableMsgPort($registers['a1'] ?? 0),
            GuestRequestPortCode::UNBIND_PORT => $this->unbindDeletedMsgPort($registers['a1'] ?? 0),
            GuestSemaphoreVectors::REQUEST_LINKED => $this->awaitGuestSemaphore($registers),
            GuestSemaphoreVectors::RELEASE_HANDOFF => $this->handOffGuestSemaphoreRelease($registers),
            GuestSemaphoreVectors::RELEASE_UNDERFLOW => $this->recoverGuestSemaphoreRelease($registers),
            GuestSemaphoreVectors::OBTAIN_LIST_START => $this->obtainingSemaphoreLists[] = ['locked' => [], 'pending' => []],
            GuestSemaphoreVectors::OBTAIN_LIST_PENDING => $this->rememberGuestListRequest($registers['a1'] ?? 0),
            GuestSemaphoreVectors::OBTAIN_LIST_ACQUIRED => $this->rememberGuestListHold($registers['a1'] ?? 0),
            GuestSemaphoreVectors::OBTAIN_LIST_FINISH => $this->awaitGuestSemaphoreList($registers),
            default => throw new \LogicException('Unrecognised guest bridge call'),
        };
    }

    public static function install(Memory $memory, bool $quickInterrupts = false): void
    {
        $memory->writeLong(4, self::SYS_BASE);
        $memory->writeByte(self::SYS_BASE + 8, 9); // lib_Node.ln_Type = NT_LIBRARY
        $memory->writeByte(self::SYS_BASE + 9, -100); // lib_Node.ln_Pri
        $memory->writeLong(self::SYS_BASE + 10, self::LIB_NAME);
        $memory->writeByte(self::SYS_BASE + 14, 6); // LIBF_SUMUSED | LIBF_CHANGED
        $memory->writeWord(self::SYS_BASE + 16, ExecVectors::LAST); // lib_NegSize
        $memory->writeWord(self::SYS_BASE + 18, 0x300); // lib_PosSize
        $memory->writeWord(self::SYS_BASE + 20, self::VERSION); // lib_Version
        $memory->writeLong(self::SYS_BASE + 24, self::LIB_ID_STRING); // lib_IdString
        $memory->writeWord(self::SYS_BASE + self::LIB_OPEN_COUNT, 1);
        $memory->writeLong(self::SYS_BASE + self::CHK_BASE_OFFSET, ~self::SYS_BASE & 0xFFFFFFFF);
        $memory->writeWord(self::QUANTUM, self::DEFAULT_QUANTUM_TICKS);
        $memory->writeWord(self::QUANTUM_REMAINING, self::DEFAULT_QUANTUM_TICKS);
        $memory->writeWord(self::INTERRUPT_DISABLE_NEST, 0xFFFF);
        $memory->writeLong(self::TASK_TRAP_CODE, self::DEFAULT_TRAP_PC);
        $memory->writeLong(self::TASK_EXCEPT_CODE, self::DEFAULT_TRAP_PC);
        $memory->writeLong(self::TASK_EXIT_CODE, self::DEFAULT_TASK_EXIT_PC);
        $memory->writeLong(self::TASK_SIG_ALLOC, Task::DEFAULT_SIGNAL_ALLOCATION);
        $memory->writeWord(self::TASK_TRAP_ALLOC, 0x8000);
        $memory->writeLong(self::LAST_ALERT, -1);
        $memory->writeLong(self::LAUNCH_POINT, self::LAUNCH_PC);
        $memory->writeLong(self::ALERT_TIMEOUT, self::DEFAULT_ALERT_TIMEOUT);
        $memory->writeLong(self::SYS_BASE + 0x36, GuestInterrupts::STACK_TOP);
        $memory->writeLong(self::SYS_BASE + 0x3A, GuestInterrupts::STACK_LOWER);
        if ($quickInterrupts) {
            $memory->writeWord(self::SYS_BASE + self::ATTN_FLAGS_OFFSET, self::ATTN_68010);
        }
        self::updateStaticExecChecksum($memory);
        $memory->write(self::LIB_NAME, 'exec' . self::LIBRARY_SUFFIX . "\0");
        $memory->write(self::VERSION_STRINGS, "\0" . implode("\0", self::VERSION_TEXT) . "\0");
        $memory->write(self::LIB_ID_STRING, 'exec.library ' . self::VERSION . ".0 (PHPExec)\r\n\0");
        $memory->write(self::TIMER_NAME, "timer.device\0");
        $memory->write(self::INPUT_NAME, "input.device\0");
        $memory->installMemList(self::MEM_LIST);
        GuestMemoryCopy::install($memory);
        GuestNameSearch::install($memory);
        GuestMemoryAvailability::install($memory, self::MEM_LIST_OFFSET, self::TASK_DISABLE_NEST - self::SYS_BASE, self::RETURN_PC + self::PERMIT_OFFSET);
        GuestMemoryLookup::install($memory, self::MEM_LIST_OFFSET, self::TASK_DISABLE_NEST - self::SYS_BASE, self::RETURN_PC + self::PERMIT_OFFSET);
        GuestAbsoluteAllocation::install($memory);
        GuestAllocation::install($memory);
        GuestAllocationSearch::install($memory);
        GuestMemoryClear::install($memory);
        $memory->write(self::POOL_INIT_PUDDLE, pack(
            'n*',
            0x222A, 12, 0x3741, GuestMemoryHeader::ATTRIBUTES,
            0x41EB, GuestPools::SMALL_NODE_HEADER,
            0x7207, 0x4681, 0x2008, 0xC280, 0x2041, // Align the free cursor before fetching the puddle size.
            0x202A, 16, 0x4EF8, self::POOL_INIT_SMALL_REST,
        ));
        $memory->write(self::POOL_LINK_SMALL, pack('H*', '2010208948d10101204021490004'));
        $memory->write(self::POOL_ALLOC_SAVE_FRAME, pack('nn', 0x48E7, 0x3030)); // MOVEM.L D2/D3/A2/A3,-(A7)
        $memory->write(self::INIT_CODE_SAVE_FRAME, pack('nn', 0x48E7, 0x3020)); // MOVEM.L D2/D3/A2,-(A7)
        $memory->write(self::INIT_CODE_RESTORE_FRAME, pack('nnn', 0x4CDF, 0x040C, 0x4E75)); // MOVEM.L (A7)+,D2/D3/A2; RTS
        $memory->write(self::INIT_CODE_LOAD_TABLE, pack('H*', '246e012c14001601201a'));
        $memory->write(self::ENQUEUE_STUB_START, pack('H*', '122900092010204020104e71b22800094e712028000421490004228823400004204020894e75'));
        $memory->write(self::REM_HEAD_START, pack('H*', '225020114e712080c189234800044e754e75'));
        $memory->write(self::REM_TAIL_START, pack('H*', '22680008202900044e7121400008c189228858914e754e75'));
        $memory->write(self::REMOVE_START, pack('n*', 0x2051, 0x4E71, 0x2251, 0x2288, 0x2149, 4, 0x4E71, 0x4E75));
        $memory->write(self::STACK_SWAP_START, pack(
            'H*',
            '226e01144e712029003e23680004003e214000042029003a2350003a2080'
            . '236800080036225022bcbad1bad322680008201f214f000823002e494e714e75',
        ));
        $memory->write(self::SIGNAL_ALLOC_START, pack('H*', '226e0114222900124e71234100124e71c3a9001ac3a9001ec3a900164e75'));
        $memory->write(self::FREE_SIGNAL_START, pack('H*', '226e0114222900124e71234100124e75'));
        $memory->write(self::ALLOC_TRAP_START, pack(
            'H*',
            '226e01146100000e4e71226e0114610000044e7108290003000e670a2069'
            . '0022322800284e75322900224e7508290003000e670a2069002231410028'
            . '4e75334100224e75',
        ));
        $memory->write(self::SET_SIGNAL_START, pack(
            'H*',
            '226e011441e9001a6008226e011441e9001ec08146814e712f10c2908280'
            . '20812029001a2229001ec280670808e90005000e4e714e71',
        ));
        $memory->write(self::POST_SIGNAL_RETURN, pack('n*', 0x201F, 0x4E75, 0x201F, 0x4E71));
        $memory->write(self::SIGNAL_START, pack(
            'H*',
            '41e9001a4e712f1081902229001ec280670808e90005000e4e710c290004'
            . '000f6608c0a9001667024e714e71',
        ));
        $memory->write(self::SIGNAL_READY_ATTENTION, pack('H*', '08ee000701244e71b3ee01964e71'));
        $memory->write(self::SIGNAL_UNLINK, pack('n*', 0x2009, 0x2059, 0x2251, 0x2288, 0x2149, 4, 0x2240, 0x4E71));
        $memory->write(self::SIGNAL_ENQUEUE, pack('nnnNn', 0x41EE, 0x0196, 0x4EB9, self::ENQUEUE_STUB_START, 0x4E71));
        $memory->write(self::DISABLE_UPDATE_NEST, pack('nnn', 0x522E, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, 0x4E75));
        $memory->write(self::ENABLE_UPDATE_NEST, pack('nnnn', 0x532E, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, 0x4E71, 0x4E75));
        $memory->write(self::PERMIT_START, pack(
            'n*',
            0x532E,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x6C0C, // Return while tasks remain forbidden.
            0x4A2E,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x6C06, // Return while interrupts remain disabled.
            0x4A6E,
            self::SYS_FLAGS - self::SYS_BASE,
            0x6B02,
            0x4E75, // Return unless scheduling attention is pending.
            0x2F0D, // Save A5 before calling Supervisor.
            0x4BF8,
            self::PERMIT_USER_SCHEDULE,
            0x4E71,
            0x4EAE,
            -self::SUPERVISOR_OFFSET,
            0x2A5F,
            0x4E71,
            0x4E75,
            0x0817,
            5,
            0x6604, // A caller already in supervisor mode leaves attention pending.
            0x4EEE,
            -self::SCHEDULE_OFFSET,
            0x4E73,
        ));
        $memory->write(self::WAIT_START, pack('H*', '226e0114234000164e71c0a9001a670cb1a9001a4a2e01264e714e75522e01274e71'));
        $memory->write(self::WAIT_SUPERVISOR_CALL, pack('n*', 0x4EAE, -self::SUPERVISOR_OFFSET, 0x4EF8, self::RETURN_PC));
        $memory->write(self::WAIT_SAVE_NEST, pack(
            'nnnnnn',
            0x122E,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x1D7C,
            0x00FF,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x4E71,
        ));
        $memory->write(self::WAIT_RESTORE_NEST, pack(
            'n*',
            0x1D41,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x2029,
            GuestTasks::SIG_WAIT,
            0xC0A9,
            GuestTasks::SIG_RECVD,
            0x4E71,
            0x532E,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x4E71,
        ));
        $memory->write(self::WAIT_LINK, pack(
            'n*',
            0x137C,
            4,
            15, // Mark the current task Waiting.
            0x41EE,
            GuestTasks::WAIT_LIST - self::SYS_BASE + 4, // Select the tail sentinel.
            0x2028,
            4,
            0x2149,
            4, // Read the previous tail and publish the new tail.
            0xC188,
            0x48D1,
            0x0101, // Arrange and store both node links.
            0x2089,
            0x4E71, // Link the predecessor and park the task.
        ));
        $memory->write(self::INIT_CODE_TEST_VERSION, pack('H*', 'b629000b'));
        $memory->write(self::INIT_CODE_READ_FLAGS, pack('H*', '1029000ac002'));
        $memory->write(self::INIT_CODE_CLEAR_LINK, pack('H*', '0880001f2440'));
        $memory->write(self::INIT_CODE_CALL_RESIDENT, pack(
            'n*',
            0x7200, // A resident initialized by InitCode has no segment list.
            0x4EAE, -102,
            0x4EF8, self::INIT_CODE_READ_CELL,
        ));
        $memory->write(self::INIT_RESIDENT_TEST_FLAGS, pack('H*', '08290007000a4e7122690016428020414ed1'));
        $memory->write(self::INIT_RESIDENT_AUTO_SAVE, pack('H*', '48e74060226900164cd1030195ca4e71'));
        $memory->write(self::INIT_RESIDENT_AUTO_RESTORE, pack('H*', '4cdf05022f004e7122401368000c00082368000e000a137c0006000e1368000b00152368001200182f08206800162028000c4e71201f4e75'));
        $memory->write(self::INIT_RESIDENT_AUTO_STORE_RESULT, pack('H*', '2f400004205f20174e7122401028000c4e71'));
        $memory->write(self::INIT_RESIDENT_MAKE_LIBRARY_CALL, pack(
            'n*',
            0x4EAE, -84, 0x4EF8, self::INIT_RESIDENT_AUTO_RESTORE,
        ));
        $memory->write(self::INIT_RESIDENT_DELAYED_CALL, pack(
            'n*',
            // Put the library base in D0 and pass the segment list in A0.
            0xC189, 0x2041, 0x4E91, 0x4EF8, self::INIT_RESIDENT_AUTO_STORE_RESULT,
            0x4EAE, -432, 0x600A,
            0x4EAE, -396, 0x6004,
            0x4EAE, -486, 0x4EF8, self::INIT_RESIDENT_AUTO_RETURN,
        ));
        $memory->write(self::MAKE_LIBRARY_WRITE_NEGSIZE, pack('H*', '37430010374200124e71'));
        $memory->write(self::MAKE_LIBRARY_TEST_TABLE, pack('H*', 'b0534e71b05b4e71b09b4e71'));
        $memory->write(self::MAKE_LIBRARY_TEST_MODE, pack('H*', '0c51ffff4e71'));
        $memory->write(self::MAKE_FUNCTIONS_READ_ABSOLUTE, pack('H*', '22190c81ffffffff4e7132190c41ffff4e7121014e71210b4e71313c4ef94e71313c4ef94e71'));
        $memory->write(self::MAKE_FUNCTIONS_SAVE_A3, pack('H*', '2f0b4e71265f4e75'));
        $memory->write(self::MAKE_FUNCTIONS_CALL_CACHE, pack(
            'n*',
            0x4EAE, 0xFD84, 0x200B, 0x4EF8, self::MAKE_FUNCTIONS_RESTORE_A3,
        ));
        $memory->write(self::MAKE_LIBRARY_SAVE_FRAME, pack('H*', '48e73f304e714cdf0cfc4e75'));
        $memory->write(self::MAKE_LIBRARY_CALL_ALLOC, pack(
            'n*',
            0x4EAE, -198, 0x4E71,
            0x4EAE, -78, 0x4E71,
            0x4EB8, self::MAKE_FUNCTIONS_SAVE_A3, 0x4E71,
        ));
        $memory->write(self::MAKE_LIBRARY_CALL_INIT, pack(
            'n*',
            0x2246, 0x2047, 0x4E91, 0x4EF8, self::MAKE_LIBRARY_RESTORE_FRAME,
        ));
        $memory->write(self::INIT_STRUCT_CLEAR_WORD, pack('H*', '42584e75'));
        $memory->write(self::CLOSE_DEVICE_START, pack(
            'n*',
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x2F0E, 0x2C69, self::IO_DEVICE,
            0x200E, 0x4E71,
            0x6704, 0x4EAE, -GuestModules::CLOSE, 0x4E71,
            0x2C5F, 0x4EF8, self::RETURN_PC + self::PERMIT_OFFSET,
        ));
        $memory->write(self::CHECK_IO_START, pack(
            'n*',
            0x0829, 0, self::IO_FLAGS,
            0x660C,
            0x0C29, 7, 8, // NT_REPLYMSG
            0x6704,
            0x7000, 0x4E75,
            0x2009, 0x4E75,
        ));
        $memory->write(self::CLOSE_LIBRARY_START, pack(
            'n*',
            0x2009, 0x6716, // A null library returns without entering Forbid.
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x2F0E, 0x2C49,
            0x4E71, 0x4EAE, -GuestModules::CLOSE, 0x4E71,
            0x2C5F, 0x4EF8, self::RETURN_PC + self::PERMIT_OFFSET,
            0x4E75,
        ));
        $memory->write(self::EXPUNGE_MODULE_START, pack(
            'n*',
            0x2009,
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x2F0E, 0x2C40,
            0x4E71, 0x4EAE, -GuestModules::EXPUNGE, 0x4E71,
            0x2C5F, 0x4EF8, self::RETURN_PC + self::PERMIT_OFFSET,
        ));
        $memory->write(self::ABORT_IO_START, pack(
            'n*',
            0x2F0E, 0x2C69, self::IO_DEVICE,
            0x4E71, 0x4EAE, -self::IO_ABORT, 0x4E71,
            0x2C5F, 0x4E75,
        ));
        $memory->write(self::SEND_IO_START, pack(
            'n*',
            0x4229, self::IO_FLAGS,
            0x2F0E, 0x2C69, self::IO_DEVICE,
            0x4E71, 0x4EAE, -self::IO_BEGIN, 0x4E71,
            0x2C5F, 0x4E75,
        ));
        $memory->write(self::INIT_STRUCT_READ_COMMAND, pack('H*', '10194e75'));
        $memory->write(self::INIT_STRUCT_READ_BYTE, pack('H*', '12194e7132194e7122194e7110c14e7130c14e7120c14e7110d94e7130d94e71'));
        $memory->write(self::RAW_PUT_SAVE_NEWLINE, pack('H*', '3f004e71301f4e75'));
        $memory->write(self::RAW_PUT_SELECT_START, pack(
            'n*',
            0x0C00, 10,
            0x6604,
            0x700D,
            0x6104, // CR has a real subroutine return above the saved LF.
            0x4EF8, self::RAW_PUT_RESTORE_NEWLINE,
            0x4E71,
            0x4E75,
        ));
        $memory->write(self::PUT_MSG_START, pack(
            'n*',
            0x7005, // NT_MESSAGE
            0x2208,
            0x41E8, GuestPorts::LIST_OFFSET,
            0x33FC, 0x4000, 0x00DF, 0xF09A,
            0x522E, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x1340, 8,
            0x5888, // Select the tail sentinel and read its predecessor.
            0x2028, 4,
            0x2149, 4,
            0xC188,
            0x48D1, 0x0101, // Store successor and predecessor together.
            0x2089,
            0x4E71, // Synchronise the PHP queue after the final link.
            0x2241,
            0x2229, GuestPorts::SIGNAL_TARGET_OFFSET,
            0x6716,
            0x1029, GuestPorts::FLAGS_OFFSET,
            0x0240, 3,
            0x6728,
            0x0C00, 1,
            0x6616,
            0x2241,
            0x4EAE, -self::CAUSE_OFFSET,
            0x532E, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x6C08,
            0x33FC, 0xC000, 0x00DF, 0xF09A,
            0x4E75,
            0x0C00, 2,
            0x67EA,
            0x2041,
            0x4E90,
            0x60E4,
            0x1029, GuestPorts::SIGNAL_BIT_OFFSET,
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x532E, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x6C08,
            0x33FC, 0xC000, 0x00DF, 0xF09A,
            0x2241,
            0x7200,
            0x01C1,
            0x2001,
            0x4EAE, -self::SIGNAL_OFFSET,
            0x4EF8, self::PERMIT_START,
        ));
        $memory->write(self::WAIT_PORT_START, pack(
            'n*',
            0x2268, GuestPorts::LIST_OFFSET,
            0x4A91, // An empty queue starts at its tail sentinel.
            0x4E71,
            0x661C,
            0x1228, GuestPorts::SIGNAL_BIT_OFFSET,
            0x41E8, GuestPorts::LIST_OFFSET,
            0x7000,
            0x03C0,
            0x2F0A,
            0x2448, // Hold the list in A2 across the live Wait vector.
            0x4EAE, -self::WAIT_OFFSET,
            0x2252,
            0x4A91,
            0x67F6, // Retry with the mask Wait returned in D0.
            0x245F,
            0x2009,
            0x4E75,
        ));
        $memory->write(self::REPLY_MSG_START, pack(
            'n*',
            0x7007, // NT_REPLYMSG
            0x2229, 14,
            0x2041,
            0x660A,
            0x137C, 6, 8, // NT_FREEMSG
            0x4E71,
            0x4E75,
            0x4E71,
        ));
        $memory->write(self::GET_MSG_START, pack(
            'n*',
            0x41E8, GuestPorts::LIST_OFFSET,
            0x33FC, 0x4000, 0x00DF, 0xF09A,
            0x522E, self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x4EF8, self::GET_MSG_LINKS,
        ));
        $memory->write(self::GET_MSG_LINKS, pack(
            'n*',
            0x2250,
            0x2011,
            0x6708, // The tail sentinel has no successor.
            0x2080,
            0xC189,
            0x2348, 4,
            0x4E71,
            0x6000 | ((self::ENABLE_UPDATE_NEST - self::GET_MSG_LINKS_END) & 0xFF),
        ));
        $memory->write(self::ADD_PORT_START, pack(
            'n*',
            0x41E9, GuestPorts::LIST_OFFSET,
            0x6116, // Initialise the queue before the protected insertion.
            0x4E71,
            0x41EE, GuestPorts::PUBLIC_LIST - self::SYS_BASE,
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x4E71,
            0x4EB8, self::ENQUEUE_STUB_START,
            0x4E71,
            0x4EF8, self::RETURN_PC + self::PERMIT_OFFSET,
            0x2148, 8, // Tail predecessor.
            0x5888,
            0x4290,
            0x2108, // Head points to the tail sentinel.
            0x4E75,
        ));
        $memory->write(self::ADD_SEMAPHORE_START, pack(
            'n*',
            0x2049, // Pass the semaphore in A0.
            0x2F09,
            0x4EAE, -558,
            0x225F, // Recover the caller's saved A1.
            0x41EE, GuestSemaphores::PUBLIC_LIST - self::SYS_BASE,
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x4E71,
            0x4EB8, self::ENQUEUE_STUB_START,
            0x4E71,
            0x4EF8, self::RETURN_PC + self::PERMIT_OFFSET,
        ));
        $memory->write(self::INIT_SEMAPHORE_START, pack(
            'n*',
            0x42A8, GuestSemaphores::OWNER,
            0x4268, GuestSemaphores::NEST_COUNT,
            0x317C, 0xFFFF, GuestSemaphores::QUEUE_COUNT,
            0x117C, 15, 8, // NT_SIGNALSEM
            0x41E8, GuestSemaphores::WAIT_QUEUE,
            0x2148, 8, // The empty queue's tail predecessor.
            0x5888, // Advance to the tail sentinel.
            0x4290,
            0x2108, // Point the head at the tail sentinel.
            0x4E75,
        ));
        foreach ([
            self::OPEN_RESOURCE_START => GuestModules::RESOURCES,
            self::FIND_PORT_START => GuestPorts::PUBLIC_LIST,
            self::FIND_SEMAPHORE_START => GuestSemaphores::PUBLIC_LIST,
        ] as $entry => $list) {
            $memory->write($entry, pack('n*', ...[
                0x41EE,
                $list - self::SYS_BASE,
                0x522E,
                self::TASK_DISABLE_NEST - self::SYS_BASE,
                0x4EB8,
                self::RETURN_PC + self::FIND_NAME_OFFSET,
                ...($list === GuestModules::RESOURCES ? [] : [0x4E71]),
                0x4EF8,
                self::RETURN_PC + self::PERMIT_OFFSET,
            ]));
        }
        $memory->write(self::REMOVE_PUBLIC_START, pack(
            'n*',
            0x522E,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x2051,
            0x4E71, // Record the live node before advancing A1.
            0x2251,
            0x2288,
            0x2149,
            4,
            0x4E71, // Release backing storage after both links have changed.
            0x4EF8,
            self::RETURN_PC + self::PERMIT_OFFSET,
        ));
        foreach ([
            self::ADD_LIBRARY_START => GuestModules::LIBRARIES,
            self::ADD_DEVICE_START => GuestModules::DEVICES,
            self::ADD_RESOURCE_START => GuestModules::RESOURCES,
        ] as $entry => $list) {
            $memory->write($entry, pack('n*', ...[
                0x41EE,
                $list - self::SYS_BASE,
                ...($list === GuestModules::RESOURCES ? [] : [0x6104, 0x4EEE, -self::SUM_LIBRARY_OFFSET]),
                0x522E,
                self::TASK_DISABLE_NEST - self::SYS_BASE,
                0x4E71,
                0x4EB8,
                self::ENQUEUE_STUB_START,
                0x4E71,
                0x4EF8,
                self::RETURN_PC + self::PERMIT_OFFSET,
            ]));
        }
        $memory->write(self::SET_FUNCTION_START, pack(
            'n*',
            0x522E,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x08E9,
            1,
            14, // Mark the library changed.
            0x41F1,
            0x8000, // Index the library by the low word of A0.
            0x2F28,
            2, // Save the old target.
            0x30BC,
            0x4EF9,
            0x2140,
            2,
            0x2F09, // Save the library base across cache clear and Permit.
            0x4EAE,
            -636,
            0x4EB8,
            self::RETURN_PC + self::PERMIT_OFFSET,
            0x225F,
            0x4EAE,
            -self::SUM_LIBRARY_OFFSET,
            0x201F,
            0x4E75,
        ));
        $memory->write(self::SUPER_STATE_MARK_FRAME, pack(
            'n*',
            0x08D7, 5, // Set supervisor mode in the saved status byte.
            0x6604, // A caller already in supervisor mode can take the ordinary exception return.
            0x3017, // Read the updated status word before promoting the user stack.
            0x4E71, // Promote the user stack before reading the attention flags.
            0x4E73,
        ));
        $memory->write(self::SUPER_STATE_READ_ATTENTION, pack(
            'n*',
            0x082E, 0, self::ATTN_FLAGS_OFFSET + 1,
            0x6702,
            0x5480, // Include the format word when the CPU profile has one.
            0x5880, // Complete the saved stack pointer, then return on the user stack.
            0x4E75,
        ));
        $memory->write(self::ALLOC_VEC_START, pack(
            'n*',
            0x4A80, 0x6716,
            0x5880, 0x2F00, // Include and save the size word.
            0x4EAE, -198,
            0x4A80, 0x6708,
            0x2040, 0x2097, // Write the size before advancing the allocation pointer.
            0x5888, 0x2008,
            0x588F, 0x4E75,
        ));
        $memory->write(self::FREE_VEC_START, pack(
            'n*',
            0x2209, 0x6708,
            0x5989, 0x2011, // Retry the read without applying the pointer adjustment again.
            0x4EEE, -210,
            0x4E75,
        ));
        $memory->write(self::OPEN_LIBRARY_START, pack(
            'n*',
            0x2F02, 0x2400,
            0x41EE, GuestModules::LIBRARIES - self::SYS_BASE,
            0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x2F09, 0x4EAE, -self::FIND_NAME_OFFSET,
            0x2257, 0x588F,
            0x4A80, 0x6718,
            0x2040, 0xB468, 20, 0x6EEA, // Skip candidates below the signed minimum version.
            0x2F0E, 0x4E71, // Retain the selected library before entering its open vector.
            0x2C48, 0x4EAE, -GuestModules::OPEN,
            0x4E71,
            0x2C57, 0x588F, 0x2417, 0x588F,
            0x4EF8, self::RETURN_PC + self::PERMIT_OFFSET,
        ));
        $memory->write(self::SUM_KICK_DATA_START, pack(
            'n*',
            // Save the two heads and keep the live pointers clear during the scan.
            0x48E7, 0x3800,
            0x41EE, 0x0222,
            0x4CD0, 0x0018,
            0x4290, 0x5888, 0x4290, 0x5888,
            0x70FF, 0x2403,
            // Follow the memory lists. The count uses word arithmetic.
            0x4A82, 0x671A, 0x2042, 0x2410,
            0x3228, 14, 0xD241, 0x5841, 0x6106, 0x60EC,
            // Advance the checksum cursor only after its operand is read.
            0xD090, 0x5888, 0x51C9, 0xFFFA, 0x4E75,
            // Add tags and use negative entries as links to the next table.
            0x2404, 0x6714, 0x2042, 0x2410, 0x5888,
            0x670C, 0x6B04, 0xD082, 0x60F4, 0x0882, 31, 0x60EC,
            0x48EE, 0x0018, 0x0222, 0x4CDF, 0x001C, 0x4E75,
        ));
        $memory->write(self::SUM_LIBRARY_START, pack(
            'n*',
            0x0829,
            2,
            14,
            0x6602,
            0x4E75, // Libraries without SUMUSED return immediately.
            0x522E,
            self::TASK_DISABLE_NEST - self::SYS_BASE,
            0x08A9,
            1,
            14,
            0x6704,
            0x4269,
            28, // Clear the old checksum if the library changed.
            0x2049,
            0x3029,
            16,
            0xE248,
            0x7200,
            0x6002, // Scan the negative area backwards by words.
            0xD260,
            0x51C8,
            0xFFFC,
            0x3029,
            28,
            0x6712,
            0xB240,
            0x6712,
            0x2F07,
            0x2E3C,
            0x0100,
            0x0003, // A checksum mismatch calls Alert with D7 saved.
            0x4EAE,
            -self::ALERT_OFFSET,
            0x2E1F,
            0x3341,
            28,
            0x4EB8,
            self::RETURN_PC + self::PERMIT_OFFSET,
            0x4E75,
        ));
        $memory->write(self::USER_STATE_START, pack('nn', 0x205F, 0x4ED0)); // Pop the continuation, then jump via A0.
        $memory->write(self::SET_SR_START, pack(
            'n*',
            0x3057, // Read the saved status into A0.
            0xC041, 0x4641, // Split the replacement bits from the bits to keep.
            0xC357, 0x8157, // Apply the two masks to the guest frame.
            0x4E73,
        ));
        $memory->write(self::LIB_CLOSE_COUNT_UPDATE, pack('H*', '536e002070004e75'));
        $memory->write(self::ADD_HEAD_START, pack('H*', '2010208948d101012040214900044e75'));
        $addTail = pack('H*', '58882028000421490004c18848d101012089');
        $memory->write(self::ADD_TAIL_START, $addTail . pack('n', 0x4E75));
        $memory->write(self::POOL_LINK_LARGE, $addTail);
        $memory->write(self::INSERT_START, pack('H*', '200a4e7120124e71204048d104012149000424894e75228a206a0004234800042549000420894e75'));
        $memory->write(self::LIB_OPEN_START, pack('n*', 0x200E, 0x526E, 32, 0x4E75)); // MOVE.L A6,D0; ADDQ.W #1,32(A6); RTS
        $memory->writeWord(self::POOL_READ_HEAD, 0x2612); // MOVE.L (A2),D3
        $memory->writeWord(self::POOL_READ_NEXT, 0x2613); // MOVE.L (A3),D3
        $memory->write(self::POOL_READ_FLAG, pack('nn', 0x4AA8, 8)); // TST.L 8(A0)
        $memory->write(self::POOL_READ_REQUIREMENTS, pack('nn', 0x202A, 12)); // MOVE.L 12(A2),D0
        $memory->writeWord(self::POOL_RETURN, 0x4E75);
        $memory->writeWord(self::POOL_WRITE_LARGE_FLAG, 0x4299); // CLR.L (A1)+
        $memory->write(self::POOL_INIT_SMALL, pack(
            'n*',
            0x700A,
            0x1740,
            8,
            0x1740,
            9,
            0x41F8,
            GuestPools::POOL_NAME,
            0x2748,
            10,
        ));
        $memory->write(self::POOL_INIT_SMALL_REST, pack('H*', '27480010274800142740001c429021400004d1c027480018'));
        $memory->writeWord(self::POOL_FREE_SAVE_A3, 0x2F0B); // MOVE.L A3,-(A7)
        $memory->write(self::POOL_READ_ALLOC_THRESHOLD, pack('nn', 0xB4AA, 20)); // CMP.L 20(A2),D2
        $memory->write(self::POOL_FREE_READ_THRESHOLD, pack('nn', 0xB0A8, 20)); // CMP.L 20(A0),D0
        $memory->writeWord(self::POOL_FREE_READ_HEAD, 0x2210); // MOVE.L (A0),D1
        $memory->writeWord(self::POOL_FREE_READ_NEXT, 0x2213); // MOVE.L (A3),D1
        $memory->write(self::POOL_FREE_READ_FLAG, pack('nn', 0x4AAB, 8)); // TST.L 8(A3)
        $memory->write(self::POOL_FREE_COMPARE_LOWER, pack('nn', 0xB3EB, 20)); // CMPA.L 20(A3),A1
        $memory->write(self::POOL_FREE_COMPARE_UPPER, pack('nn', 0xB3EB, 24)); // CMPA.L 24(A3),A1
        $memory->writeWord(self::POOL_FREE_READ_SUCCESSOR, 0x2059); // MOVEA.L (A1)+,A0
        $memory->writeWord(self::POOL_FREE_READ_PREDECESSOR, 0x2251); // MOVEA.L (A1),A1
        $memory->writeWord(self::POOL_FREE_WRITE_PREDECESSOR, 0x2288); // MOVE.L A0,(A1)
        $memory->write(self::POOL_FREE_WRITE_SUCCESSOR, pack('nn', 0x2149, 4)); // MOVE.L A1,4(A0)
        $memory->write(self::POOL_FREE_READ_BUBBLE_PREV, pack('nn', 0x226B, 4)); // MOVEA.L 4(A3),A1
        $memory->write(self::POOL_FREE_READ_BUBBLE_BEFORE, pack('nn', 0x2229, 4)); // MOVE.L 4(A1),D1
        $memory->writeWord(self::POOL_FREE_WRITE_BUBBLE_BEFORE, 0x208B); // MOVE.L A3,(A0)
        $memory->write(self::POOL_FREE_WRITE_BUBBLE_NODE_PREV, pack('nn', 0x2748, 4)); // MOVE.L A0,4(A3)
        $memory->write(self::POOL_FREE_WRITE_BUBBLE_PREV_PREV, pack('nn', 0x234B, 4)); // MOVE.L A3,4(A1)
        $memory->writeWord(self::POOL_FREE_READ_BUBBLE_NEXT, 0x2053); // MOVEA.L (A3),A0
        $memory->writeWord(self::POOL_FREE_WRITE_BUBBLE_PREV_NEXT, 0x2288); // MOVE.L A0,(A1)
        $memory->write(self::POOL_FREE_WRITE_BUBBLE_NEXT_PREV, pack('nn', 0x2149, 4)); // MOVE.L A1,4(A0)
        $memory->writeWord(self::POOL_FREE_WRITE_BUBBLE_NODE_NEXT, 0x2689); // MOVE.L A1,(A3)
        $memory->writeWord(self::POOL_FREE_RESTORE_A3, 0x265F); // MOVEA.L (A7)+,A3
        $memory->writeWord(self::POOL_FREE_BAD_RESTORE_A3, 0x265F); // MOVEA.L (A7)+,A3
        $memory->write(self::POOL_FREE_READ_RELEASE_SIZE, pack('nn', 0x2029, GuestMemoryHeader::SIZE)); // MOVE.L 32(A1),D0
        $memory->write(self::POOL_FREE_ADD_RELEASE_LOWER, pack('nn', 0xD0A9, GuestMemoryHeader::LOWER)); // ADD.L 20(A1),D0
        $memory->write(self::POOL_FREE_SUB_RELEASE_UPPER, pack('nn', 0x90A9, GuestMemoryHeader::UPPER)); // SUB.L 24(A1),D0
        GuestDeallocation::install($memory);
        $memory->writeWord(self::RETURN_PC + self::CALLBACK_RETURN_OFFSET, 0x4E75); // RTS
        $memory->writeWord(self::RETURN_PC + self::USER_SCHEDULE_RETURN_OFFSET, 0x4E75);
        $memory->writeWord(self::RETURN_PC + self::INTERRUPT_CALL_RETURN_OFFSET, 0x4E75);
        $memory->write(self::FIND_TASK_NAMED, pack(
            'n*',
            0x2009,
            0x41EE,
            GuestTasks::READY_LIST - self::SYS_BASE,
            0x2F09, // Save the query after selecting the ready queue.
            0x4E71,
            0x522E,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE, // Mask delivery and increment IDNestCnt.
            0x4EAE,
            -self::FIND_NAME_OFFSET,
            0x4A80,
            0x6612, // Search the ready queue.
            0x41EE,
            GuestTasks::WAIT_LIST - self::SYS_BASE,
            0x2257,
            0x4EAE,
            -self::FIND_NAME_OFFSET,
            0x4A80,
            0x6604, // Reload the query and search the waiting queue.
            0x4EF8,
            GuestNameSearch::READ_CURRENT_TASK,
            0x532E,
            self::INTERRUPT_DISABLE_NEST - self::SYS_BASE,
            0x6C02, // Unmask if IDNestCnt becomes negative.
            0x4E71,
            0x588F,
            0x4E75,
        ));
        $memory->writeWord(self::RETURN_PC + self::DEBUG_SUPERVISOR_OFFSET, 0x4E73);
        $memory->writeWord(self::RETURN_PC + self::BAD_QUICK_ALERT_RETURN_OFFSET, 0x4AFC); // Trap if a replacement returns from a fatal Alert.
        $memory->writeWord(self::BOOT_INIT_PC, 0x4E75);
        $memory->writeWord(self::BOOT_TASK_REGISTERED_PC, 0x4AFC);
        $memory->writeWord(self::DEFAULT_TASK_EXIT_PC, 0x4AFC); // The default finaliser never returns.
        $memory->writeWord(self::LAUNCH_PC, 0x4AFC);
        $memory->writeWord(self::RETURN_PC + self::COLD_REBOOT_ENTRY_OFFSET, 0x4AFC);
        $memory->writeWord(self::COLD_CAPTURE_RETURN_PC, 0x4AFC);
        $memory->writeWord(self::RETURN_PC + self::REM_TASK_DISPATCH_OFFSET, 0x4AFC);
        $memory->writeWord(self::TASK_EXCEPTION_RETURN_PC, 0x4AFC);
        $memory->writeWord(self::RETURN_PC + self::TASK_EXCEPTION_SUPERVISOR_OFFSET, 0x4AFC);
        $memory->writeWord(self::TASK_LAUNCH_HOOK_RETURN_PC, 0x4AFC);
        $memory->writeWord(self::TASK_LAUNCH_OPTIONS_RETURN_PC, 0x4AFC);
        $memory->writeWord(self::INTERRUPT_RTE, 0x4E73); // RTE
        $memory->writeWord(self::NMI_DEFAULT_PC, 0x4E73);
        foreach ([BusFault::VECTOR, 4, 5, 6, 7, 8, self::TRACE_VECTOR, 10, 11, ...range(32, 47)] as $vector) {
            $memory->writeLong($vector * 4, self::RETURN_PC + self::CPU_VECTOR_OFFSET + 2 * $vector);
        }
        foreach (array_keys(ExecVectors::NAMES) as $offset) {
            $stub = self::RETURN_PC + $offset;
            $memory->writeWord(self::SYS_BASE - $offset, 0x4EF9); // JMP (abs).L
            $memory->writeLong(self::SYS_BASE - $offset + 2, $stub);
            $memory->writeWord($stub, 0x4E75); // RTS
        }
        $memory->writeWord(self::RETURN_PC + self::SUPERVISOR_RETURN_OFFSET, 0x4E75);
        $memory->write(self::SYS_BASE - self::GET_CC_OFFSET, pack('nn', $quickInterrupts ? 0x42C0 : 0x40C0, 0x4E75));
        $memory->write(self::RETURN_PC + self::FORBID_OFFSET, pack('nnn', 0x522E, self::TASK_DISABLE_NEST - self::SYS_BASE, 0x4E75));
    }

    /** @param array<string, int> $registers */
    public function call(int $offset, array &$registers): void
    {
        // A vector can queue PHP callbacks. Deliver them after it publishes its guest return state.
        $this->task->setGuestSoftwareInterruptMask(true);
        if (self::RETURN_PC + $offset >= self::PUT_MSG_START && self::RETURN_PC + $offset < self::PUT_MSG_END) {
            if (self::RETURN_PC + $offset === self::PORT_APPEND_LINKED) {
                $this->finishPortAppend($registers['a1'] ?? 0);
            }
        } elseif (self::RETURN_PC + $offset >= self::GET_MSG_START && self::RETURN_PC + $offset < self::GET_MSG_END) {
            return;
        } elseif (self::RETURN_PC + $offset >= self::ADD_PORT_START && self::RETURN_PC + $offset < self::ADD_PORT_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::ADD_PORT_QUEUE_INITIALISED) {
                $address = (($registers['a0'] ?? 0) - GuestPorts::LIST_OFFSET) & 0xFFFFFFFF;
                $port = $this->ports->resolve($address);
                if ($port !== null) {
                    $this->ports->clearProjectedQueue($port, $this->recordReceipt(...));
                } else {
                    $this->bindPersistentPort($address);
                }
            } elseif ($pc === self::ADD_PORT_ENQUEUE) {
                $this->publicationLists[] = $registers['a0'] ?? 0;
            } elseif ($pc === self::ADD_PORT_PUBLISHED && array_pop($this->publicationLists) === GuestPorts::PUBLIC_LIST) {
                $this->ports->publishLinked($this->exec->ports, $registers['a1'] ?? 0);
            }
        } elseif (self::RETURN_PC + $offset >= self::ADD_SEMAPHORE_START && self::RETURN_PC + $offset < self::ADD_SEMAPHORE_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::ADD_SEMAPHORE_ENQUEUE) {
                $this->publicationLists[] = $registers['a0'] ?? 0;
            } elseif ($pc === self::ADD_SEMAPHORE_PUBLISHED && array_pop($this->publicationLists) === GuestSemaphores::PUBLIC_LIST) {
                $this->semaphores->publishLinked($registers['a1'] ?? 0);
            }
        } elseif (self::RETURN_PC + $offset === self::INIT_SEMAPHORE_BIND) {
            $address = (($registers['a0'] ?? 0) - GuestSemaphores::WAIT_QUEUE) & 0xFFFFFFFF;
            if ($this->memory->isRamRange($address, GuestSemaphores::RECORD_SIZE)) {
                $this->bindInitialisedSemaphore($address, $registers['a7'] ?? 0);
            }
        } elseif (self::RETURN_PC + $offset >= self::FIND_PUBLIC_START && self::RETURN_PC + $offset < self::FIND_PUBLIC_END) {
            $this->retainPublicLookup(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::MAKE_LIBRARY_CALL_ALLOC && self::RETURN_PC + $offset < self::MAKE_LIBRARY_CALL_END) {
            match (self::RETURN_PC + $offset) {
                self::MAKE_LIBRARY_AFTER_ALLOC => $this->finishLibraryAllocation($registers),
                self::MAKE_LIBRARY_AFTER_STRUCT => $this->finishMakeLibrary($registers),
                self::MAKE_LIBRARY_AFTER_FUNCTIONS => $this->initialiseLibrary($registers),
                default => null,
            };
        } elseif (self::RETURN_PC + $offset >= self::OPEN_RESOURCE_START && self::RETURN_PC + $offset < self::REMOVE_PUBLIC_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::REMOVE_PUBLIC_ADVANCE) {
                $this->advanceRemoveCursor($registers, $pc + 2);
            } elseif ($pc === self::REMOVE_PUBLIC_FINISH) {
                $this->finishListRemoval($registers['a7'] ?? 0);
                $registers['pc'] = $pc + 2;
            }
        } elseif (self::RETURN_PC + $offset >= self::ADD_LIBRARY_START && self::RETURN_PC + $offset < self::ADD_MODULE_END) {
            $this->recordModulePublication(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::SET_FUNCTION_START && self::RETURN_PC + $offset <= self::SET_FUNCTION_RETURN) {
            return;
        } elseif (self::RETURN_PC + $offset >= self::SUPER_STATE_MARK_FRAME && self::RETURN_PC + $offset <= self::SUPER_STATE_RETURN) {
            if (self::RETURN_PC + $offset === self::SUPER_STATE_PROMOTE) {
                $this->supervisor->promoteUserStack($registers, $registers['d0'] ?? 0);
                $registers['pc'] = self::SUPER_STATE_READ_ATTENTION;
            }
        } elseif (self::RETURN_PC + $offset >= self::PERMIT_START && self::RETURN_PC + $offset < self::PERMIT_STUB_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::PERMIT_BEGIN_SCHEDULE) {
                $this->recordUserScheduleFrame($registers);
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::PERMIT_FINISH_SCHEDULE) {
                $this->retireUserScheduleFrame($registers);
                $registers['pc'] = $pc + 2;
            }
        } elseif (self::RETURN_PC + $offset >= self::POOL_INIT_PUDDLE && self::RETURN_PC + $offset < self::POOL_INIT_PUDDLE_END) {
            return;
        } elseif (self::RETURN_PC + $offset >= self::POOL_LINK_SMALL && self::RETURN_PC + $offset <= self::POOL_LINK_SMALL_DONE) {
            $this->resumePuddleAllocation(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::POOL_ALLOC_SAVE_FRAME && self::RETURN_PC + $offset <= self::POOL_ALLOC_AFTER_SAVE) {
            $this->resumePuddleAllocation(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::INIT_CODE_SAVE_FRAME && self::RETURN_PC + $offset <= self::INIT_CODE_RETURN) {
            $this->resumeInitCode(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::INIT_CODE_LOAD_TABLE && self::RETURN_PC + $offset <= self::INIT_CODE_CHECK_CELL) {
            $this->resumeInitCode(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::WAIT_PORT_START && self::RETURN_PC + $offset < self::WAIT_PORT_END) {
            if (self::RETURN_PC + $offset === self::WAIT_PORT_DISCOVER) {
                $port = $registers['a0'] ?? 0;
                if ($this->ports->resolveOrDiscover($port) === null) {
                    $this->bindPersistentPort($port);
                }
            }
        } elseif (self::RETURN_PC + $offset >= self::REPLY_MSG_START && self::RETURN_PC + $offset <= self::REPLY_MSG_DELIVER) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::REPLY_MSG_FREED) {
                $this->finishFreeReply($registers['a1'] ?? 0);
            } elseif ($pc === self::REPLY_MSG_DELIVER) {
                $this->deliverReply($registers, $registers['a1'] ?? 0, $registers['a0'] ?? 0);
            }
        } elseif (self::RETURN_PC + $offset >= self::ENQUEUE_STUB_START && self::RETURN_PC + $offset < self::REM_HEAD_START) {
            $this->resumeEnqueue(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::REM_HEAD_START && self::RETURN_PC + $offset < self::REMOVE_START) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::REM_HEAD_CHECK || $pc === self::REM_TAIL_CHECK) {
                $this->removeListEndpoint($registers, tail: $pc === self::REM_TAIL_CHECK);
            } elseif ($pc === self::REM_HEAD_EXCHANGE || $pc === self::REM_TAIL_EXCHANGE) {
                // Remember the node before D0 becomes the guest's return value.
                $this->listRemovals[$registers['a7'] ?? 0] = $registers['a1'] ?? 0;
            } elseif ($pc === self::REM_HEAD_FINISH || $pc === self::REM_TAIL_FINISH) {
                $this->finishListRemoval($registers['a7'] ?? 0);
                $registers['pc'] = $pc === self::REM_HEAD_FINISH ? self::REM_HEAD_RETURN : self::REM_TAIL_RETURN;
            }
        } elseif (self::RETURN_PC + $offset >= self::REMOVE_START && self::RETURN_PC + $offset < self::REMOVE_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::REMOVE_ADVANCE) {
                $this->advanceRemoveCursor($registers, self::REMOVE_READ_PREDECESSOR);
            } elseif ($pc === self::REMOVE_FINISH) {
                $this->finishListRemoval($registers['a7'] ?? 0);
                $registers['pc'] = self::REMOVE_RETURN;
            }
        } elseif (self::RETURN_PC + $offset >= self::DISABLE_UPDATE_NEST && self::RETURN_PC + $offset < self::UPPER_STUB_END) {
            if (self::RETURN_PC + $offset === self::ENABLE_CHECK_NEST) {
                $this->finishEnable($registers);
            }
        } elseif (self::RETURN_PC + $offset >= self::STACK_SWAP_START && self::RETURN_PC + $offset < self::STACK_SWAP_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::STACK_SWAP_DISABLE) {
                $this->disableFromGuest($registers);
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::STACK_SWAP_ENABLE) {
                $this->enableFromGuest($registers);
                $registers['pc'] = $pc + 2;
            }
        } elseif (self::RETURN_PC + $offset >= self::GET_MSG_LINKS && self::RETURN_PC + $offset < self::GET_MSG_LINKS_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::GET_MSG_EXCHANGE) {
                $this->listRemovals[$registers['a7'] ?? 0] = $registers['a1'] ?? 0;
            } elseif ($pc === self::GET_MSG_UNLINKED) {
                $this->finishListRemoval($registers['a7'] ?? 0);
                $port = (($registers['a0'] ?? 0) - GuestPorts::LIST_OFFSET) & 0xFFFFFFFF;
                $this->ports->resolveOrDiscover($port);
            }
        } elseif (self::RETURN_PC + $offset >= self::CLOSE_DEVICE_START && self::RETURN_PC + $offset < self::MODULE_CALL_END) {
            $pc = self::RETURN_PC + $offset;
            if (in_array($pc, [self::CLOSE_LIBRARY_PIN, self::EXPUNGE_MODULE_PIN, self::CLOSE_DEVICE_PIN, self::ABORT_IO_PIN], true)) {
                $base = $registers['a6'] ?? 0;
                $request = $pc === self::CLOSE_DEVICE_PIN ? ($registers['a1'] ?? 0) : null;
                $this->moduleCalls[] = ['base' => $base, 'request' => $request, 'pins' => $this->modules->retain($base)];
            } elseif (in_array($pc, [self::CLOSE_LIBRARY_DONE, self::EXPUNGE_MODULE_DONE, self::CLOSE_DEVICE_DONE, self::ABORT_IO_DONE], true)) {
                $this->finishModuleCall($pc === self::CLOSE_LIBRARY_DONE);
            }
        } elseif (self::RETURN_PC + $offset >= self::SEND_IO_START && self::RETURN_PC + $offset < self::SEND_IO_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::SEND_IO_START) {
                $this->assertIORequestAvailable($registers['a1'] ?? 0);
            } elseif ($pc === self::SEND_IO_PREPARE) {
                $this->pinBeginIODriver($registers['a1'] ?? 0, $registers['a6'] ?? 0);
            } elseif ($pc === self::SEND_IO_DONE) {
                $this->finishModuleCall(closeLibrary: false);
            }
        } elseif (self::RETURN_PC + $offset >= self::OPEN_LIBRARY_START && self::RETURN_PC + $offset < self::OPEN_LIBRARY_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::OPEN_LIBRARY_PIN) {
                $this->libraryOpenPins[] = $this->modules->retain($registers['a0'] ?? 0);
            } elseif ($pc === self::OPEN_LIBRARY_OPENED) {
                $this->recordLibraryOpen($registers['d0'] ?? 0);
            }
        } elseif (self::RETURN_PC + $offset >= self::SIGNAL_ALLOC_START && self::RETURN_PC + $offset < self::SIGNAL_ALLOC_END) {
            $this->resumeSignalAllocation(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::ALLOC_TRAP_START && self::RETURN_PC + $offset < self::SET_SIGNAL_START) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::ALLOC_TRAP_SELECT || $pc === self::FREE_TRAP_CLEAR) {
                $this->updateTrapAllocation($registers, release: $pc === self::FREE_TRAP_CLEAR);
            }
        } elseif (self::RETURN_PC + $offset >= self::SET_SIGNAL_START && self::RETURN_PC + $offset < self::FIND_TASK_NAMED) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::SET_SIGNAL_DISABLE) {
                $this->disableFromGuest($registers);
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::SET_SIGNAL_PENDING || $pc === self::SET_SIGNAL_COMPLETE) {
                $this->enableFromGuest($registers);
                $this->continuePostSignal($registers, $pc === self::SET_SIGNAL_PENDING);
            } elseif ($pc === self::POST_SIGNAL_RESCHEDULE) {
                $this->finishPostSignal($registers);
            } elseif ($pc === self::SIGNAL_DISABLE) {
                $this->disableFromGuest($registers);
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::SIGNAL_EXCEPTION || $pc === self::SIGNAL_WAKE || $pc === self::SIGNAL_DONE) {
                $this->completeSignalPost($registers, $pc);
            } elseif ($pc === self::SIGNAL_READY_MODE) {
                if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0) {
                    $this->enableFromGuest($registers);
                    $this->continuePostSignal($registers, false);
                } else {
                    $registers['pc'] = self::SIGNAL_READY_COMPARE;
                }
            } elseif ($pc === self::SIGNAL_READY_FINISH) {
                $reschedule = (($registers['ccr'] ?? 0) & 4) !== 0;
                $this->enableFromGuest($registers);
                $this->continuePostSignal($registers, $reschedule);
            } elseif ($pc === self::SIGNAL_UNLINK_DONE) {
                $this->finishSignalWake($registers);
            } elseif ($pc === self::SIGNAL_ENQUEUE_DONE) {
                $stack = $registers['a7'] ?? 0;
                $address = $this->signalReadyInsertions[$stack] ?? null;
                unset($this->signalReadyInsertions[$stack]);
                if ($address !== null) {
                    $this->tasks->finishGuestReadyInsertion($address);
                }
                $registers['pc'] = self::SIGNAL_READY_ATTENTION;
            } elseif ($pc === self::WAIT_MASK_INTERRUPTS) {
                $this->guestInterrupts->setMasterEnabled(false);
                $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::WAIT_FAST_EXIT) {
                $this->restoreOuterWaitMask($registers['a7'] ?? 0);
                if ((($registers['ccr'] ?? 0) & 8) !== 0) {
                    $this->guestInterrupts->setMasterEnabled(true);
                }
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::WAIT_SLEEP) {
                $this->tasks->beginGuestWaitInsertion($this->task);
                $registers['pc'] = self::WAIT_LINK;
            }
        } elseif (self::RETURN_PC + $offset >= self::WAIT_RESTORE_NEST && self::RETURN_PC + $offset < self::LOW_STUB_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::WAIT_RECHECK_RESULT) {
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $this->tasks->beginGuestWaitInsertion($this->task);
                    $registers['pc'] = self::WAIT_LINK;
                } else {
                    $registers['pc'] = self::WAIT_PERMIT;
                }
            } elseif ($pc === self::WAIT_AFTER_PERMIT) {
                $registers['pc'] = self::WAIT_CONSUME;
            }
        } elseif (self::RETURN_PC + $offset >= self::INIT_CODE_TEST_VERSION && self::RETURN_PC + $offset <= self::INIT_CODE_CHECK_VERSION) {
            $this->resumeInitCode(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::INIT_CODE_READ_FLAGS && self::RETURN_PC + $offset <= self::INIT_CODE_NEXT_AFTER_LINK) {
            $this->resumeInitCode(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::INIT_RESIDENT_TEST_FLAGS && self::RETURN_PC + $offset <= self::INIT_RESIDENT_AUTO_AFTER_TYPE_READ) {
            $this->resumeInitResident(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::MAKE_LIBRARY_WRITE_NEGSIZE && self::RETURN_PC + $offset <= self::MAKE_LIBRARY_AFTER_HEADER) {
            if (self::RETURN_PC + $offset === self::MAKE_LIBRARY_AFTER_HEADER) {
                $this->finishLibraryHeader($registers);
            }
        } elseif (self::RETURN_PC + $offset >= self::MAKE_LIBRARY_TEST_TABLE && self::RETURN_PC + $offset <= self::MAKE_LIBRARY_AFTER_ABSOLUTE_READ) {
            $this->resumeMakeLibraryCount(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::MAKE_LIBRARY_TEST_MODE && self::RETURN_PC + $offset <= self::MAKE_LIBRARY_AFTER_MODE_TEST) {
            if (self::RETURN_PC + $offset === self::MAKE_LIBRARY_AFTER_MODE_TEST) {
                $this->resumeLibraryMode($registers);
            }
        } elseif (self::RETURN_PC + $offset >= self::MAKE_FUNCTIONS_READ_ABSOLUTE && self::RETURN_PC + $offset <= self::MAKE_FUNCTIONS_AFTER_RELATIVE_JUMP) {
            $this->resumeMakeFunctions(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::MAKE_FUNCTIONS_SAVE_A3 && self::RETURN_PC + $offset <= self::MAKE_FUNCTIONS_RETURN) {
            $this->resumeMakeFunctions(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::MAKE_LIBRARY_SAVE_FRAME && self::RETURN_PC + $offset <= self::MAKE_LIBRARY_RETURN) {
            $this->resumeMakeLibraryFrame(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::INIT_STRUCT_CLEAR_WORD && self::RETURN_PC + $offset <= self::INIT_STRUCT_AFTER_CLEAR) {
            if (self::RETURN_PC + $offset === self::INIT_STRUCT_AFTER_CLEAR) {
                $this->resumeInitStructClear($registers);
            }
        } elseif (self::RETURN_PC + $offset >= self::INIT_STRUCT_READ_COMMAND && self::RETURN_PC + $offset <= self::INIT_STRUCT_AFTER_COMMAND) {
            if (self::RETURN_PC + $offset === self::INIT_STRUCT_AFTER_COMMAND) {
                $this->decodeInitStruct($registers);
            }
        } elseif (self::RETURN_PC + $offset >= self::INIT_STRUCT_READ_BYTE && self::RETURN_PC + $offset <= self::INIT_STRUCT_AFTER_COPY_WORD) {
            $this->resumeInitStructTransfer(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::RAW_PUT_SELECT_START && self::RETURN_PC + $offset < self::RAW_PUT_SELECT_END) {
            if (self::RETURN_PC + $offset === self::RAW_PUT_SEND_CR) {
                $this->sendRawByte($registers, ($registers['d0'] ?? 0) & 0xFF);
            }
        } elseif (self::RETURN_PC + $offset >= self::RAW_PUT_SAVE_NEWLINE && self::RETURN_PC + $offset <= self::RAW_PUT_AFTER_RESTORE) {
            $this->resumeRawPutChar(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset === self::USER_STATE_JUMP) {
            $this->supervisor->leaveSupervisorMode($registers, $registers['d0'] ?? 0);
        } elseif (self::RETURN_PC + $offset >= self::SET_SR_START && self::RETURN_PC + $offset <= self::SET_SR_RETURN) {
            if (self::RETURN_PC + $offset === self::SET_SR_RETURN) {
                $old = ($registers['a0'] ?? 0) & 0xFFFF;
                $updated = ($old & ($registers['d1'] ?? 0)) | ($registers['d0'] ?? 0);
                $this->supervisor->returnAcrossStackBanks($registers, $old, $updated, self::RETURN_PC + self::SUPERVISOR_RETURN_OFFSET);
                $registers['d0'] = $old;
                $this->setLongConditionCodes($registers, $this->signedWord($old));
            }
        } elseif ((self::RETURN_PC + $offset >= self::SUM_LIBRARY_START && self::RETURN_PC + $offset <= self::SUM_LIBRARY_RETURN)
            || self::RETURN_PC + $offset === self::USER_STATE_START
            || (self::RETURN_PC + $offset >= self::LIB_CLOSE_COUNT_UPDATE && self::RETURN_PC + $offset <= self::ADD_TAIL_RETURN)
            || (self::RETURN_PC + $offset >= self::LIB_OPEN_START && self::RETURN_PC + $offset <= self::LIB_OPEN_RETURN)
        ) {
            return;
        } elseif (self::RETURN_PC + $offset >= self::INSERT_START && self::RETURN_PC + $offset <= self::INSERT_RETURN) {
            if (self::RETURN_PC + $offset === self::INSERT_AFTER_PREDECESSOR) {
                $registers['pc'] = (($registers['ccr'] ?? 0) & 4) !== 0 ? self::ADD_HEAD_START : self::INSERT_READ_NEXT;
            } elseif (self::RETURN_PC + $offset === self::INSERT_AFTER_NEXT) {
                $registers['pc'] = (($registers['ccr'] ?? 0) & 4) !== 0 ? self::INSERT_TAIL : self::INSERT_NORMAL;
            }
        } elseif (self::RETURN_PC + $offset >= self::POOL_FREE_SAVE_A3 && self::RETURN_PC + $offset <= self::POOL_FREE_AFTER_SAVE) {
            $this->resumePooledFree(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::POOL_READ_HEAD && self::RETURN_PC + $offset <= self::POOL_SELECT_ALLOC_SIZE) {
            $this->resumePuddleAllocation(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::POOL_FREE_READ_THRESHOLD && self::RETURN_PC + $offset <= self::POOL_FREE_CHECK_RELEASE) {
            $this->resumePooledFree(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::POOL_FREE_BAD_RESTORE_A3 && self::RETURN_PC + $offset <= self::POOL_FREE_BAD_AFTER_RESTORE) {
            $this->resumePooledFree(self::RETURN_PC + $offset, $registers);
        } elseif (GuestMemoryCopy::contains(self::RETURN_PC + $offset)) {
            $this->memoryCopy->resume(self::RETURN_PC + $offset, $registers);
        } elseif (self::RETURN_PC + $offset >= self::WAIT_LINK && self::RETURN_PC + $offset < self::WAIT_LINK_END) {
            if (self::RETURN_PC + $offset === self::WAIT_LINK_DONE) {
                $registers['pc'] = self::WAIT_SAVE_NEST;
            }
        } elseif (self::RETURN_PC + $offset >= self::WAIT_SAVE_NEST && self::RETURN_PC + $offset < self::WAIT_PARK_END) {
            if (self::RETURN_PC + $offset === self::WAIT_PARK) {
                $this->sleepForPendingGuestSignals($registers);
            }
        } elseif (self::RETURN_PC + $offset >= self::FIND_TASK_NAMED && self::RETURN_PC + $offset < self::FIND_TASK_END) {
            $pc = self::RETURN_PC + $offset;
            if ($pc === self::FIND_TASK_DISABLE) {
                $this->guestInterrupts->maskForExec();
                $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10);
                $registers['pc'] = $pc + 2;
            } elseif ($pc === self::FIND_TASK_ENABLE) {
                $this->guestInterrupts->setMasterEnabled(true);
                $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 8;
                $registers['pc'] = self::FIND_TASK_RETURN;
            }
        } elseif (GuestNameSearch::contains(self::RETURN_PC + $offset)) {
            $this->nameSearch->resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestMemoryLookup::contains(self::RETURN_PC + $offset)) {
            $this->memoryLookup->resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestAbsoluteAllocation::contains(self::RETURN_PC + $offset)) {
            $this->absoluteAllocation->resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestAllocation::contains(self::RETURN_PC + $offset)) {
            $this->allocation->resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestAllocationSearch::contains(self::RETURN_PC + $offset)) {
            GuestAllocationSearch::resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestMemoryClear::contains(self::RETURN_PC + $offset)) {
            GuestMemoryClear::resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestDeallocation::contains(self::RETURN_PC + $offset)) {
            $this->deallocation->resume(self::RETURN_PC + $offset, $registers);
        } elseif (GuestMemoryAvailability::contains(self::RETURN_PC + $offset)) {
            $this->memoryAvailability->resume(self::RETURN_PC + $offset, $registers);
        } elseif ($offset === self::NMI_DEBUG_OFFSET) {
            $this->debugNmi($registers);
        } elseif ($offset === self::DEFAULT_TRAP_OFFSET) {
            $this->defaultTaskTrap($registers);
        } elseif ($offset >= self::CPU_VECTOR_OFFSET && $offset < self::DEFAULT_TRAP_OFFSET && ($offset & 1) === 0) {
            $this->taskTrap($registers, intdiv($offset - self::CPU_VECTOR_OFFSET, 2));
        } elseif ($this->interruptDepth === 0) {
            $this->dispatchVector($offset, $registers);
        } else {
            Interrupts::duringGuestHandler(function () use ($offset, &$registers): void {
                $this->dispatchVector($offset, $registers);
            });
        }
    }

    /** @param array<string, int> $registers */
    private function dispatchVector(int $offset, array &$registers): void
    {
        // The supported vectors preserve the callee-saved registers and return values in D0.
        $d0 = $registers['d0'] ?? 0;
        $a0 = $registers['a0'] ?? 0;
        $a1 = $registers['a1'] ?? 0;
        $a2 = $registers['a2'] ?? 0;
        match ($offset) {
            self::CALLBACK_RETURN_OFFSET => $this->finishCallback($registers),
            self::DEBUG_SUPERVISOR_OFFSET => $this->completeExceptionReturn($this->supervisor->returnFromException($registers)),
            self::AUTOVECTOR_OFFSET => $this->chainAutovector($registers),
            self::BAD_QUICK_INTERRUPT_OFFSET => $this->badQuickInterrupt($registers),
            self::BAD_QUICK_ALERT_RETURN_OFFSET => $this->popGuestRegisters($registers, $registers['a7'] ?? 0, self::BAD_QUICK_ALERT_SAVED_REGISTERS),
            self::BOOT_INIT_OFFSET => $this->bootInit($registers),
            self::BOOT_TASK_REGISTERED_OFFSET => $this->bootTaskRegistered($registers),
            self::DEFAULT_TASK_EXIT_OFFSET => $this->exitTask($registers),
            self::LAUNCH_OFFSET => $this->launchTask($registers, $registers['a5'] ?? 0),
            self::COLD_REBOOT_ENTRY_OFFSET, self::COLD_CAPTURE_RETURN_OFFSET => $this->reboot(),
            6 => $this->openExec($registers),
            12 => $this->closeExec($registers),
            18, 24, 792, 798, 804, 822 => $this->setLongResult($registers, 0),
            self::SUPERVISOR_OFFSET => $this->callSupervisor($registers),
            self::SUPERVISOR_RETURN_OFFSET => null,
            self::EXIT_INTERRUPT_OFFSET => $this->exitInterrupt($registers),
            self::SCHEDULE_OFFSET => $this->schedule($registers),
            self::RESCHEDULE_OFFSET => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSchedule::RESCHEDULE),
            self::SWITCH_OFFSET => $this->switchTask($registers),
            self::DISPATCH_OFFSET => $this->dispatch($registers),
            self::REM_TASK_DISPATCH_OFFSET => $this->dispatchAfterRemoval($registers),
            self::TASK_EXCEPTION_RETURN_OFFSET => $this->returnFromTaskException($registers),
            self::TASK_EXCEPTION_SUPERVISOR_OFFSET => $this->restoreTaskExceptionState($registers),
            self::TASK_LAUNCH_HOOK_RETURN_OFFSET => $this->finishTaskLaunchHook($registers),
            self::TASK_LAUNCH_OPTIONS_RETURN_OFFSET => $this->resumeTaskLaunch($registers),
            66 => $this->task->runException(forceGuest: true),
            self::INIT_CODE_OFFSET => $this->initCode($registers),
            78 => $this->startInitStruct($registers),
            84 => $this->makeLibrary($registers),
            90 => $this->makeFunctions($registers, $a0, $a1, $a2),
            96 => $this->nameSearch->startResident($registers),
            102 => $this->initResident($registers),
            self::ALERT_OFFSET => $this->alert($registers, $registers['d7'] ?? 0),
            114 => $this->enterDebug($registers),
            120 => $this->startDisable($registers),
            126 => $registers['pc'] = self::ENABLE_UPDATE_NEST,
            self::FORBID_OFFSET, self::FORBID_OFFSET + 4 => null,
            self::PERMIT_OFFSET => $registers['pc'] = self::PERMIT_START,
            144 => $this->enterViaSupervisor($registers, self::SET_SR_HANDLER_OFFSET),
            150 => $this->enterViaSupervisor($registers, self::SUPER_STATE_HANDLER_OFFSET),
            156 => $registers['pc'] = self::USER_STATE_START,
            self::SET_SR_HANDLER_OFFSET => $this->editStatusFrame($registers),
            self::SUPER_STATE_HANDLER_OFFSET => $this->markSupervisorFrame($registers),
            self::READ_GAYLE_HANDLER_OFFSET => $this->probeGayle($registers),
            self::USER_SCHEDULE_OFFSET => $this->userSchedule($registers),
            self::USER_SCHEDULE_RETURN_OFFSET => $this->finishUserSchedule($registers),
            162 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestInterruptVectors::SET),
            168 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestInterruptVectors::ADD),
            174 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestInterruptVectors::REMOVE),
            self::INT_SERVER_CHAIN_OFFSET => $this->enterInterruptChain($registers, $a1),
            self::SOFTWARE_INTERRUPT_OFFSET => $this->enterSoftwareInterrupt($registers),
            self::INTERRUPT_CALL_RETURN_OFFSET => null,
            GuestNameSearch::CURRENT_TASK_ENABLE_PC - self::RETURN_PC => $registers['pc'] = self::FIND_TASK_RESTORE_NEST,
            self::CAUSE_OFFSET => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestInterruptVectors::CAUSE),
            186 => $this->allocation->start($registers),
            GuestAllocation::CLAIM_SYSTEM_PC - self::RETURN_PC => $this->claimSystemAllocation($registers),
            192 => $this->deallocation->start($registers),
            GuestDeallocation::SYSTEM_INSERT_PC - self::RETURN_PC => $this->commitSystemDeallocation($registers, join: false),
            GuestDeallocation::SYSTEM_JOIN_PC - self::RETURN_PC => $this->commitSystemDeallocation($registers, join: true),
            GuestDeallocation::SYSTEM_FINISH_PC - self::RETURN_PC => $this->completeSystemDeallocation($registers),
            GuestDeallocation::REPEATED_ALERT_PC - self::RETURN_PC => $this->alertRepeatedDeallocation($registers),
            GuestDeallocation::CORRUPT_ALERT_PC - self::RETURN_PC => $this->alertCorruptDeallocation($registers),
            198 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAllocationSearch::REQUEST),
            GuestAllocationSearch::FORWARD_PC - self::RETURN_PC => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAllocationSearch::FORWARD),
            GuestAllocationSearch::REVERSE_PC - self::RETURN_PC => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAllocationSearch::REVERSE),
            GuestAllocationSearch::EXHAUSTED_PC - self::RETURN_PC => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAllocationSearch::PERMIT_EMPTY),
            204 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestMemoryLookup::ABSOLUTE_ENTRY),
            GuestMemoryLookup::ABSOLUTE_HEADER_PC - self::RETURN_PC => $registers['pc'] = GuestAbsoluteAllocation::CALL_PC,
            GuestMemoryLookup::ABSOLUTE_MISS_PC - self::RETURN_PC,
            GuestAbsoluteAllocation::PERMIT_PC - self::RETURN_PC => $this->finishAllocAbs($registers),
            GuestAbsoluteAllocation::CLAIM_SYSTEM_PC - self::RETURN_PC => $this->claimAbsoluteSystemMemory($registers),
            210 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestMemoryLookup::FREE_ENTRY),
            GuestMemoryLookup::FREE_HEADER_PC - self::RETURN_PC => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestMemoryLookup::FREE_FOUND),
            GuestMemoryLookup::FREE_MISS_PC - self::RETURN_PC => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestMemoryLookup::FREE_BAD_ADDRESS),
            216 => $registers['pc'] = GuestMemoryAvailability::ENTRY_PC,
            self::ALLOC_ENTRY_OFFSET => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestEntryVectors::ALLOCATE),
            228 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestEntryVectors::FREE),
            234 => $this->insertNode($registers),
            self::ADD_HEAD_OFFSET => $this->addHeadGuest($registers),
            246 => $this->addListTail($registers),
            self::REMOVE_OFFSET => $registers['pc'] = self::REMOVE_START,
            258 => $registers['pc'] = self::REM_HEAD_START,
            264 => $registers['pc'] = self::REM_TAIL_START,
            270 => $this->enqueueNode($registers),
            self::FIND_NAME_OFFSET => $this->nameSearch->startList($registers),
            self::ADD_TASK_OFFSET => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestTaskCreation::START),
            288 => $this->remTask($registers, $a1),
            294 => $this->findTask($registers, $a1),
            300 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestTaskPriority::START),
            306 => $registers['pc'] = self::SET_SIGNAL_START,
            312 => $registers['pc'] = self::SET_EXCEPT_START,
            self::WAIT_OFFSET => $this->startGuestWait($registers),
            self::SIGNAL_OFFSET => $registers['pc'] = self::SIGNAL_START,
            330 => $registers['pc'] = self::SIGNAL_ALLOC_START,
            336 => $this->freeSignal($registers, $d0),
            342 => $registers['pc'] = self::ALLOC_TRAP_START,
            348 => $registers['pc'] = self::FREE_TRAP_START,
            354 => $this->addPortFromGuest($registers, $a1),
            360, 492, 606 => $registers['pc'] = self::REMOVE_PUBLIC_START,
            366 => $this->putMsg($registers, $a0, $a1),
            372 => $this->getMsg($registers),
            self::REPLY_MSG_OFFSET => $registers['pc'] = self::REPLY_MSG_START,
            384 => $registers['pc'] = self::WAIT_PORT_START,
            390 => $registers['pc'] = self::FIND_PORT_START,
            396 => $this->startAddingModule($registers, $a1, self::ADD_LIBRARY_START),
            402, 438 => $registers['pc'] = self::EXPUNGE_MODULE_START,
            408 => $this->oldOpenLibrary($registers),
            414 => $registers['pc'] = self::CLOSE_LIBRARY_START,
            420 => $registers['pc'] = self::SET_FUNCTION_START,
            self::SUM_LIBRARY_OFFSET => $registers['pc'] = self::SUM_LIBRARY_START,
            432 => $this->startAddingModule($registers, $a1, self::ADD_DEVICE_START),
            444 => $this->startOpenDevice($registers),
            450 => $registers['pc'] = self::CLOSE_DEVICE_START,
            456 => $this->startDoIO($registers, $a1),
            462 => $registers['pc'] = self::SEND_IO_START,
            468 => $registers['pc'] = self::CHECK_IO_START,
            474 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestWaitIO::START),
            480 => $registers['pc'] = self::ABORT_IO_START,
            486 => $this->startAddingModule($registers, $a1, self::ADD_RESOURCE_START),
            498 => $registers['pc'] = self::OPEN_RESOURCE_START,
            504 => $this->rawIOInit($registers),
            510 => $this->rawMayGetChar($registers),
            516 => $this->rawPutChar($registers, $d0 & 0xFF),
            522 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestRawFormat::START),
            534 => $registers['pc'] = GuestMemoryLookup::TYPE_ENTRY_PC,
            540 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreBidVectors::PROCURE),
            546 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreBidVectors::VACATE),
            552 => $registers['pc'] = self::OPEN_LIBRARY_START,
            558 => $registers['pc'] = self::INIT_SEMAPHORE_START,
            564 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::OBTAIN),
            678 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::OBTAIN_SHARED),
            self::RELEASE_SEMAPHORE_OFFSET => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::RELEASE),
            576 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::ATTEMPT),
            720 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::ATTEMPT_SHARED),
            582 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::OBTAIN_LIST),
            588 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::RELEASE_LIST),
            594 => $registers['pc'] = self::FIND_SEMAPHORE_START,
            600 => $registers['pc'] = self::ADD_SEMAPHORE_START,
            612 => $registers['pc'] = self::SUM_KICK_DATA_START,
            618 => $this->startMemoryListRegistration($registers, $a0, $d0),
            624, 630 => $this->copyMem($registers, $a0, $a1, $d0, quick: $offset === 630),
            // Guest RAM and translated instructions stay coherent. Exec exposes a cacheless CPU profile.
            636, 642, 768 => null,
            648 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestCacheControl::START),
            654 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestRequestPortCode::CREATE_REQUEST),
            660 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestRequestPortCode::DELETE_REQUEST),
            666 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestRequestPortCode::CREATE_PORT),
            672 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestRequestPortCode::DELETE_PORT),
            684 => $registers['pc'] = self::ALLOC_VEC_START,
            690 => $registers['pc'] = self::FREE_VEC_START,
            696 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolLifecycle::CREATE),
            702 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolLifecycle::DELETE),
            708 => $this->allocatePooled($registers, $a0, $d0),
            714 => $this->freePooled($registers, $a0, $a1),
            726 => $this->coldReboot($registers),
            732 => $registers['pc'] = self::STACK_SWAP_START,
            738 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestChildVectors::FREE),
            744 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestChildVectors::ORPHAN),
            750 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestChildVectors::STATUS),
            756 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestChildVectors::WAIT),
            762 => $this->setLongResult($registers, $a0),
            774 => $this->startAddingMemoryHandler($registers, $a1),
            780 => $registers['pc'] = $this->memory->bridgeCodeAddress(GuestHandlerVectors::REMOVE),
            786 => $this->obtainQuickVector($registers),
            810 => $this->taggedOpenLibrary($registers, $d0),
            816 => $this->readGayle($registers),
            default => throw new \DomainException(sprintf(
                'Unassigned exec.library stub -%d (A6=$%08X)',
                $offset,
                $registers['a6'] ?? 0,
            )),
        };
    }

    /** @param array<string, int> $registers */
    private function schedule(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSchedule::START);
    }

    /** @param array<string, int> $registers */
    private function beginScheduleRequeue(array $registers, bool $exceptionPending): void
    {
        $frame = $this->scheduledExceptionFrame($registers);
        $node = $registers['a1'] ?? 0;
        $canonical = ($registers['a6'] ?? 0) === self::SYS_BASE;
        $earlier = $this->exec->snapshotReadyTasks();
        $this->scheduleReturns[$frame] = ['node' => $node, 'exception' => $exceptionPending, 'canonical' => $canonical, 'earlier' => $earlier];
        $this->tasks->beginScheduledReadyInsertion($node, $canonical, $earlier);
    }

    /** @param array<string, int> $registers */
    private function recordScheduleRequeue(array $registers): void
    {
        $frame = $this->scheduledExceptionFrame($registers);
        $insertion = $this->scheduleReturns[$frame] ?? throw new \LogicException('Ready insertion has no schedule frame');
        $node = $registers['a1'] ?? 0;
        if ($node !== $insertion['node']) {
            $this->tasks->finishScheduledReadyInsertion($insertion['node'], committed: false);
            $this->scheduleReturns[$frame]['node'] = $node;
            $this->tasks->beginScheduledReadyInsertion($node, $insertion['canonical'], $insertion['earlier']);
        }
        $this->tasks->linkScheduledReadyInsertion($node);
    }

    /** @param array<string, int> $registers */
    private function scheduledExceptionFrame(array $registers): int
    {
        return (($registers['a7'] ?? 0) + 4 * count(self::INTERRUPT_SAVED_REGISTERS)) & 0xFFFFFFFF;
    }

    /** @param ScheduledTask $scheduled */
    private function scheduleReadyTasks(array $scheduled): void
    {
        // Release the bridge's temporary dispatch holds at the guest scheduling point.
        $deferrals = $this->dispatchDeferrals;
        for ($count = 0; $count < $deferrals; ++$count) {
            $this->permitGuestDispatch();
        }
        try {
            $this->exec->scheduleGuestTask(
                true, $this->guestNestingHolds(), $scheduled['exception'], switchVectorEntered: true, earlierReadyTasks: $scheduled['earlier'],
            );
        } finally {
            $this->tasks->finishScheduledReadyInsertion($scheduled['node'], committed: false);
            $this->cancelPreparedSwitch();
            for ($count = 0; $count < $deferrals; ++$count) {
                $this->deferGuestDispatch();
            }
        }
    }

    private function guestNestingHolds(): int
    {
        return (int) ($this->forbidDepth > 0) + (int) ($this->disableDepth > 0);
    }

    /** @param array<string, int> $registers */
    private function scheduleThroughSupervisor(array &$registers, ?int $continuation = null): void
    {
        $savedA5 = $registers['a5'] ?? 0;
        $frame = pack('NN', self::RETURN_PC + self::USER_SCHEDULE_RETURN_OFFSET, $savedA5);
        if ($continuation !== null) {
            $frame .= pack('N', $continuation);
        }
        $sp = ($registers['a7'] ?? 0) - strlen($frame);
        $this->memory->write($sp, $frame);
        $this->recordUserScheduleFrame($registers);
        $this->setLongConditionCodes($registers, $savedA5);
        $registers['a7'] = $sp;
        $registers['a5'] = self::RETURN_PC + self::USER_SCHEDULE_OFFSET;
        $registers['pc'] = self::SYS_BASE - self::SUPERVISOR_OFFSET;
    }

    /** @param array<string, int> $registers */
    private function userSchedule(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $savedStatus = $this->memory->readByte($registers['a7'] ?? 0);
        if (($savedStatus & GuestSupervisor::SUPERVISOR) !== 0) {
            $this->supervisor->returnFromException($registers);

            return;
        }
        $registers['ccr'] = ($registers['ccr'] ?? 0) | 4;
        $registers['pc'] = self::SYS_BASE - self::SCHEDULE_OFFSET;
    }

    /** @param array<string, int> $registers */
    private function finishUserSchedule(array &$registers): void
    {
        $sp = $registers['a7'] ?? 0;
        $registers['a5'] = $this->memory->readLong($sp);
        $registers['a7'] = $sp + 4;
        $this->retireUserScheduleFrame($registers);
    }

    /** @param array<string, int> $registers */
    private function recordUserScheduleFrame(array $registers): void
    {
        $this->userScheduleFrames[] = ($registers['ssp'] ?? 0) === 0
            && (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0;
    }

    /** @param array<string, int> $registers */
    private function retireUserScheduleFrame(array &$registers): void
    {
        if (array_pop($this->userScheduleFrames) === true && ($registers['ssp'] ?? 0) === GuestInterrupts::STACK_TOP) {
            $registers['ssp'] = 0;
        }
    }

    public function isSchedulingThroughSupervisor(int $pc): bool
    {
        return $this->userScheduleFrames !== [] || ($pc >= self::PERMIT_START && $pc < self::PERMIT_STUB_END);
    }

    /** @param array<string, int> $registers exec.library Supervisor(). */
    private function callSupervisor(array &$registers): void
    {
        $exceptionReturn = end($this->taskExceptionReturnStacks) === ($registers['a7'] ?? 0);
        if ($exceptionReturn) {
            $this->buildTaskExceptionReturnFrame($registers);

            return;
        }
        $preserveStack = $this->removalSupervisorHandoff;
        $waitSwitch = $this->switchPatchFrame === 0 && $this->waitSwitchVector === ($registers['a5'] ?? 0);
        $extended = $this->guestInterrupts->supportsQuickVectors();
        $defaultStack = ($preserveStack || $waitSwitch) ? GuestInterrupts::STACK_TOP : match ($registers['a5'] ?? 0) {
            self::RETURN_PC + self::USER_SCHEDULE_OFFSET,
            self::PERMIT_USER_SCHEDULE,
            self::RETURN_PC + self::COLD_REBOOT_ENTRY_OFFSET => GuestInterrupts::STACK_TOP,
            default => null,
        };
        if (!$waitSwitch) {
            if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0) {
                $this->supervisor->preparePrivilegeStack($registers, $defaultStack);
            }
            $registers['pc'] = $this->memory->bridgeCodeAddress(
                $extended ? GuestSupervisorVectors::EXTENDED : GuestSupervisorVectors::BASELINE,
            );

            return;
        }
        $this->supervisor->call($registers, self::RETURN_PC + self::SUPERVISOR_RETURN_OFFSET, $defaultStack, extendedFrame: $extended);
        $this->switchPatchFrame = $registers['a7'] ?? 0;
    }

    /** @param array<string, int> $registers */
    private function buildTaskExceptionReturnFrame(array &$registers): void
    {
        $status = $registers['sr'] ?? 0;
        $ccr = $registers['ccr'] ?? 0;
        $this->taskExceptionFrameBuilds[] = ['d7' => $registers['d7'] ?? 0, 'ccr' => $ccr];
        $this->supervisor->enterInterrupt($registers, $status & 7);
        $registers['sr'] = $status | GuestSupervisor::SUPERVISOR;
        $registers['d7'] = ($status << 8) | $ccr;
        $extended = $this->hasExtendedSupervisorFrame($registers['a6'] ?? self::SYS_BASE);
        $registers['pc'] = $this->memory->bridgeCodeAddress(
            $extended ? GuestExceptionReturn::RETURN_EXTENDED : GuestExceptionReturn::RETURN_BASELINE,
        );
    }

    /** @param array<string, int> $registers */
    private function trackTaskExceptionReturnFrame(array &$registers, bool $extended): void
    {
        $saved = array_pop($this->taskExceptionFrameBuilds) ?? throw new \LogicException('No task exception return frame is being built');
        $registers['d7'] = $saved['d7'];
        $registers['ccr'] = $saved['ccr'];
        $this->supervisor->trackFrame($registers['a7'] ?? 0, $extended);
    }

    /** @param array<string, int> $registers */
    public function selectTaskException(array &$registers, int $task, bool $fromLaunch): void
    {
        $this->supervisor->enterInterrupt($registers, 0);
        if (!$fromLaunch) {
            $registers['a3'] = $task;
            $registers['a6'] = self::SYS_BASE;
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestExceptionReturn::SELECT);
    }

    /** @param array<string, int> $registers */
    public function enterTaskException(array &$registers, bool $savedFrame, int $userStack): void
    {
        $registers['a1'] = $userStack;
        $registers['pc'] = $this->memory->bridgeCodeAddress(
            $savedFrame ? GuestExceptionReturn::SAVED_ENTRY : GuestExceptionReturn::ENTRY,
        );
    }

    /** @param array<string, int> $registers */
    private function returnFromTaskException(array &$registers): void
    {
        $this->taskExceptionReturnStacks[] = $registers['a7'] ?? 0;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestExceptionReturn::AFTER_USER);
    }

    /** @param array<string, int> $registers */
    private function restoreTaskExceptionState(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestExceptionReturn::START);
    }

    /** @param array<string, int> $registers */
    private function discardTaskExceptionFrame(array $registers): void
    {
        array_pop($this->taskExceptionReturnStacks);
        $this->supervisor->forgetFrame($registers['a7'] ?? 0);
    }

    private function hasExtendedSupervisorFrame(int $base): bool
    {
        return ($this->memory->readWord($base + self::ATTN_FLAGS_OFFSET) & self::ATTN_68010) !== 0;
    }

    /** @param array<string, int> $registers */
    private function enterViaSupervisor(array &$registers, int $offset): void
    {
        $registers['a0'] = $registers['a5'] ?? 0;
        $registers['a5'] = self::RETURN_PC + $offset;
        $registers['pc'] = (($registers['a6'] ?? self::SYS_BASE) - self::SUPERVISOR_OFFSET) & 0xFFFFFFFF;
    }

    /** @param array<string, int> $registers exec.library SetSR(). */
    private function editStatusFrame(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['a5'] = $registers['a0'] ?? 0;
        $registers['pc'] = self::SET_SR_START;
    }

    /** @param array<string, int> $registers exec.library SuperState(). */
    private function markSupervisorFrame(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['a5'] = $registers['a0'] ?? 0;
        $registers['d0'] = 0;
        $this->setLongConditionCodes($registers, 0);
        $registers['pc'] = self::SUPER_STATE_MARK_FRAME;
    }

    /** @param array<string, int> $registers exec.library Switch(). */
    private function switchTask(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $frame = $registers['a7'] ?? 0;
        if ($this->switchPatchFrame === 0) {
            $this->switchPatchFrame = $frame;
        }
        if ($this->switchPatchFrame !== $frame && !isset($this->scheduleReturns[$frame])) {
            $this->standaloneSwitchFrame = $frame;
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSwitch::START);
    }

    /** @param array<string, int> $registers */
    private function selectSwitchFrame(array &$registers): void
    {
        $frame = $registers['a7'] ?? 0;
        $task = $this->tasks->addressOf($this->task);
        if (($this->memory->readByte($frame) & GuestSupervisor::SUPERVISOR) !== 0
            || !$this->tasks->schedulerFrameFits($task, $registers['usp'] ?? 0)
        ) {
            $registers['pc'] = self::INTERRUPT_RTE;
        }
    }

    /** @return PreparedSwitch|null */
    public function takePreparedSwitchFrame(): ?array
    {
        $frame = $this->preparedSwitchFrame;
        $this->preparedSwitchFrame = null;

        return $frame;
    }

    private function cancelPreparedSwitch(): void
    {
        $this->preparedSwitchFrame = null;
        $reset = $this->pendingSwitchReset;
        $this->pendingSwitchReset = null;
        if ($reset !== null) {
            $this->setTaskDisableNest($reset['nest']);
            $this->setInterruptDisableNest($reset['nest'] >> 8);
            ($reset['master'])();
        }
    }

    /**
     * Run the guest's scheduler patches while the shared scheduler commits a switch.
     * @param array<string, int> $registers
     * @param \Closure(array<string, int>): array<string, int> $run
     */
    public function runPatchedSwitch(array &$registers, \Closure $run): void
    {
        if ($this->task->state === TaskState::Waiting && ($registers['pc'] ?? 0) === self::WAIT_PC) {
            // Execute the call instruction so the stack write and vector fetch can fault in the guest.
            $this->switchPatchFrame = 0;
            $this->waitSwitchVector = $registers['a5'] ?? 0;
            $useDefaultStack = ($registers['ssp'] ?? 0) === 0;
            $registers['pc'] = self::WAIT_SUPERVISOR_CALL;
            try {
                $registers = ($this->runSubroutine)($this, null, $registers, true);
                if ($useDefaultStack && ($registers['ssp'] ?? 0) === GuestInterrupts::STACK_TOP) {
                    $registers['ssp'] = 0;
                }
            } finally {
                $this->switchPatchFrame = null;
                $this->waitSwitchVector = null;
            }

            return;
        }
        if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0 || $this->isStockVector(self::SWITCH_OFFSET)) {
            return;
        }
        $patched = $registers;
        $frame = $this->supervisor->enterException($patched, self::SYS_BASE - self::SWITCH_OFFSET, 0);
        $this->switchPatchFrame = $frame;
        try {
            $registers = $run($patched);
        } finally {
            $this->switchPatchFrame = null;
        }
    }

    public function isSwitchPatchFrame(int $frame): bool
    {
        return $this->switchPatchFrame === $frame;
    }

    private function isStockVector(int $offset): bool
    {
        $vector = self::SYS_BASE - $offset;

        return $this->memory->readWord($vector) === 0x4EF9
            && $this->memory->readLong($vector + 2) === self::RETURN_PC + $offset;
    }

    private static function requestScheduleAttention(Memory $memory): bool
    {
        $flags = $memory->readWord(self::SYS_FLAGS);
        $memory->writeWord(self::SYS_FLAGS, $flags | self::SCHEDULE_ATTENTION);

        return ($flags & self::SCHEDULE_ATTENTION) !== 0;
    }

    /** @param array<string, int> $registers exec.library Forbid(). */
    private function forbidFromGuest(array &$registers): void
    {
        $this->forbid();
        $this->setIncrementByteConditionCodes($registers, ($this->forbidDepth - 1) & 0xFF);
    }

    private function forbid(): void
    {
        $this->setTaskDisableNest($this->forbidDepth);
    }

    /** @param array<string, int> $registers exec.library Permit(). */
    private function permitFromGuest(array &$registers, ?int $continuation = null): void
    {
        $previousNest = $this->forbidDepth - 1;
        $this->permit();
        $registers['ccr'] = $previousNest === 0 ? 0x10 : 0;
        if ($previousNest > 0) {
            $this->setLongConditionCodes($registers, $this->signedByte($this->forbidDepth - 1));

            return;
        }
        if ($this->disableDepth > 0) {
            $this->setLongConditionCodes($registers, $this->signedByte($this->disableDepth - 1));

            return;
        }
        $flags = $this->memory->readWord(self::SYS_FLAGS);
        $this->setLongConditionCodes($registers, $this->signedWord($flags));
        if (($flags & self::SCHEDULE_ATTENTION) !== 0) {
            $this->scheduleThroughSupervisor($registers, $continuation);
        }
    }

    private function permit(): void
    {
        $this->setTaskDisableNest($this->forbidDepth - 2);
    }

    private function setTaskDisableNest(int $nest): void
    {
        $depth = $this->signedByte($nest) + 1;
        if ($depth > 0 && $this->forbidDepth <= 0) {
            $this->exec->forbid();
        } elseif ($depth <= 0 && $this->forbidDepth > 0) {
            // The guest boundary services pending interrupts and then checks the scheduler.
            Exec::atomic($this->exec->permit(...));
        }
        $this->forbidDepth = $depth;
        $this->memory->writeByte(self::TASK_DISABLE_NEST, $nest);
    }

    /** @param array<string, int> $registers exec.library Wait(). */
    private function startGuestWait(array &$registers): void
    {
        if ($this->sleepingGuestWaits > 0) {
            $this->nestedWaitMasks[$registers['a7'] ?? 0] = $this->task->sigWait;
        }
        $registers['pc'] = self::WAIT_START;
    }

    private function restoreOuterWaitMask(int $stack): void
    {
        $mask = $this->nestedWaitMasks[$stack] ?? null;
        unset($this->nestedWaitMasks[$stack]);
        if ($mask !== null) {
            $this->tasks->restoreWaitMask($this->task, $mask);
        }
    }

    /** @param array<string, int> $registers */
    private function sleepForPendingGuestSignals(array &$registers): void
    {
        $registers['pc'] = self::WAIT_PC;
        $this->tasks->finishGuestWaitInsertion($this->task, $registers['a1'] ?? 0, ($registers['a6'] ?? 0) === self::SYS_BASE);
        ++$this->sleepingGuestWaits;
        try {
            $this->sleepForSignals($registers);
        } catch (\Throwable $error) {
            if ($this->task->state !== TaskState::Removed) {
                $this->setInterruptDisableNest($registers['d1'] ?? 0);
                $this->permit();
            }
            throw $error;
        } finally {
            --$this->sleepingGuestWaits;
        }
        $registers['pc'] = self::WAIT_RESTORE_NEST;
    }

    /** @param array<string, int> $registers */
    private function sleepForSignals(array &$registers): void
    {
        $registers['a0'] = $registers['a5'] ?? 0;
        $registers['a5'] = (($registers['a6'] ?? self::SYS_BASE) - self::SWITCH_OFFSET) & 0xFFFFFFFF;
        // Address-register transfers preserve the flags from enabling interrupts.
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 8;
        $this->guestInterrupts->setMasterEnabled(true);
        try {
            $this->exec->sleepForGuestSignal();
            $continuation = $registers['pc'] ?? 0;
            if ($continuation !== self::WAIT_PC && $continuation !== self::WAIT_SUPERVISOR_RETURN) {
                // A wrapper resumes after the switch with its return address still on the caller's stack.
                $registers = ($this->runSubroutine)($this, null, $registers);
            }
        } finally {
            if ($this->task->state !== TaskState::Removed) {
                $this->guestInterrupts->setMasterEnabled(false);
                $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
            }
        }
        $registers['a5'] = $registers['a0'] ?? 0;
    }

    /** @param array<string, int> $registers */
    private function completeSignalPost(array &$registers, int $pc): void
    {
        $address = $registers['a1'] ?? 0;
        $reschedule = $pc === self::SIGNAL_EXCEPTION;
        $target = $pc === self::SIGNAL_DONE ? null : $this->tasks->mappedTask($address);
        if ($target?->state === TaskState::Waiting) {
            $registers['pc'] = self::SIGNAL_UNLINK;

            return;
        }
        $this->enableFromGuest($registers);
        $this->continuePostSignal($registers, $reschedule);
    }

    /** @param array<string, int> $registers */
    private function finishSignalWake(array &$registers): void
    {
        $address = $registers['a1'] ?? 0;
        $target = $this->tasks->mappedTask($address);
        if ($target !== null && $this->exec->wakeForGuestSignal($target)) {
            $this->tasks->acknowledgeWaitUnlink($address);
            $this->tasks->beginGuestReadyInsertion($address);
            $this->signalReadyInsertions[$registers['a7'] ?? 0] = $address;
            $registers['pc'] = self::SIGNAL_ENQUEUE;

            return;
        }

        $this->enableFromGuest($registers);
        $this->continuePostSignal($registers, ($registers['d1'] ?? 0) !== 0);
    }

    /** @param array<string, int> $registers */
    private function continuePostSignal(array &$registers, bool $reschedule): void
    {
        if ($reschedule) {
            // The patch must see the posted signals and ready queue before a peer can run.
            $this->deferGuestDispatch();
        }
        $registers['pc'] = $reschedule ? self::POST_SIGNAL_RELOAD : self::POST_SIGNAL_RETURN;
    }

    /** @param array<string, int> $registers */
    private function finishPostSignal(array &$registers): void
    {
        $this->signalRescheduleReturns[] = [
            'slot' => $registers['a7'] ?? 0,
            'mode' => ($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR,
        ];
        $registers['pc'] = (($registers['a6'] ?? 0) - self::RESCHEDULE_OFFSET) & 0xFFFFFFFF;
    }

    /** @return (\Closure(int, int, int): bool)|null */
    public function signalRescheduleReturnCheck(): ?\Closure
    {
        return $this->signalRescheduleReturns === [] ? null : $this->hasSignalRescheduleReturned(...);
    }

    private function hasSignalRescheduleReturned(int $pc, int $stack, int $status): bool
    {
        $frame = end($this->signalRescheduleReturns);

        return $frame !== false
            && ($status & GuestSupervisor::SUPERVISOR) === $frame['mode']
            && $stack >= $frame['slot'] + 4
            && $pc === $this->memory->readLong($frame['slot']);
    }

    /** @param array<string, int> $registers */
    public function completeSignalRescheduleReturns(array $registers): void
    {
        while ($this->hasSignalRescheduleReturned($registers['pc'] ?? 0, $registers['a7'] ?? 0, $registers['sr'] ?? 0)) {
            array_pop($this->signalRescheduleReturns);
            $this->permitGuestDispatch();
        }
    }

    /** @param array<string, int> $registers */
    private function resumeSignalAllocation(int $pc, array &$registers): void
    {
        $number = $registers['d0'] ?? 0;
        $allocated = $registers['d1'] ?? 0;
        if ($pc === self::ALLOC_SIGNAL_SELECT) {
            $automatic = ($number & 0xFF) === 0xFF;
            $bit = $automatic ? 31 : ($number & 31);
            while ($automatic && $bit >= 0 && ($allocated & (1 << $bit)) !== 0) {
                --$bit;
            }
            if ($bit < 0 || ($allocated & (1 << $bit)) !== 0) {
                $this->setLongResult($registers, -1);
                $registers['pc'] = self::ALLOC_SIGNAL_RETURN;

                return;
            }
            $registers['d0'] = $automatic ? $bit : $number;
            $registers['d1'] = $allocated | (1 << $bit);
            $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 4
                | ($automatic ? 0 : $this->signalNumberFlags($number));
            $registers['pc'] = self::ALLOC_SIGNAL_STORE;
        } elseif ($pc === self::ALLOC_SIGNAL_MASK) {
            $registers['d1'] = 0xFFFFFFFF ^ (1 << ($number & 31));
            $this->setLongConditionCodes($registers, -1);
            $registers['pc'] = self::ALLOC_SIGNAL_CLEAR;
        } elseif ($pc === self::FREE_SIGNAL_CLEAR) {
            $mask = 1 << ($number & 31);
            $flags = $registers['ccr'] ?? 0;
            $registers['d1'] = $allocated & ~$mask;
            $registers['ccr'] = ($flags & ~4) | (($allocated & $mask) === 0 ? 4 : 0);
            $registers['pc'] = self::FREE_SIGNAL_STORE;
        }
    }

    /** @param array<string, int> $registers exec.library FreeSignal(). */
    private function freeSignal(array &$registers, int $number): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | $this->signalNumberFlags($number);
        if (($number & 0xFF) === 0xFF) {
            return;
        }
        $registers['pc'] = self::FREE_SIGNAL_START;
    }

    private function signalNumberFlags(int $number): int
    {
        $byte = $number & 0xFF;
        if ($byte === 0xFF) {
            return 4;
        }

        return 1 | ($byte >= 0x7F ? 8 : 0) | ($byte === 0x7F ? 2 : 0);
    }

    /** @param array<string, int> $registers */
    private function updateTrapAllocation(array &$registers, bool $release): void
    {
        $number = $registers['d0'] ?? 0;
        $allocated = $registers['d1'] ?? 0;
        $flags = $registers['ccr'] ?? 0;
        $bit = $number & 31;
        if ($release) {
            $mask = 1 << $bit;
            $registers['d1'] = $allocated & ~$mask;
            $registers['ccr'] = ($flags & ~4) | (($allocated & $mask) === 0 ? 4 : 0);
        } else {
            $automatic = ($number & 0xFF) === 0xFF;
            $bit = $automatic ? 15 : $bit;
            while ($automatic && $bit >= 0 && ($allocated & (1 << $bit)) !== 0) {
                --$bit;
            }
            if ($bit < 0 || ($allocated & (1 << $bit)) !== 0) {
                $this->setLongResult($registers, -1);
            } else {
                $registers['d1'] = $allocated | (1 << $bit);
                $registers['d0'] = $automatic ? $bit : $number;
                $registers['ccr'] = ($flags & 0x10) | 4 | ($automatic ? 0 : $this->signalNumberFlags($number));
            }
        }
        $registers['pc'] = self::TRAP_WRITE_WORD;
    }

    public function recordDispatch(): void
    {
        $this->memory->writeWord(self::QUANTUM_REMAINING, $this->memory->readWord(self::QUANTUM));
        $this->memory->writeWord(self::SYS_FLAGS, $this->memory->readWord(self::SYS_FLAGS) & ~self::QUANTUM_EXPIRED);
        $this->memory->writeLong(self::DISPATCH_COUNT, $this->memory->readLong(self::DISPATCH_COUNT) + 1);
    }

    /** @param array<string, int> $registers */
    public function enterDispatchBookkeeping(array &$registers, int $task, int $base): void
    {
        $this->supervisor->enterInterrupt($registers, 7);
        $registers['a3'] = $task;
        $registers['a6'] = $base;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestDispatch::SELECTED);
    }

    public static function recordIdle(Memory $memory): void
    {
        $memory->writeLong(self::IDLE_COUNT, $memory->readLong(self::IDLE_COUNT) + 1);
        self::requestScheduleAttention($memory);
    }

    /** @return \Closure(): void Restores the outgoing context if the switch is cancelled. */
    public function beginTaskSwitch(int $task, bool $guestPublishesState): \Closure
    {
        $this->tasks->finishScheduledReadyInsertion($task, committed: true);
        $savedNestAddress = $task + GuestTasks::INTERRUPT_DISABLE_NEST;
        $previousSave = $this->memory->readWord($savedNestAddress);
        $previousStack = $this->tasks->stackPointer($task);
        $reset = $this->pendingSwitchReset;
        $this->pendingSwitchReset = null;
        $nest = $reset['nest'] ?? $this->nestingWord();
        $restoreMaster = $reset['master'] ?? $this->guestInterrupts->preserveMasterState();
        if (!$guestPublishesState) {
            $this->memory->writeWord($savedNestAddress, $nest);
            $this->setTaskDisableNest(-1);
            $this->setInterruptDisableNest(-1);
            $this->guestInterrupts->setMasterEnabled(true);
        }

        return function () use ($task, $nest, $savedNestAddress, $previousSave, $previousStack, $restoreMaster): void {
            $this->setTaskDisableNest($nest);
            $this->setInterruptDisableNest($nest >> 8);
            $this->memory->writeWord($savedNestAddress, $previousSave);
            $this->tasks->setStackPointer($task, $previousStack);
            $restoreMaster();
        };
    }

    /**
     * @param array<string, int> $registers
     * @param PreparedSwitch $prepared
     */
    public function enterPreparedSwitchPublication(array &$registers, array $prepared): void
    {
        $this->supervisor->enterInterrupt($registers, 0);
        $registers['ccr'] = 0;
        $registers['a5'] = $prepared['frame'];
        $registers['a6'] = $prepared['base'];
        $registers['d0'] = $prepared['d0'];
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSwitch::PUBLISH);
    }

    public function restoreTaskNesting(int $task): void
    {
        $nest = $this->memory->readWord($task + GuestTasks::INTERRUPT_DISABLE_NEST);
        $this->setTaskDisableNest($nest);
        $this->setInterruptDisableNest($nest >> 8);
        $this->guestInterrupts->setMasterEnabled(true);
        if ($this->disableDepth > 0) {
            $this->guestInterrupts->maskForExec();
        }
    }

    public function readTaskNesting(): void
    {
        $nest = $this->memory->readByte(self::TASK_DISABLE_NEST);
        if ($nest !== (($this->forbidDepth - 1) & 0xFF)) {
            $this->setTaskDisableNest($nest);
        }
        $nest = $this->memory->readByte(self::INTERRUPT_DISABLE_NEST);
        if ($nest !== (($this->disableDepth - 1) & 0xFF)) {
            $this->setInterruptDisableNest($nest);
        }
    }

    private function nestingWord(): int
    {
        return (($this->disableDepth - 1) & 0xFF) << 8 | (($this->forbidDepth - 1) & 0xFF);
    }

    /** @param array<string, int> $registers exec.library AddTask(). */
    private function queueGuestTask(array $registers): void
    {
        $address = $registers['a1'] ?? 0;
        // Keep the new task from running before the guest Reschedule hook.
        $this->deferGuestDispatch();
        $this->tasks->beginGuestReadyInsertion($address);
        try {
            ($this->addGuestTask)($address, $this->tasks->extensionOf($address));
            $this->tasks->publishReadyHead();
        } catch (\Throwable $error) {
            $this->tasks->cancelGuestReadyInsertion($address);
            $this->permitGuestDispatch();
            throw $error;
        }
    }

    private function deferGuestDispatch(): void
    {
        ++$this->dispatchDeferrals;
        $this->exec->forbid();
    }

    private function permitGuestDispatch(): void
    {
        --$this->dispatchDeferrals;
        Exec::atomic($this->exec->permit(...));
    }

    /** @param array<string, int> $registers exec.library default task finaliser. */
    private function exitTask(array &$registers): void
    {
        $registers['a6'] = $this->memory->readLong(4);
        $registers['a1'] = 0;
        $this->remTask($registers, 0);
    }

    /** @param array<string, int> $registers exec.library RemTask(). */
    private function remTask(array &$registers, int $address): void
    {
        $base = $registers['a6'] ?? self::SYS_BASE;
        $current = $this->memory->readLong($base + self::THIS_TASK - self::SYS_BASE);
        $self = $address === 0 || $address === $current;
        $task = $self ? $this->task : $this->tasks->resolve($address);
        if ($task->state === TaskState::Removed) {
            return;
        }
        if ($self) {
            $this->exec->beginCurrentTaskRemoval();
            $this->removeTaskMemory($registers, $current, self: true);

            return;
        }
        $previousState = $task->state;
        $this->tasks->keepRecordDuringTeardown($address, function () use ($task, $address, $previousState, &$registers): void {
            $this->exec->removeGuestTask($task, function () use ($address, $previousState, &$registers): void {
                $this->tasks->acknowledgeTaskRemoval($address, $previousState);
                $this->removeTaskMemory($registers, $address, self: false);
            });
        });
    }

    /** @param array<string, int> $registers */
    private function removeTaskMemory(array &$registers, int $address, bool $self): void
    {
        $returnPc = $registers['pc'] ?? 0;
        $this->pushGuestRegisters($registers, ['d2', 'd3', 'd4']);
        $registers['d3'] = $address;
        $registers['pc'] = $this->memory->bridgeCodeAddress($self ? GuestTaskRemoval::START : GuestTaskRemoval::UNLINK);
        $registers = ($this->runSubroutine)($this, null, $registers);

        if (!$self) {
            $this->setLongResult($registers, 0);
            $this->popGuestRegisters($registers, $registers['a7'] ?? 0, ['d2', 'd3', 'd4']);
            $registers['pc'] = $returnPc;

            return;
        }
        $this->setLongConditionCodes($registers, 0);
        $this->removalSupervisorHandoff = true;
        $registers['a5'] = self::RETURN_PC + self::REM_TASK_DISPATCH_OFFSET;
        $registers['pc'] = ($registers['a6'] ?? self::SYS_BASE) - self::SUPERVISOR_OFFSET;
    }

    /** @param array<string, int> $registers exec.library Dispatch(). */
    private function dispatch(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestDispatch::START);
    }

    /** @param array<string, int> $registers */
    private function finishDispatch(array $registers): void
    {
        $base = $registers['a6'] ?? self::SYS_BASE;
        if ($base === self::SYS_BASE) {
            $this->tasks->publishReadyHead();
        }
        $registers['sr'] = GuestSupervisor::SUPERVISOR | 7;
        $registers['ccr'] = 0;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestDispatch::READ_READY);
        $selected = ($this->runSubroutine)($this, null, $registers);
        $address = $selected['a3'] ?? 0;
        $next = ($selected['d0'] ?? 0) === 0 ? null : $this->tasks->mappedTask($address);
        $ready = null;
        $idle = ($selected['d0'] ?? 0) === 0 && $this->exec->guestReadyHead() === null;
        if ($next?->state === TaskState::Ready) {
            $selected['pc'] = $this->memory->bridgeCodeAddress(GuestDispatch::UNLINK_READY);
            $selected = ($this->runSubroutine)($this, null, $selected);
            $ready = [
                'task' => $address,
                'a0' => $selected['a0'] ?? 0,
                'a1' => $selected['a1'] ?? 0,
                'd0' => $selected['d0'] ?? 0,
                'canonical' => ($selected['a0'] ?? 0) === GuestTasks::READY_LIST && $this->exec->isGuestReadyHead($next),
            ];
        } elseif ($idle) {
            $selected['pc'] = $this->memory->bridgeCodeAddress(GuestDispatch::IDLE);
            $selected = ($this->runSubroutine)($this, null, $selected);
        }
        if ($this->task->state !== TaskState::Removed) {
            $this->exec->beginCurrentTaskRemoval();
        }
        $this->setTaskDisableNest(-1);
        $this->setInterruptDisableNest(-1);
        $this->guestInterrupts->setMasterEnabled(true);
        Exec::atomic($this->wakeGuestInterrupts);
        $cancelLaunch = ($this->latchLaunchEntry)($selected['a4'] ?? 0, $selected['a6'] ?? self::SYS_BASE, $ready, $idle ? $selected : null);
        try {
            $this->exec->dispatchRemovedTask($next);
        } catch (\Throwable $error) {
            $cancelLaunch();

            throw $error;
        }
    }

    /** @param array<string, int> $registers */
    private function dispatchAfterRemoval(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $this->removalSupervisorHandoff = false;
        $base = $registers['a6'] ?? self::SYS_BASE;
        $attention = $this->signedWord($this->memory->readWord($base + self::ATTN_FLAGS_OFFSET));
        $this->setLongConditionCodes($registers, $attention);
        $registers['a7'] = ($registers['a7'] ?? 0) + ($attention < 0 ? 8 : 6);
        $registers['pc'] = $base - self::DISPATCH_OFFSET;
    }

    private function disableInterrupts(): void
    {
        $this->guestInterrupts->maskForExec();
        $this->setInterruptDisableNest($this->disableDepth);
    }

    private function enableInterrupts(): void
    {
        $previousDepth = $this->disableDepth;
        $this->setInterruptDisableNest($previousDepth - 2);
        if ($previousDepth <= 1) {
            $this->guestInterrupts->setMasterEnabled(true);
        }
    }

    private function setInterruptDisableNest(int $nest): void
    {
        $depth = $this->signedByte($nest) + 1;
        if ($depth > 0 && $this->disableDepth <= 0) {
            $this->exec->forbid();
        } elseif ($depth <= 0 && $this->disableDepth > 0) {
            ++$this->interruptPermits;
        }
        $this->disableDepth = $depth;
        $this->memory->writeByte(self::INTERRUPT_DISABLE_NEST, $nest);
    }

    /** @param array<string, int> $registers */
    private function startDisable(array &$registers): void
    {
        $this->guestInterrupts->maskForExec();
        $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
        $registers['pc'] = self::DISABLE_UPDATE_NEST;
    }

    /** @param array<string, int> $registers */
    private function finishEnable(array &$registers): void
    {
        $flags = $registers['ccr'] ?? 0;
        $negative = ($flags & 8) !== 0;
        $overflow = ($flags & 2) !== 0;
        if ($negative !== $overflow) {
            $this->guestInterrupts->setMasterEnabled(true);
            $registers['ccr'] = ($flags & 0x10) | 8;
        }
        $registers['pc'] = self::ENABLE_CHECK_NEST + 2;
    }

    /** @param array<string, int> $registers exec.library Disable(). */
    private function disableFromGuest(array &$registers): void
    {
        $this->disableInterrupts();
        $this->setIncrementByteConditionCodes($registers, ($this->disableDepth - 1) & 0xFF);
    }

    /** @param array<string, int> $registers */
    private function setIncrementByteConditionCodes(array &$registers, int $count): void
    {
        $registers['ccr'] = match (true) {
            $count === 0 => 0x15, // The nesting byte wraps from $FF to zero.
            $count === 0x80 => 0x0A,
            $count > 0x80 => 0x08,
            default => 0,
        };
    }

    /** @param array<string, int> $registers exec.library Enable(). */
    private function enableFromGuest(array &$registers): void
    {
        $count = ($this->disableDepth - 1) & 0xFF;
        $this->enableInterrupts();

        $registers['ccr'] = $this->enableConditionCodes($count);
    }

    private function enableConditionCodes(int $count): int
    {
        return match (true) {
            $count === 0 => 0x18, // The interrupt-enable register write preserves extend from the decrement.
            $count === 1 => 0x04,
            $count >= 0x80 => 0x08,
            default => 0,
        };
    }

    private function finishInterruptServerRemoval(int $stack): void
    {
        $node = $this->listRemovals[$stack] ?? throw new \LogicException('Interrupt server removal has no node');
        unset($this->listRemovals[$stack]);
        $this->guestInterrupts->unpublishServer($node);
    }

    /** @param array<string, int> $registers */
    public function interruptBoundary(array &$registers): void
    {
        $this->memory->writeWord(self::INTERRUPT_DISABLE_NEST, $this->nestingWord());
        $status = $registers['sr'] ?? 0;
        $this->task->setGuestSoftwareInterruptMask(!$this->guestInterrupts->softwareInterruptsEnabled($status));
        $entry = $this->exceptionEntry;
        if (($entry !== null && $entry['vector'] !== self::TRACE_VECTOR)
            || ($registers['pc'] ?? 0) === self::RETURN_PC + self::CALLBACK_RETURN_OFFSET
        ) {
            return;
        }
        $interrupt = $this->guestInterrupts->pendingInterrupt($status);
        if ($interrupt !== null) {
            if ($this->finishExceptionEntry($registers)) {
                $this->enterInterrupt($registers, $interrupt['source'], $interrupt['level']);
            }

            return;
        }
        if ($entry !== null) {
            return;
        }
        $supervisor = ($status & GuestSupervisor::SUPERVISOR) !== 0;
        $schedulingThroughSupervisor = $this->isSchedulingThroughSupervisor($registers['pc'] ?? 0);
        $scheduled = $this->scheduleAfterReturn;
        $schedule = $scheduled !== null && $this->interruptDepth === 0 && !$supervisor;
        $this->exec->interrupts->dispatchPending(deferPreemption: $supervisor || $schedulingThroughSupervisor || $schedule);
        while ($this->interruptPermits > 0) {
            --$this->interruptPermits;
            if ($supervisor || $schedulingThroughSupervisor || $schedule || !$this->guestInterrupts->masterEnabled()) {
                Exec::atomic($this->exec->permit(...));
            } else {
                $this->exec->permit();
            }
        }
        if ($schedule) {
            $this->scheduleAfterReturn = null;
            $this->scheduleReadyTasks($scheduled);
        }
    }

    /** @param array<string, int> $registers */
    public function completeGuestExceptionReturn(int $frame, array &$registers): void
    {
        $stack = (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0 ? 'ssp' : 'a7';
        $registers[$stack] = $this->supervisor->finishFrame($frame);
        $this->completeExceptionReturn($frame);
        if (isset($this->scheduleReturns[$frame])) {
            $this->scheduleAfterReturn = $this->scheduleReturns[$frame];
            unset($this->scheduleReturns[$frame]);
            $this->interruptBoundary($registers);
        } elseif ($this->standaloneSwitchFrame === $frame) {
            $this->standaloneSwitchFrame = null;
            try {
                $this->exec->switchGuestTask($this->guestNestingHolds());
            } finally {
                $this->cancelPreparedSwitch();
            }
        }
    }

    private function completeExceptionReturn(int $frame): void
    {
        $stock = end($this->stockInterruptFrames);
        if ($stock !== false && $stock['frame'] === $frame) {
            array_pop($this->stockInterruptFrames);
            foreach (array_splice($this->callbackFrames, $stock['callbackDepth']) as $callback) {
                foreach ($callback['pins'] as $block) {
                    $this->memory->unpin($block);
                }
                $callback['permit']?->__invoke();
                if ($callback['forbid']) {
                    $this->permit();
                }
            }
            --$this->interruptDepth;
            ++$this->interruptPermits;
        }
        if (end($this->cpuExceptionFrames) === $frame) {
            array_pop($this->cpuExceptionFrames);
            ++$this->interruptPermits;

            return;
        }
        $interrupt = end($this->rawInterruptFrames);
        if ($interrupt !== false && $frame === $interrupt['frame']) {
            array_pop($this->rawInterruptFrames);
            --$this->interruptDepth;
            ++$this->interruptPermits;
        }
    }

    /** @param array<string, int> $registers */
    private function enterInterrupt(array &$registers, int $source, int $level): void
    {
        $vector = GuestInterrupts::cpuVector($source, $level);
        $vectorAddress = (($this->vectorBase)() + $vector * 4) & 0xFFFFFFFF;
        ++$this->interruptDepth;
        $this->exec->forbid();
        $frame = $this->stackException($registers, $level);
        $this->rawInterruptFrames[] = ['frame' => $frame, 'source' => $source];
        try {
            $handler = $this->guestInterrupts->cpuHandler($source, $vectorAddress);
        } catch (BusFault $fault) {
            $this->exceptionEntryBusFault($registers, $vector, $vectorAddress, $fault->address, program: false);

            return;
        }
        if ($handler === null) {
            array_pop($this->rawInterruptFrames);
            $this->dispatchStockInterrupt($registers, $source, $frame);
        } else {
            $this->enterExceptionHandler($registers, $vector, $vectorAddress, $handler);
        }
    }

    /** @param array<string, int> $registers */
    public function enterCpuException(
        array &$registers,
        int $vector,
        ?string $busFaultPrefix = null,
        bool $traceAfter = false,
    ): void {
        if ($vector === BusFault::VECTOR && $this->isAlertSaveFault($registers)
            && (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0) {
            $size = 6 + strlen($busFaultPrefix ?? '');
            if (!$this->memory->isRamRange(($registers['a7'] ?? 0) - $size, $size)) {
                $this->retryAlertOnEmergencyStack($registers);

                return;
            }
        }
        $vectorAddress = (($this->vectorBase)() + $vector * 4) & 0xFFFFFFFF;
        $supervisorEntry = $vector === 8 ? $this->supervisorEntryProfile($registers['pc'] ?? 0) : null;
        if ($supervisorEntry !== null) {
            try {
                $this->supervisor->stackPrivilegeCall($registers, $supervisorEntry);
            } catch (BusFault) {
                $this->restartAfterBusFault();
            }
        } else {
            $this->exec->forbid();
            $this->cpuExceptionFrames[] = $this->stackException($registers, prefix: $busFaultPrefix);
        }
        try {
            $handler = $this->memory->readLong($vectorAddress);
        } catch (BusFault $fault) {
            $this->exceptionEntryBusFault($registers, $vector, $vectorAddress, $fault->address, program: false);

            return;
        }
        if ($handler === 0) {
            $this->taskTrap($registers, $vector);
        } elseif ($vector === self::TRACE_VECTOR && $handler === self::DEBUG_TRACE_PC) {
            // SAD collects the interrupted register state in its own frame.
            array_pop($this->cpuExceptionFrames);
            $this->supervisor->returnFromException($registers);
            Exec::atomic($this->exec->permit(...));
            $this->debug($registers, fromTrace: true);
        } else {
            $this->enterExceptionHandler($registers, $vector, $vectorAddress, $handler);
        }
        if ($traceAfter && $this->finishExceptionEntry($registers)) {
            $this->trace($registers);
        }
    }

    /** @param array<string, int> $registers */
    private function stackException(array &$registers, ?int $level = null, ?string $prefix = null): int
    {
        try {
            return $this->supervisor->stackException($registers, $level, $prefix);
        } catch (BusFault) {
            $this->restartAfterBusFault();
        }
    }

    /** @param array<string, int> $registers */
    private function enterExceptionHandler(array &$registers, int $vector, int $vectorAddress, int $handler): void
    {
        $registers['pc'] = $handler;
        if (!self::isStubPc($handler)) {
            $this->exceptionEntry = ['vector' => $vector, 'address' => $vectorAddress];
        }
    }

    /** @return array{vector: int, address: int}|null */
    public function takeExceptionEntry(): ?array
    {
        $entry = $this->exceptionEntry;
        $this->exceptionEntry = null;

        return $entry;
    }

    /** @param array<string, int> $registers */
    private function finishExceptionEntry(array &$registers): bool
    {
        // A nested exception can stack the handler's PC before the handler executes.
        $entry = $this->takeExceptionEntry();
        if ($entry !== null) {
            try {
                $this->memory->readWord($registers['pc'] ?? 0);
            } catch (BusFault) {
                $this->handleExceptionFetchFault($registers, $entry);

                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, int> $registers
     * @param array{vector: int, address: int} $entry
     */
    public function handleExceptionFetchFault(array &$registers, array $entry): void
    {
        $this->exceptionEntryBusFault($registers, $entry['vector'], $entry['address'], $registers['pc'] ?? 0, program: true);
    }

    /** @param array<string, int> $registers */
    private function exceptionEntryBusFault(array &$registers, int $vector, int $vectorAddress, int $address, bool $program): void
    {
        if ($vector === BusFault::VECTOR) {
            $this->restartAfterBusFault();
        }
        $registers['pc'] = $vectorAddress;
        $status = ($program ? 0x16 : 0x15) | (GuestSupervisor::isInstructionTrap($vector) ? 0 : 8);
        $this->enterCpuException($registers, BusFault::VECTOR, pack('nNn', $status, $address, 0));
    }

    private function restartAfterBusFault(): never
    {
        $this->fatalAlert = $this->activeAlert !== null ? $this->currentFatalAlert() : [
            'number' => self::DEAD_END | ($this->alertEntryNumber ?? BusFault::VECTOR),
            'taskAddress' => $this->memory->readLong(self::THIS_TASK),
        ];
        $this->reboot();
    }

    /**
     * @param array<string, int> $registers
     * @param array{a0: int, a1: int, d0: int}|null $ready
     */
    public function enterTaskHook(
        array &$registers, int $entry, int $task, ?int $launchFlags = null, int $dispatchBase = self::SYS_BASE, ?array $ready = null,
    ): void
    {
        $this->enterTaskSupervisorContext($registers, $entry, $task);
        if ($launchFlags !== null) {
            $registers['a6'] = $dispatchBase;
            $this->setTaskDispatchRegisters($registers, $launchFlags, $ready);
            $registers['d2'] = (($registers['d2'] ?? 0) & 0xFFFFFF00) | $launchFlags;

            return;
        }
        $nesting = $this->memory->readWord($task + GuestTasks::INTERRUPT_DISABLE_NEST);
        $registers['d0'] = (($registers['d0'] ?? 0) & 0xFFFF0000) | $nesting;
        $registers['ccr'] = ($this->tasks->stackPointer($task) & 0x80000000) !== 0 ? 8 : 0;
    }

    /** @param array<string, int> $registers */
    private function enterTaskSupervisorContext(array &$registers, int $entry, int $task): void
    {
        $this->supervisor->enterInterrupt($registers, 0);
        $registers['pc'] = $entry;
        $registers['a3'] = $task;
        $registers['a4'] = $this->memory->readLong(self::LAUNCH_POINT);
        $registers['a5'] = $entry;
        $registers['a6'] = self::SYS_BASE;
    }

    /**
     * @param array<string, int> $registers
     * @param array{a0: int, a1: int, d0: int}|null $ready
     */
    public function enterTaskLaunch(
        array &$registers, int $entry, int $task, int $launchFlags, int $dispatchBase = self::SYS_BASE, ?array $ready = null,
    ): void
    {
        $this->enterTaskSupervisorContext($registers, $entry, $task);
        $registers['a6'] = $dispatchBase;
        $this->setTaskDispatchRegisters($registers, $launchFlags, $ready);
        $registers['a4'] = $entry;
        $registers['a5'] = $this->tasks->stackPointer($task);
    }

    /** @param array<string, int> $registers */
    private function finishTaskLaunchHook(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $options = ($registers['d2'] ?? 0) & 0xFF;
        $registers['d0'] = (($registers['d0'] ?? 0) & 0xFFFFFF00) | $options;
        $this->setLongConditionCodes($registers, $this->signedByte($options));
        $registers['ccr'] = (($registers['ccr'] ?? 0) & ~4) | (($options & GuestTasks::EXCEPTION_PENDING) === 0 ? 4 : 0);
        $registers['pc'] = self::RETURN_PC;
    }

    /** @param array<string, int> $registers */
    private function resumeTaskLaunch(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['a5'] = $this->tasks->stackPointer($registers['a3'] ?? 0);
        $registers['pc'] = $registers['a4'] ?? self::LAUNCH_PC;
    }

    /**
     * @param array<string, int> $registers
     * @param array{a0: int, a1: int, d0: int}|null $ready
     */
    private function setTaskDispatchRegisters(array &$registers, int $launchFlags, ?array $ready): void
    {
        $this->tasks->refreshQueues(includeUnmapped: true);
        if ($ready === null) {
            $list = (($registers['a6'] ?? self::SYS_BASE) + GuestTasks::READY_LIST - self::SYS_BASE) & 0xFFFFFFFF;
            $successor = $this->memory->readLong($list);
            $ready = ['a0' => $list, 'a1' => $successor, 'd0' => $successor];
        }
        $registers['a0'] = $ready['a0'];
        $registers['a1'] = $ready['a1'];
        $registers['d0'] = ($ready['d0'] & 0xFFFFFF00) | $launchFlags;
        $registers['ccr'] = $this->memory->readLong(self::DISPATCH_COUNT) === 0 ? 0x10 : 0;
        $this->setLongConditionCodes($registers, $this->signedByte($launchFlags));
    }

    /** @param array<string, int> $registers exec.library Launch(). */
    private function launchTask(array &$registers, int $frame): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['ssp'] = $registers['a7'] ?? 0;
        $this->tasks->restoreSchedulerFrame($this->memory->readLong(self::THIS_TASK), $frame, $registers);
    }

    /** @param array<string, int> $registers */
    private function taskTrap(array &$registers, int $vector): void
    {
        $this->supervisor->requireSupervisor($registers);
        $frame = $registers['a7'] ?? 0;
        if ($vector === 8 && $this->supervisorEntryProfile($this->memory->readLong($frame + 2)) !== null) {
            $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSupervisorVectors::PRIVILEGE);

            return;
        }
        $task = $this->memory->readLong(self::THIS_TASK);
        $status = $frame + ($vector === BusFault::VECTOR ? GuestSupervisor::BUS_FAULT_PREFIX_SIZE : 0);
        $userMode = ($this->memory->readWord($status) & (GuestSupervisor::SUPERVISOR << 8)) === 0;
        $handler = $userMode ? $this->memory->readLong($task + GuestTasks::TRAP_CODE) : 0;
        $this->memory->writeLong($frame - 4, $vector);
        $registers['a7'] = $frame - 4;
        $registers['pc'] = $handler === 0 ? self::DEFAULT_TRAP_PC : $handler;
    }

    private function supervisorEntryProfile(int $pc): ?bool
    {
        return match ($pc) {
            $this->memory->bridgeCodeAddress(GuestSupervisorVectors::BASELINE) => false,
            $this->memory->bridgeCodeAddress(GuestSupervisorVectors::EXTENDED) => true,
            default => null,
        };
    }

    /** @param array<string, int> $registers */
    private function defaultTaskTrap(array &$registers): void
    {
        $sp = $registers['a7'] ?? 0;
        $number = $this->memory->readLong($sp);
        $registers['a7'] = $sp + 4 + ($number === BusFault::VECTOR ? GuestSupervisor::BUS_FAULT_PREFIX_SIZE : 0);
        // The default task exception handler enters here from user mode with a return address.
        if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0) {
            $this->completeExceptionReturn($this->supervisor->returnFromException($registers));
        }
        if ($number === BusFault::VECTOR && $this->isAlertSaveFault($registers)) {
            $this->retryAlertOnEmergencyStack($registers);

            return;
        }
        $this->alert($registers, self::DEAD_END | $number, fromException: true);
    }

    /** @param array<string, int> $registers */
    private function chainAutovector(array &$registers): void
    {
        $interrupt = end($this->rawInterruptFrames);
        if ($interrupt === false || $interrupt['source'] > 15) {
            throw new \LogicException('The Exec autovector entry requires a custom chip interrupt frame');
        }
        $source = $this->guestInterrupts->autovectorSource($interrupt['source']);
        if ($source === null) {
            $registers['pc'] = self::INTERRUPT_RTE;

            return;
        }
        ++$this->interruptDepth;
        $this->exec->forbid();
        $this->dispatchStockInterrupt($registers, $source, $registers['a7'] ?? 0);
    }

    /** @param array<string, int> $registers */
    private function dispatchStockInterrupt(array &$registers, int $source, int $frame): void
    {
        $sp = $frame - 4 * (count(self::INTERRUPT_SAVED_REGISTERS) + 1);
        $saved = array_map(static fn(string $register): int => $registers[$register] ?? 0, self::INTERRUPT_SAVED_REGISTERS);
        try {
            $this->memory->write($sp, pack('N*', self::SYS_BASE, ...$saved));
        } catch (BusFault) {
            $this->restartAfterBusFault();
        }
        $registers['pc'] = self::AUTOVECTOR_PC;
        $registers['a7'] = $sp;
        $registers['a6'] = self::SYS_BASE;
        $this->stockInterruptFrames[] = [
            'frame' => $frame,
            'depth' => $this->interruptDepth,
            'callbackDepth' => count($this->callbackFrames),
        ];
        $active = $this->guestInterrupts->activeBits();
        if ((GuestInterrupts::AUDIO_MASK & (1 << $source)) !== 0) {
            $this->dispatchAudioInterrupt($registers, $active);
        } else {
            $this->dispatchInterrupt($registers, $source, $active);
        }
    }

    /** @param array<string, int> $registers */
    private function dispatchInterrupt(array &$registers, int $source, int $active): void
    {
        $returnAddress = $this->interruptExitAddress($source);
        $handler = $this->guestInterrupts->vectorHandler($source);
        if ($handler === null) {
            $registers['pc'] = $returnAddress;

            return;
        }
        $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | $active;
        if ($source !== GuestInterrupts::NMI) {
            $this->setLongConditionCodes($registers, $active);
        }
        $registers['a0'] = GuestInterrupts::CUSTOM_BASE;
        $registers['a1'] = $handler['data'];
        $registers['a5'] = $handler['entry'];
        $this->enterCallback($registers, $handler['entry'], pins: $handler['pins'], returnAddress: $returnAddress);
    }

    /** @param array<string, int> $registers */
    private function enterSoftwareInterrupt(array &$registers): void
    {
        if (!$this->guestInterrupts->beginSoftInterrupts()) {
            $this->setLongConditionCodes($registers, 0);
            $this->popGuestRegisters($registers, $registers['a7'] ?? 0, ['pc']);

            return;
        }
        $this->dispatchSoftwareInterrupt($registers);
    }

    /** @param array<string, int> $registers */
    private function dispatchSoftwareInterrupt(array &$registers): void
    {
        while (($native = $this->exec->interrupts->pendingOrder()) !== null) {
            $guest = $this->guestInterrupts->pendingSoftwareOrder();
            if ($guest !== null && !Interrupts::runsBefore($native, $guest)) {
                break;
            }
            $registers['sr'] = GuestSupervisor::SUPERVISOR;
            try {
                $this->exec->interrupts->dispatchGuestHead();
            } catch (\Throwable $error) {
                $this->guestInterrupts->abortSoftInterrupts();
                throw $error;
            }
        }
        $handler = $this->guestInterrupts->takeSoftInterrupt();
        if ($handler === null) {
            $registers['sr'] = GuestSupervisor::SUPERVISOR | 1;
            $this->guestInterrupts->finishSoftInterrupts();
            $registers['d0'] = 0xFFFF;
            $registers['a0'] = GuestInterrupts::SOFT_LIST_SCAN_END;
            $registers['ccr'] = 8; // Negative flag from the interrupt-enable write.
            $this->popGuestRegisters($registers, $registers['a7'] ?? 0, ['pc']);

            return;
        }
        $registers['sr'] = GuestSupervisor::SUPERVISOR;
        $registers['ccr'] = 0;
        $registers['d0'] = $handler['band'];
        $registers['a0'] = $handler['list'];
        $registers['a1'] = $handler['data'];
        $registers['a5'] = $handler['entry'];
        $this->enterCallback($registers, $handler['entry'], function (array $result): array {
            $this->dispatchSoftwareInterrupt($result);

            return $result;
        }, $handler['pins'], outputRegisters: self::CALLBACK_SAVED_REGISTERS);
    }

    /** @param array<string, int> $registers */
    private function dispatchAudioInterrupt(array &$registers, int $active): void
    {
        $registers['a0'] = GuestInterrupts::CUSTOM_BASE;
        $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | $active;
        $this->setLongConditionCodes($registers, $active);
        $source = GuestInterrupts::audioSource($active);
        if ($source === null) {
            $registers['pc'] = (($registers['a6'] ?? self::SYS_BASE) - self::EXIT_INTERRUPT_OFFSET) & 0xFFFFFFFF;

            return;
        }
        $handler = $this->guestInterrupts->vectorHandler($source);
        if ($handler === null) {
            $this->resumeAudioInterrupt($registers);

            return;
        }
        $registers['a1'] = $handler['data'];
        $registers['a5'] = $handler['entry'];
        $this->enterCallback($registers, $handler['entry'], function (array $result): array {
            $this->resumeAudioInterrupt($result);

            return $result;
        }, $handler['pins'], outputRegisters: self::CALLBACK_SAVED_REGISTERS);
    }

    /** @param array<string, int> $registers */
    private function resumeAudioInterrupt(array &$registers): void
    {
        $registers['a6'] = $this->memory->readLong($registers['a7'] ?? 0);
        $this->dispatchAudioInterrupt($registers, $this->guestInterrupts->activeBits() & GuestInterrupts::AUDIO_MASK);
    }

    /** @param array<string, int> $registers */
    private function enterInterruptChain(array &$registers, int $chain): void
    {
        $this->pushGuestRegisters($registers, ['a1', 'a2']);
        $this->dispatchInterruptServer($registers, $chain);
    }

    /** @param array<string, int> $registers */
    private function dispatchInterruptServer(array &$registers, int $previous): void
    {
        $node = $this->memory->readLong($previous);
        $successor = $this->memory->readLong($node);
        if ($successor === 0) {
            $registers['d0'] = 0;
            $this->finishInterruptChain($registers);

            return;
        }
        $registers['a2'] = $node;
        $registers['d0'] = $successor;
        $this->setLongConditionCodes($registers, $successor);
        $handler = $this->guestInterrupts->serverHandler($node);
        $registers['a1'] = $handler['data'];
        $registers['a5'] = $handler['entry'];
        $this->enterCallback($registers, $handler['entry'], function (array $result): array {
            if ((($result['ccr'] ?? 0) & 4) !== 0) {
                $this->dispatchInterruptServer($result, $result['a2'] ?? 0);
            } else {
                $this->finishInterruptChain($result);
            }

            return $result;
        }, $handler['pins'], outputRegisters: self::CALLBACK_SAVED_REGISTERS);
    }

    /** @param array<string, int> $registers */
    private function finishInterruptChain(array &$registers): void
    {
        $sp = $registers['a7'] ?? 0;
        $chain = $this->memory->readLong($sp);
        $registers['a1'] = $chain;
        $request = $this->guestInterrupts->acknowledgeServerChain($chain);
        $this->setLongConditionCodes($registers, $this->signedWord($request));
        $this->popGuestRegisters($registers, $sp + 4, ['a2', 'pc']);
    }

    private function interruptExitAddress(int $source): int
    {
        return $source === GuestInterrupts::NMI
            ? self::RETURN_PC + self::EXIT_INTERRUPT_OFFSET
            : self::SYS_BASE - self::EXIT_INTERRUPT_OFFSET;
    }

    /** @param array<string, int> $registers exec.library ExitIntr(). */
    private function exitInterrupt(array &$registers): void
    {
        $interrupt = end($this->stockInterruptFrames);
        if ($interrupt === false || $interrupt['depth'] !== $this->interruptDepth) {
            throw new \LogicException('ExitIntr requires an active Exec interrupt');
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestInterruptVectors::EXIT);
    }

    /** @param array<string, int> $registers exec.library ReadGayle(). */
    private function readGayle(array &$registers): void
    {
        $this->setLongResult($registers, 0);
        $this->enterViaSupervisor($registers, self::READ_GAYLE_HANDLER_OFFSET);
    }

    /** @param array<string, int> $registers */
    private function applyGuestCacheControl(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        [$registers['d3'], $registers['d2']] = $this->memory->updateCacheControl(
            $registers['d2'] ?? 0,
            $registers['d0'] ?? 0,
            $registers['d1'] ?? 0,
            $registers['d4'] ?? 0,
        );
    }

    /** @param array<string, int> $registers */
    private function probeGayle(array &$registers): void
    {
        $this->supervisor->requireSupervisor($registers);
        $registers['a5'] = $registers['a0'] ?? 0;
        $registers['a0'] = GuestInterrupts::CUSTOM_BASE;
        $registers['a1'] = GuestInterrupts::GAYLE_ID;
        $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | 0x3F00;
        $registers['d0'] = $this->gayleId === 255 ? 0 : (($registers['d0'] ?? 0) & 0xFFFFFF00) | $this->gayleId;
        $this->supervisor->returnFromException($registers);
    }

    /** @param array<string, int> $registers exec.library ObtainQuickVector(). */
    private function obtainQuickVector(array &$registers): void
    {
        if (!$this->guestInterrupts->supportsQuickVectors()) {
            $this->setLongResult($registers, 0);

            return;
        }
        $registers['a1'] = $registers['a5'] ?? 0;
        $this->setLongConditionCodes($registers, $registers['a1']);
        $registers['a5'] = $this->memory->bridgeCodeAddress(GuestQuickVector::START);
        $registers['pc'] = ($registers['a6'] ?? self::SYS_BASE) - self::SUPERVISOR_OFFSET;
    }

    /** @param array<string, int> $registers */
    private function badQuickInterrupt(array &$registers): void
    {
        $stack = $this->pushGuestRegisters($registers, self::BAD_QUICK_ALERT_SAVED_REGISTERS) - 4;
        $this->memory->writeLong($stack, self::RETURN_PC + self::BAD_QUICK_ALERT_RETURN_OFFSET);
        $base = $this->memory->readLong(4);
        $registers['a7'] = $stack;
        $registers['d7'] = self::BAD_QUICK_INTERRUPT_ALERT;
        $registers['a6'] = $base;
        $this->setLongConditionCodes($registers, $base);
        $registers['pc'] = ($base - self::ALERT_OFFSET) & 0xFFFFFFFF;
    }

    /** @param array<string, int> $registers exec.library InitStruct(). */
    private function startInitStruct(array &$registers): void
    {
        $this->initStructFrames[] = ['mode' => 0, 'width' => 0, 'phase' => 'command'];
        $size = $registers['d0'] ?? 0;
        $words = ($size & 0xFFFF) >> 1;
        $registers['a0'] = $registers['a2'] ?? 0;
        $registers['d0'] = ($size & 0xFFFF0000) | ($words === 0 ? 0xFFFF : $words - 1);
        $registers['ccr'] = (($size & 1) !== 0 ? 0x11 : 0) | ($words === 0 ? 4 : 0);
        if ($words === 0) {
            $this->finishInitStructClear($registers);

            return;
        }
        $registers['pc'] = self::INIT_STRUCT_CLEAR_WORD;
    }

    /** @param array<string, int> $registers */
    private function resumeInitStructClear(array &$registers): void
    {
        $counter = $registers['d0'] ?? 0;
        $counter = ($counter & 0xFFFF0000) | (($counter - 1) & 0xFFFF);
        $registers['d0'] = $counter;
        if (($counter & 0xFFFF) !== 0xFFFF) {
            $registers['pc'] = self::INIT_STRUCT_CLEAR_WORD;

            return;
        }
        $this->finishInitStructClear($registers);
    }

    /** @param array<string, int> $registers */
    private function finishInitStructClear(array &$registers): void
    {
        $registers['a0'] = $registers['a2'] ?? 0;
        $this->readNextInitStructCommand($registers);
    }

    /** @param array<string, int> $registers */
    private function readNextInitStructCommand(array &$registers): void
    {
        $registers['d0'] = ($registers['d0'] ?? 0) & 0xFFFF0000;
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 4;
        $registers['pc'] = self::INIT_STRUCT_READ_COMMAND;
    }

    /** @param array<string, int> $registers */
    private function decodeInitStruct(array &$registers): void
    {
        $command = ($registers['d0'] ?? 0) & 0xFF;
        if ($command === 0) {
            array_pop($this->initStructFrames);

            return;
        }
        $index = count($this->initStructFrames) - 1;
        if (($command & 0x80) !== 0) {
            $frame = $this->initStructFrames[$index] ?? throw new \LogicException('InitStruct offset has no frame');
            $frame['mode'] = $command >> 6;
            $frame['phase'] = 'offset';
            $this->initStructFrames[$index] = $frame;
            $registers['d0'] = ($registers['d0'] ?? 0) & ~0x40;
            if (($command & 0x40) !== 0) {
                $registers['a1'] = (($registers['a1'] ?? 0) - 1) & 0xFFFFFFFF;
                $registers['pc'] = self::INIT_STRUCT_READ_LONG;
            } else {
                $registers['d1'] = 0;
                $this->setLongConditionCodes($registers, 0);
                $registers['pc'] = self::INIT_STRUCT_READ_BYTE;
            }

            return;
        }
        $this->startInitStructTransfer($registers);
    }

    /** @param array<string, int> $registers */
    private function startInitStructTransfer(array &$registers): void
    {
        $index = count($this->initStructFrames) - 1;
        $command = $registers['d0'] ?? 0;
        $count = $command & 15;
        $width = match (($command >> 4) & 3) {
            0 => 4, 1 => 2, 2 => 1, default => 0,
        };
        $repeat = ($command & 0x40) !== 0;
        $registers['d0'] = ($command & 0xFFFF0000) | (!$repeat && $width === 4 ? $count * 2 + 1 : $count);
        $extend = ($command & 4) !== 0;
        if ($width === 0) {
            $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | 0xFFFE;
            $registers['ccr'] = ($extend ? 0x10 : 0) | ($count === 0 ? 4 : 0);
            $registers['pc'] = self::INIT_STRUCT_AFTER_COMMAND;
            array_pop($this->initStructFrames);

            return;
        }
        $frame = $this->initStructFrames[$index] ?? throw new \LogicException('InitStruct transfer has no frame');
        $frame['width'] = $width;
        if ($width !== 1) {
            $table = $registers['a1'] ?? 0;
            $extend = $table === 0xFFFFFFFF;
            $registers['a1'] = ($table + 1) & 0xFFFFFFFE;
            $registers['d1'] = $registers['a1'];
        }
        $registers['ccr'] = ($extend ? 0x10 : 0) | ($count === 0 ? 4 : 0);
        if ($repeat) {
            if ($width === 1) {
                $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | 0xFF00;
            }
            $frame['phase'] = 'source';
            $this->initStructFrames[$index] = $frame;
            $registers['pc'] = match ($width) {
                1 => self::INIT_STRUCT_READ_BYTE,
                2 => self::INIT_STRUCT_READ_WORD,
                default => self::INIT_STRUCT_READ_LONG,
            };

            return;
        }
        $frame['phase'] = 'copy';
        $this->initStructFrames[$index] = $frame;
        $registers['pc'] = $width === 1 ? self::INIT_STRUCT_COPY_BYTE : self::INIT_STRUCT_COPY_WORD;
    }

    /** @param array<string, int> $registers */
    private function resumeInitStructTransfer(int $pc, array &$registers): void
    {
        if (!in_array($pc, self::INIT_STRUCT_TRANSFER_RETURNS, true)) {
            return;
        }
        $index = count($this->initStructFrames) - 1;
        $frame = $this->initStructFrames[$index] ?? throw new \LogicException('InitStruct transfer without a command');
        if ($pc === self::INIT_STRUCT_AFTER_BYTE || $pc === self::INIT_STRUCT_AFTER_WORD || $pc === self::INIT_STRUCT_AFTER_LONG) {
            if ($frame['phase'] === 'offset') {
                $offset = ($registers['d1'] ?? 0) & ($frame['mode'] === 3 ? 0xFFFFFF : 0xFF);
                $registers['d1'] = $offset;
                $registers['a0'] = (($registers['a2'] ?? 0) + $offset) & 0xFFFFFFFF;
                $this->startInitStructTransfer($registers);
            } else {
                $this->initStructFrames[$index]['phase'] = 'write';
                $registers['pc'] = match ($frame['width']) {
                    1 => self::INIT_STRUCT_WRITE_BYTE,
                    2 => self::INIT_STRUCT_WRITE_WORD,
                    4 => self::INIT_STRUCT_WRITE_LONG,
                    default => throw new \LogicException('Invalid InitStruct destination width'),
                };
            }

            return;
        }
        $counter = $registers['d0'] ?? 0;
        $counter = ($counter & 0xFFFF0000) | (($counter - 1) & 0xFFFF);
        $registers['d0'] = $counter;
        if (($counter & 0xFFFF) !== 0xFFFF) {
            $registers['pc'] = $pc - 2;

            return;
        }
        if ($frame['phase'] === 'copy' && $frame['width'] === 1) {
            $table = $registers['a1'] ?? 0;
            $registers['a1'] = ($table + 1) & 0xFFFFFFFE;
            $registers['d0'] = ($registers['a1'] & 0xFFFF0000) | ($registers['d0'] & 0xFFFF);
            $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | 0xFFD6;
            $registers['ccr'] = ($table === 0xFFFFFFFF ? 0x10 : 0) | (($registers['ccr'] ?? 0) & 0xF);
        }
        $this->readNextInitStructCommand($registers);
    }

    /** @param array<string, int> $registers exec.library MakeLibrary(). */
    private function makeLibrary(array &$registers): void
    {
        $registers['pc'] = self::MAKE_LIBRARY_SAVE_FRAME;
    }

    /** @param array<string, int> $registers */
    private function resumeMakeLibraryFrame(int $pc, array &$registers): void
    {
        if ($pc !== self::MAKE_LIBRARY_AFTER_SAVE) {
            return;
        }
        $vectors = $registers['a0'] ?? 0;
        $structure = $registers['a1'] ?? 0;
        $initializer = $registers['a2'] ?? 0;
        $size = $registers['d0'] ?? 0;
        $segList = $registers['d1'] ?? 0;
        $registers['d2'] = $size;
        $registers['d4'] = $vectors;
        $registers['d5'] = $structure;
        $registers['d6'] = $initializer;
        $registers['d7'] = $segList;
        if ($vectors === 0) {
            $registers['d3'] = 0;
            $this->allocateLibrary($registers);

            return;
        }
        $registers['a3'] = $vectors;
        $registers['d3'] = $registers['d0'] = 0xFFFFFFFF;
        $registers['pc'] = self::MAKE_LIBRARY_TEST_TABLE;
    }

    /** @param array<string, int> $registers */
    private function resumeMakeLibraryCount(int $pc, array &$registers): void
    {
        if ($pc === self::MAKE_LIBRARY_AFTER_TABLE_TEST) {
            if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                $registers['a3'] = (($registers['a3'] ?? 0) + 2) & 0xFFFFFFFF;
                $registers['pc'] = self::MAKE_LIBRARY_READ_RELATIVE;
            } else {
                $registers['pc'] = self::MAKE_LIBRARY_READ_ABSOLUTE;
            }

            return;
        }
        if ($pc !== self::MAKE_LIBRARY_AFTER_RELATIVE_READ && $pc !== self::MAKE_LIBRARY_AFTER_ABSOLUTE_READ) {
            return;
        }
        $counter = $registers['d3'] ?? 0;
        if ((($registers['ccr'] ?? 0) & 4) === 0) {
            $counter = ($counter & 0xFFFF0000) | (($counter - 1) & 0xFFFF);
            $registers['d3'] = $counter;
            if (($counter & 0xFFFF) !== 0xFFFF) {
                $registers['pc'] = $pc === self::MAKE_LIBRARY_AFTER_RELATIVE_READ
                    ? self::MAKE_LIBRARY_READ_RELATIVE
                    : self::MAKE_LIBRARY_READ_ABSOLUTE;

                return;
            }
        }
        $count = (~$counter) & 0xFFFF;
        $registers['d3'] = (($count * 6) + 3) & 0xFFFFFFFC;
        $this->allocateLibrary($registers);
    }

    /** @param array<string, int> $registers */
    private function allocateLibrary(array &$registers): void
    {
        $totalSize = ($registers['d2'] ?? 0) + ($registers['d3'] ?? 0);
        $registers['ccr'] = $totalSize > 0xFFFFFFFF ? 0x10 : 0;
        $registers['d0'] = $totalSize & 0xFFFFFFFF;
        $registers['d1'] = 0x10001;
        $registers['pc'] = self::MAKE_LIBRARY_CALL_ALLOC;
    }

    /** @param array<string, int> $registers */
    private function finishLibraryAllocation(array &$registers): void
    {
        $start = $registers['d0'] ?? 0;
        $this->setLongConditionCodes($registers, $start);
        if ($start === 0) {
            $registers['pc'] = self::MAKE_LIBRARY_RESTORE_FRAME;

            return;
        }
        $negativeSize = $registers['d3'] ?? 0;
        $registers['a3'] = ($start + $negativeSize) & 0xFFFFFFFF;
        $registers['pc'] = self::MAKE_LIBRARY_WRITE_NEGSIZE;
    }

    /** @param array<string, int> $registers */
    private function finishLibraryHeader(array &$registers): void
    {
        $vectors = $registers['d4'] ?? 0;
        if ($vectors === 0) {
            $this->initialiseLibrary($registers);

            return;
        }
        $registers['a0'] = $registers['a3'] ?? 0;
        $registers['a1'] = $vectors;
        $registers['a2'] = 0;
        $registers['pc'] = self::MAKE_LIBRARY_TEST_MODE;
    }

    /** @param array<string, int> $registers */
    private function resumeLibraryMode(array &$registers): void
    {
        if ((($registers['ccr'] ?? 0) & 4) !== 0) {
            $registers['a1'] = (($registers['a1'] ?? 0) + 2) & 0xFFFFFFFF;
            $registers['a2'] = $registers['d4'] ?? 0;
        }
        $registers['pc'] = self::MAKE_LIBRARY_CALL_FUNCTIONS;
    }

    /** @param array<string, int> $registers */
    private function initialiseLibrary(array &$registers): void
    {
        $structure = $registers['d5'] ?? 0;
        if ($structure !== 0) {
            $registers['a1'] = $structure;
            $registers['a2'] = $registers['a3'] ?? 0;
            $this->setLongResult($registers, 0);
            $registers['pc'] = self::MAKE_LIBRARY_CALL_STRUCT;
        } else {
            $this->finishMakeLibrary($registers);
        }
    }

    /** @param array<string, int> $registers */
    private function finishMakeLibrary(array &$registers): void
    {
        $registers['d0'] = $registers['a3'] ?? 0;
        $initializer = $registers['d6'] ?? 0;
        $this->setLongConditionCodes($registers, $initializer);
        if ($initializer === 0) {
            $registers['pc'] = self::MAKE_LIBRARY_RESTORE_FRAME;

            return;
        }
        $registers['pc'] = self::MAKE_LIBRARY_CALL_INIT;
    }

    /**
     * exec.library MakeFunctions().
     * @param array<string, int> $registers
     */
    private function makeFunctions(array &$registers, int $base, int $table, int $relativeTo): void
    {
        $registers['a0'] = $base;
        $registers['a1'] = $table;
        $registers['a2'] = $relativeTo;
        $registers['pc'] = self::MAKE_FUNCTIONS_SAVE_A3;
    }

    /** @param array<string, int> $registers */
    private function resumeMakeFunctions(int $pc, array &$registers): void
    {
        if ($pc === self::MAKE_FUNCTIONS_AFTER_SAVE) {
            $relativeTo = $registers['a2'] ?? 0;
            $registers['d0'] = 0;
            $registers['d1'] = $relativeTo;
            $this->setLongConditionCodes($registers, $relativeTo);
            $registers['pc'] = $relativeTo === 0 ? self::MAKE_FUNCTIONS_READ_ABSOLUTE : self::MAKE_FUNCTIONS_READ_RELATIVE;

            return;
        }
        if ($pc === self::MAKE_FUNCTIONS_AFTER_ABSOLUTE_READ || $pc === self::MAKE_FUNCTIONS_AFTER_RELATIVE_READ) {
            if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                $this->finishMakeFunctions($registers);

                return;
            }
            if ($pc === self::MAKE_FUNCTIONS_AFTER_RELATIVE_READ) {
                $offset = ($registers['d1'] ?? 0) & 0xFFFF;
                $registers['a3'] = (($registers['a2'] ?? 0) + ($offset < 0x8000 ? $offset : $offset - 0x10000)) & 0xFFFFFFFF;
                $registers['pc'] = self::MAKE_FUNCTIONS_WRITE_RELATIVE;
            } else {
                $registers['pc'] = self::MAKE_FUNCTIONS_WRITE_ABSOLUTE;
            }

            return;
        }
        if ($pc === self::MAKE_FUNCTIONS_AFTER_ABSOLUTE_WRITE) {
            $registers['pc'] = self::MAKE_FUNCTIONS_WRITE_ABSOLUTE_JUMP;

            return;
        }
        if ($pc === self::MAKE_FUNCTIONS_AFTER_RELATIVE_WRITE) {
            $registers['pc'] = self::MAKE_FUNCTIONS_WRITE_RELATIVE_JUMP;

            return;
        }
        if ($pc !== self::MAKE_FUNCTIONS_AFTER_ABSOLUTE_JUMP && $pc !== self::MAKE_FUNCTIONS_AFTER_RELATIVE_JUMP) {
            return;
        }
        $before = $registers['d0'] ?? 0;
        $length = ($before + 6) & 0xFFFFFFFF;
        $carry = $before + 6 > 0xFFFFFFFF;
        $overflow = ($before & 0x80000000) === 0 && ($length & 0x80000000) !== 0;
        $registers['d0'] = $length;
        $registers['ccr'] = ($carry ? 0x11 : 0) | ($length === 0 ? 4 : 0) | (($length & 0x80000000) !== 0 ? 8 : 0) | ($overflow ? 2 : 0);
        $registers['pc'] = $pc === self::MAKE_FUNCTIONS_AFTER_ABSOLUTE_JUMP
            ? self::MAKE_FUNCTIONS_READ_ABSOLUTE
            : self::MAKE_FUNCTIONS_READ_RELATIVE;
    }

    /** @param array<string, int> $registers */
    private function finishMakeFunctions(array &$registers): void
    {
        $registers['a3'] = $registers['d0'] ?? 0;
        $registers['pc'] = self::MAKE_FUNCTIONS_CALL_CACHE;
    }

    /** @param array<string, int> $registers */
    private function bootTaskRegistered(array &$registers): void
    {
        $registers['a1'] = $address = $this->memory->readLong(self::THIS_TASK);
        $this->tasks->markBootTaskRunning($address);
        $this->setLongConditionCodes($registers, 2);
        $this->enterCallback(
            $registers,
            self::SYS_BASE - self::REMOVE_OFFSET,
            function (array $afterRemove): array {
                $this->tasks->finishBootRegistration();
                $afterRemove['ssp'] = $afterRemove['a7'] ?? 0;
                $afterRemove['a7'] = $afterRemove['usp'] ?? 0;
                $afterRemove['sr'] = $afterRemove['ccr'] = 0;
                $this->forbidFromGuest($afterRemove);
                $this->enterCallback(
                    $afterRemove,
                    self::SYS_BASE - self::PERMIT_OFFSET,
                    $this->bootCoolCapture(...),
                    outputRegisters: self::CALLBACK_SAVED_REGISTERS,
                );

                return $afterRemove;
            },
            outputRegisters: self::CALLBACK_SAVED_REGISTERS,
        );
    }

    /**
     * @param array<string, int> $registers
     * @return array<string, int>
     */
    private function bootCoolCapture(array $registers): array
    {
        $registers['d0'] = $entry = $this->memory->readLong(self::COOL_CAPTURE);
        $this->setLongConditionCodes($registers, $entry);
        if ($entry !== 0 && ($this->memory->isRomRange($entry, 2) || $this->memory->blockContaining($entry, 2) !== null)) {
            $registers['a0'] = $entry;
            $this->enterCallback($registers, $entry, function (array $afterCapture): array {
                $this->bootInit($afterCapture, cold: true);

                return $afterCapture;
            }, outputRegisters: self::CALLBACK_SAVED_REGISTERS);
        } else {
            $this->bootInit($registers, cold: true);
        }

        return $registers;
    }

    /** @param array<string, int> $registers */
    private function bootInit(array &$registers, bool $cold = false): void
    {
        $this->bootInitActive = true;
        if ($cold) {
            $registers['d0'] = self::COLD_START;
        }
        $registers['d1'] = 0;
        $this->setLongConditionCodes($registers, 0);
        $this->callModuleVector($registers, self::SYS_BASE, self::INIT_CODE_OFFSET, function (array $result) use ($cold): array {
            $this->bootInitActive = false;
            if ($cold) {
                $result['pc'] = self::RETURN_PC;
            }

            return $result;
        }, outputRegisters: self::CALLBACK_SAVED_REGISTERS);
    }

    /** @param array<string, int> $registers exec.library InitCode(). */
    private function initCode(array &$registers): void
    {
        $registers['pc'] = self::INIT_CODE_SAVE_FRAME;
    }

    /** @param array<string, int> $registers */
    private function resumeInitCode(int $pc, array &$registers): void
    {
        switch ($pc) {
            case self::INIT_CODE_AFTER_SAVE:
                $registers['pc'] = self::INIT_CODE_LOAD_TABLE;
                break;
            case self::INIT_CODE_CHECK_CELL:
                $tag = $registers['d0'] ?? 0;
                if ($tag === 0) {
                    $registers['pc'] = self::INIT_CODE_RESTORE_FRAME;
                } elseif (($tag & 0x80000000) !== 0) {
                    $registers['pc'] = self::INIT_CODE_CLEAR_LINK;
                } elseif ($this->bootInitActive && $this->modules->isBootExecResident($tag)) {
                    $registers['pc'] = self::INIT_CODE_READ_CELL;
                } else {
                    $registers['a1'] = $tag;
                    $registers['pc'] = self::INIT_CODE_TEST_VERSION;
                }
                break;
            case self::INIT_CODE_CHECK_VERSION:
                $ccr = $registers['ccr'] ?? 0;
                $greater = ($ccr & 4) === 0 && (($ccr & 8) !== 0) === (($ccr & 2) !== 0);
                $registers['pc'] = $greater ? self::INIT_CODE_READ_CELL : self::INIT_CODE_READ_FLAGS;
                break;
            case self::INIT_CODE_CHECK_FLAGS:
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $registers['pc'] = self::INIT_CODE_READ_CELL;
                    break;
                }
                $registers['pc'] = self::INIT_CODE_CALL_RESIDENT;
                break;
            case self::INIT_CODE_NEXT_AFTER_LINK:
                $registers['pc'] = self::INIT_CODE_READ_CELL;
                break;
        }
    }

    /** @param array<string, int> $registers exec.library InitResident(). */
    private function initResident(array &$registers): void
    {
        $registers['pc'] = self::INIT_RESIDENT_TEST_FLAGS;
    }

    /** @param array<string, int> $registers */
    private function resumeInitResident(int $pc, array &$registers): void
    {
        if ($pc === self::INIT_RESIDENT_AUTO_CALL_MAKE_LIBRARY) {
            $registers['pc'] = self::INIT_RESIDENT_MAKE_LIBRARY_CALL;

            return;
        }
        if ($pc === self::INIT_RESIDENT_AUTO_AFTER_RESULT_SAVE) {
            $registers['pc'] = (($registers['ccr'] ?? 0) & 4) !== 0
                ? self::INIT_RESIDENT_AUTO_RETURN
                : self::INIT_RESIDENT_AUTO_COPY_BASE;

            return;
        }
        if ($pc === self::INIT_RESIDENT_AUTO_AFTER_INIT_READ) {
            $registers['pc'] = ($registers['d0'] ?? 0) === 0
                ? self::INIT_RESIDENT_AUTO_PUBLISH
                : self::INIT_RESIDENT_DELAYED_CALL;

            return;
        }
        if ($pc === self::INIT_RESIDENT_AUTO_AFTER_BASE_READ) {
            if (($registers['d0'] ?? 0) === 0) {
                $registers['pc'] = self::INIT_RESIDENT_AUTO_RETURN;
            }

            return;
        }
        if ($pc === self::INIT_RESIDENT_AUTO_AFTER_TYPE_READ) {
            $destination = match (($registers['d0'] ?? 0) & 0xFF) {
                3 => self::INIT_RESIDENT_ADD_DEVICE_CALL,
                8 => self::INIT_RESIDENT_ADD_RESOURCE_CALL,
                9 => self::INIT_RESIDENT_ADD_LIBRARY_CALL,
                default => self::INIT_RESIDENT_AUTO_RETURN,
            };
            if ($destination !== self::INIT_RESIDENT_AUTO_RETURN) {
                $this->setLongConditionCodes($registers, 0);
            }
            $registers['pc'] = $destination;

            return;
        }
        if ($pc !== self::INIT_RESIDENT_AFTER_TEST) {
            return;
        }
        if ((($registers['ccr'] ?? 0) & 4) !== 0) {
            $registers['pc'] = self::INIT_RESIDENT_DIRECT_ENTRY;

            return;
        }
        $registers['pc'] = self::INIT_RESIDENT_AUTO_SAVE;
    }

    /**
     * @param array<string, int> $registers
     * @param Callback|null $complete
     * @param list<int> $pins
     * @param (\Closure(): void)|null $permit
     * @param list<string> $outputRegisters
     */
    private function enterCallback(
        array &$registers,
        int $entry,
        ?\Closure $complete = null,
        array $pins = [],
        ?\Closure $permit = null,
        array $outputRegisters = [],
        ?int $returnAddress = null,
        bool $forbid = false,
    ): void {
        $sp = ($registers['a7'] ?? 0) - 4;
        try {
            $this->memory->writeLong($sp, $returnAddress ?? self::RETURN_PC + self::CALLBACK_RETURN_OFFSET);
        } catch (\Throwable $error) {
            foreach ($pins as $block) {
                $this->memory->unpin($block);
            }

            throw $error;
        }
        $saved = array_intersect_key($registers, array_flip(self::CALLBACK_SAVED_REGISTERS));
        foreach ($outputRegisters as $outputRegister) {
            unset($saved[$outputRegister]);
        }
        $this->callbackFrames[] = [
            'saved' => $saved,
            'pins' => $pins,
            'complete' => $complete,
            'forbid' => $forbid,
            'permit' => $permit,
        ];
        if ($forbid) {
            $this->forbid();
        }
        $registers['a7'] = $sp;
        $registers['pc'] = $entry;
    }

    /** @param array<string, int> $registers */
    private function finishCallback(array &$registers): void
    {
        $frame = array_pop($this->callbackFrames) ?? throw new \DomainException('68k callback returned without a caller');
        $registers = array_replace($registers, $frame['saved']);
        $depth = $this->forbidDepth;
        $completed = false;
        try {
            $registers = ($frame['complete'])?->__invoke($registers) ?? $registers;
            $completed = true;
        } finally {
            foreach ($frame['pins'] as $block) {
                $this->memory->unpin($block);
            }
            $frame['permit']?->__invoke();
            if ($frame['forbid']) {
                if ($completed && $this->forbidDepth === $depth) {
                    $pc = $registers['pc'] ?? 0;
                    $this->permitFromGuest($registers, $pc === self::RETURN_PC + self::CALLBACK_RETURN_OFFSET ? null : $pc);
                } else {
                    // A protected continuation can carry the Forbid across callbacks.
                    $this->permit();
                }
            }
        }
    }

    /** @param array<string, int> $registers exec.library OldOpenLibrary(). */
    private function oldOpenLibrary(array &$registers): void
    {
        $this->setLongResult($registers, 0);
        $registers['pc'] = (($registers['a6'] ?? self::SYS_BASE) - 552) & 0xFFFFFFFF;
    }

    /**
     * @param array<string, int> $registers
     * @param Callback|null $complete
     */
    private function callAlert(array &$registers, int $number, ?\Closure $complete = null): void
    {
        $registers['d7'] = $number;
        $this->setLongConditionCodes($registers, $number);
        $base = $registers['a6'] ?? self::SYS_BASE;
        $this->callModuleVector($registers, $base, self::ALERT_OFFSET, $complete, outputRegisters: self::CALLBACK_SAVED_REGISTERS);
    }

    /** @param array<string, int> $registers exec.library Alert(). */
    private function alert(array &$registers, int $number, bool $fromException = false): void
    {
        $this->guestInterrupts->setMasterEnabled(false);
        $this->alertEntryNumber = $number;
        if ($fromException) {
            $this->exceptionAlertContext = [
                'number' => $number,
                'pc' => $registers['pc'] ?? 0,
                'd7' => $registers['d7'] ?? 0,
                'ccr' => $registers['ccr'] ?? 0,
            ];
        } else {
            $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAlertVectors::START);
    }

    /** @param array<string, int> $registers */
    private function isAlertSaveFault(array $registers): bool
    {
        return $this->alertEntryNumber !== null && !$this->alertStackFailed
            && ($registers['pc'] ?? 0) === $this->memory->bridgeCodeAddress(GuestAlertVectors::START);
    }

    /** @param array<string, int> $registers */
    private function retryAlertOnEmergencyStack(array &$registers): void
    {
        $this->alertStackFailed = true;
        $this->supervisor->enterInterrupt($registers, 7);
        $registers['d7'] = $this->alertEntryNumber ?? $registers['d7'] ?? 0;
        $registers['a7'] = GuestInterrupts::STACK_TOP;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAlertVectors::START);
    }

    /** @param array<string, int> $registers */
    private function acceptAlert(array &$registers): void
    {
        $this->alertEntryNumber = null;
        if ($this->memory->readLong(0) === self::ALERT_IN_PROGRESS) {
            $this->finishFatalAlertEntry($registers);

            return;
        }
        $number = $this->exceptionAlertContext['number'] ?? $registers['d7'] ?? 0;
        $registers['d7'] = $number;
        $this->activeAlert = ['number' => $number, 'taskAddress' => $registers['a7'] ?? 0];
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAlertVectors::SAVE_ALERT);
    }

    /** @param array<string, int> $registers */
    private function validateAlertBase(array &$registers): void
    {
        $base = $this->memory->readLong(4);
        if (!$this->hasValidExecBase($base)
            || !$this->memory->isRamRange($base + self::THIS_TASK - self::SYS_BASE, self::LAST_ALERT + 8 - self::THIS_TASK)) {
            $this->finishFatalAlertEntry($registers);

            return;
        }
        $registers['a6'] = $base;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAlertVectors::SAVE_TASK);
    }

    /** @param array<string, int> $registers */
    private function finishAlertTaskRecord(array &$registers): void
    {
        $number = $registers['d7'] ?? 0;
        if ($this->alertStackFailed || (($registers['ccr'] ?? 0) & 4) === 0
            || ($number & self::DEAD_END) !== 0 || Interrupts::handling()) {
            $this->finishFatalAlertEntry($registers);

            return;
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAlertVectors::PUBLISH);
    }

    /** @param array<string, int> $registers */
    private function finishFatalAlertEntry(array &$registers): void
    {
        $this->popGuestRegisters($registers, $registers['a7'] ?? 0, self::ALERT_SAVED_REGISTERS);
        $this->alertStackFailed = false;
        $exception = $this->exceptionAlertContext;
        $this->exceptionAlertContext = null;
        if ($exception !== null) {
            $registers['pc'] = $exception['pc'];
            $registers['d7'] = $exception['d7'];
            $registers['ccr'] = $exception['ccr'];
        }
        $this->failAlert($registers, fromException: $exception !== null);
    }

    /** @param array<string, int> $registers */
    private function enableAlertInterrupts(array &$registers): void
    {
        $this->guestInterrupts->setMasterEnabled(true);
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 8;
    }

    /** @param array<string, int> $registers */
    private function selectAlertBanner(array &$registers): void
    {
        $type = ($registers['d2'] ?? 0) >> 16;
        $banner = match (true) {
            ($type & 0xFF) === 1 => GuestAlertVectors::OUT_OF_MEMORY,
            $type === 0 => GuestAlertVectors::FAILURE,
            default => GuestAlertVectors::RECOVERABLE,
        };
        $registers['a0'] = $this->memory->bridgeCodeAddress($banner);
    }

    /** @param array<string, int> $registers */
    private function validateAlertDisplay(array &$registers): void
    {
        $library = $registers['d0'] ?? 0;
        $this->setLongConditionCodes($registers, $library);
        if ($library !== 0) {
            return;
        }
        $registers['a7'] = ($registers['a7'] ?? 0) + GuestAlertVectors::DISPLAY_STACK_SIZE;
        $this->failAlert($registers);
    }

    /** @param array<string, int> $registers */
    private function failAlert(array &$registers, bool $fromException = false): void
    {
        $this->fatalAlert = $this->currentFatalAlert();
        if (!Interrupts::handling() && $this->debugger === null) {
            $this->serial->initialise();
            while (($key = $this->serial->mayRead()) !== -1) {
                if ($key === 0x7F) {
                    $this->debug($registers, fromTrace: $fromException, prompt: 'SAD!');

                    return;
                }
            }
        }
        $this->reboot();
    }

    /** @return array{number: int, taskAddress: int} */
    private function currentFatalAlert(): array
    {
        return [
            'number' => ($this->activeAlert['number'] ?? $this->memory->readLong(self::LAST_ALERT)) | self::DEAD_END,
            'taskAddress' => $this->activeAlert['taskAddress'] ?? $this->memory->readLong(self::LAST_ALERT + 4),
        ];
    }

    private function hasValidExecBase(int $base): bool
    {
        if ($base === 0 || ($base & 1) !== 0) {
            return false;
        }
        $check = $base + self::CHK_BASE_OFFSET;

        return ($this->memory->isRamRange($check, 4) || $this->memory->isRomRange($check, 4))
            && $this->memory->readLong($check) === (~$base & 0xFFFFFFFF);
    }

    /** @param array{cold: int, cool: int, warm: int} $vectors */
    public static function restoreCaptureVectors(Memory $memory, array $vectors): void
    {
        $memory->writeLong(self::SYS_BASE + self::COLD_CAPTURE_OFFSET, $vectors['cold']);
        $memory->writeLong(self::COOL_CAPTURE, $vectors['cool']);
        $memory->writeLong(self::SYS_BASE + self::WARM_CAPTURE_OFFSET, $vectors['warm']);
        self::updateStaticExecChecksum($memory);
    }

    public static function updateStaticExecChecksum(Memory $memory): void
    {
        $memory->writeWord(self::SYS_BASE + self::CHK_SUM_OFFSET, self::staticExecChecksum($memory, self::SYS_BASE));
    }

    private static function staticExecChecksum(Memory $memory, int $base): int
    {
        $sum = 0;
        for ($offset = self::SOFT_VERSION_OFFSET; $offset < self::CHK_SUM_OFFSET; $offset += 2) {
            $sum += $memory->readWord($base + $offset);
        }

        return ~$sum & 0xFFFF;
    }

    /** @param array<string, int> $registers exec.library ColdReboot(). */
    private function coldReboot(array &$registers): void
    {
        $this->guestInterrupts->setMasterEnabled(false);
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestColdReboot::START);
    }

    private function reboot(): never
    {
        $this->guestInterrupts->setMasterEnabled(false);
        $afterCapture = $this->coldCaptureBase !== null;
        if (!$afterCapture) {
            $this->exec->forbid();
        }

        $alert = $this->fatalAlert ?? ($this->memory->readLong(0) === self::ALERT_IN_PROGRESS ? $this->currentFatalAlert() : null);
        $base = $this->coldCaptureBase ?? $this->memory->readLong(4);
        $timeoutOffset = self::ALERT_TIMEOUT - self::SYS_BASE;
        $length = $timeoutOffset + 4;
        $valid = $afterCapture || ($this->hasValidExecBase($base)
            && ($this->memory->isRamRange($base, $length) || $this->memory->isRomRange($base, $length))
            && $this->memory->readWord($base + self::CHK_SUM_OFFSET) === self::staticExecChecksum($this->memory, $base));
        if ($valid && !$afterCapture && $this->memory->isRamRange($base, $length)) {
            $captureSlot = $base + self::COLD_CAPTURE_OFFSET;
            $entry = $this->memory->readLong($captureSlot);
            if ($entry !== 0) {
                $this->memory->writeLong($captureSlot, 0);
                $this->coldCaptureBase = $base;
                throw new GuestColdCapture($entry, $base);
            }
        }
        $timeout = $valid && $this->modules->version($base) === self::VERSION
            ? $this->memory->readLong($base + $timeoutOffset)
            : self::DEFAULT_ALERT_TIMEOUT;
        $reboot = new GuestReboot($timeout, $alert['number'] ?? 0xFFFFFFFF, $alert['taskAddress'] ?? 0);
        if ($valid) {
            $reboot->captureVectors = [
                'cold' => $this->memory->readLong($base + self::COLD_CAPTURE_OFFSET),
                'cool' => $this->memory->readLong($base + self::COOL_CAPTURE_OFFSET),
                'warm' => $this->memory->readLong($base + self::WARM_CAPTURE_OFFSET),
            ];
            $reboot->kickData = $this->modules->captureKick();
        }

        throw $reboot;
    }

    /** @param array<string, int> $registers exec.library Debug(). */
    private function enterDebug(array &$registers): void
    {
        $registers['pc'] = $this->memory->bridgeCodeAddress(self::DEBUG_SAVE_START);
    }

    /** @param array<string, int> $registers */
    private function continueEnterDebug(array &$registers): void
    {
        $this->setLongConditionCodes($registers, $registers['a5'] ?? 0);
        $this->enterCallback($registers, self::SYS_BASE - self::SUPERVISOR_OFFSET, function (array $result): array {
            $result['pc'] = $this->memory->bridgeCodeAddress(self::DEBUG_RESTORE_START);

            return $result;
        }, outputRegisters: self::CALLBACK_SAVED_REGISTERS);
        $registers['a5'] = self::RETURN_PC + self::DEBUG_SUPERVISOR_OFFSET;
    }

    /** @param array<string, int> $registers */
    private function debug(array &$registers, bool $fromTrace = false, string $prompt = 'SAD?'): void
    {
        if (!$this->hasValidExecBase($this->memory->readLong(4))) {
            $this->reboot();
        }
        $debugger = new GuestDebugger(
            $this->memory,
            $this->serial,
            $this->supervisor->debugStackTop($registers, functionCall: !$fromTrace),
            ($this->vectorBase)(),
            $registers,
            $fromTrace,
            $prompt,
        );
        $this->serial->openDebugger();
        $this->debugger = $debugger;
        $this->exec->forbid();
        $this->continueDebug($registers, $debugger);
    }

    /** @param array<string, int> $registers */
    private function debugNmi(array &$registers): void
    {
        $interrupt = end($this->rawInterruptFrames);
        if ($interrupt === false || $interrupt['source'] !== GuestInterrupts::NMI) {
            throw new \LogicException('The NMI debugger requires an active level-seven interrupt');
        }
        $this->completeExceptionReturn($this->supervisor->returnFromException($registers));
        if ($this->debugger === null) {
            $this->debug($registers, fromTrace: true, prompt: "SAD\xBF");
        }
    }

    /** @param array<string, int> $registers */
    public function trace(array &$registers): void
    {
        $this->enterCpuException($registers, self::TRACE_VECTOR);
    }

    /** @param array<string, int> $registers */
    private function continueDebug(array &$registers, GuestDebugger $debugger): void
    {
        $action = $debugger->nextAction();
        if ($action === null) {
            $debugger->restore($registers);
            $this->debugger = null;
            $this->serial->closeDebugger();
            if ($this->fatalAlert !== null) {
                $this->reboot();
            }
            $this->exec->permit();

            return;
        }
        $command = $action['command'];
        $debugger->prepareCall($registers);
        $offset = match ($command) {
            1, 2, 3, 0x0C, 0x0D, 0x0E => 636,
            0x0A => 684,
            0x0B => 690,
            0x10 => 726,
            default => 0,
        };
        $entry = $offset === 0 ? $action['first'] : self::SYS_BASE - $offset;
        $this->enterCallback($registers, $entry, function (array $result) use ($debugger, $command, $action): array {
            if ($command !== 0x10) {
                $data = match ($command) {
                    0x0A => pack('N', $result['d0'] ?? 0),
                    0x0C, 0x0D => pack('N', $action['first']),
                    default => '',
                };
                $debugger->done($command, $data);
            }
            $this->continueDebug($result, $debugger);

            return $result;
        });
        if ($offset === 636) {
            $registers['a2'] = $command === 0x0C || $command === 0x0D ? ($registers['a4'] ?? 0) : $action['first'];
            $registers['d2'] = $command;
            $this->setLongResult($registers, $command);
        } elseif ($command === 0x0A) {
            $registers['d0'] = $action['first'];
            $registers['d1'] = $action['second'];
        } elseif ($command === 0x0B) {
            $registers['a1'] = $action['first'];
        }
    }

    /** @param array<string, int> $registers exec.library RawIOInit(). */
    private function rawIOInit(array &$registers): void
    {
        $this->serial->initialise();
        $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
    }

    /** @param array<string, int> $registers exec.library RawMayGetChar(). */
    private function rawMayGetChar(array &$registers): void
    {
        $byte = $this->pollRawSerial();
        if ($byte < 0) {
            $registers['d0'] = -1;
            $this->setIdleSerialWord($registers);
            $this->setLongConditionCodes($registers, 0);

            return;
        }
        $registers['d1'] = $byte;
        $this->setLongResult($registers, $byte);
    }

    private function pollRawSerial(): int
    {
        $byte = $this->serial->mayRead();
        if ($byte >= 0) {
            $this->guestInterrupts->writeRegister(GuestInterrupts::CUSTOM_BASE + 0x9C, 1 << 11);
        }

        return $byte;
    }

    /** @param array<string, int> $registers */
    private function setIdleSerialWord(array &$registers): void
    {
        $registers['d1'] = (($registers['d1'] ?? 0) & 0xFFFF0000) | $this->serial->idleReadStatus();
    }

    /**
     * @param array<string, int> $registers
     * @param int<0, 255> $byte
     */
    private function rawPutChar(array &$registers, int $byte): void
    {
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($byte === 0 ? 4 : ($byte & 0x80) >> 4);
        if ($byte !== 0) {
            $registers['pc'] = self::RAW_PUT_SAVE_NEWLINE;
        }
    }

    /** @param array<string, int> $registers */
    private function resumeRawPutChar(int $pc, array &$registers): void
    {
        if ($pc === self::RAW_PUT_AFTER_SAVE) {
            $registers['pc'] = self::RAW_PUT_SELECT_START;
        } elseif ($pc === self::RAW_PUT_AFTER_RESTORE) {
            $this->sendRawByte($registers, ($registers['d0'] ?? 0) & 0xFF);
        }
    }

    /**
     * @param array<string, int> $registers
     * @param int<0, 255> $byte
     */
    private function sendRawByte(array &$registers, int $byte): void
    {
        $this->serial->write($byte);
        $input = $this->pollRawSerial();
        while ($input === 0x13) { // Ctrl-S pauses transmission.
            do {
                $input = $this->pollRawSerial();
                if ($input === -1) {
                    $this->exec->waitForEvent($this->serial);
                }
            } while ($input === -1);
        }
        if ($input >= 0) {
            $registers['d1'] = $input;
        } else {
            $this->setIdleSerialWord($registers);
        }
        if ($input === 0x7F) {
            $this->setLongResult($registers, 0);
            $registers['pc'] = (($registers['a6'] ?? 0) - 114) & 0xFFFFFFFF;

            return;
        }
        $registers['d0'] = $input;
        // The last byte comparison is with DEL. Only a received non-DEL byte borrows.
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | ($input < 0 ? 8 : 9);
    }

    private function recordLibraryOpen(int $base): void
    {
        $pins = array_pop($this->libraryOpenPins) ?? [];
        try {
            if ($base !== 0) {
                $this->modules->rememberLibraryOpen($base, $pins);
            }
        } finally {
            foreach ($pins as $block) {
                $this->memory->unpin($block);
            }
        }
    }

    /** @param array<string, int> $registers exec.library TaggedOpenLibrary(). */
    private function taggedOpenLibrary(array &$registers, int $tag): void
    {
        if (($tag & 0x80000000) !== 0) {
            $index = ~$tag & 0xFFFF;
            if ($index < count(self::VERSION_TEXT)) {
                $registers['pc'] = $this->memory->bridgeCodeAddress(GuestTaggedLibrary::TITLES);

                return;
            }
            $address = match ($index) {
                5 => self::LIBRARY_SUFFIX_ADDRESS,
                6 => self::LIB_ID_STRING,
                default => 0,
            };
            if ($address !== 0) {
                $registers['a0'] = $address;
                $registers['d1'] = ($registers['d1'] ?? 0) & 0xFFFFFF00;
            }
            $this->setLongResult($registers, $address);

            return;
        }
        if (!GuestTaggedLibrary::hasTag($tag & 0xFFFF)) {
            $this->setLongResult($registers, 0);

            return;
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestTaggedLibrary::START);
    }

    /** @param array<string, int> $registers exec.library AddLibrary(), AddDevice() and AddResource(). */
    private function startAddingModule(array &$registers, int $node, int $entry): void
    {
        $this->modules->assertUnpublished($node);
        $registers['pc'] = $entry;
    }

    /** @param array<string, int> $registers */
    private function recordModulePublication(int $pc, array &$registers): void
    {
        if (in_array($pc, [self::ADD_LIBRARY_ENQUEUE, self::ADD_DEVICE_ENQUEUE, self::ADD_RESOURCE_ENQUEUE], true)) {
            $this->publicationLists[] = $registers['a0'] ?? 0;
        } elseif (in_array($pc, [self::ADD_LIBRARY_PUBLISHED, self::ADD_DEVICE_PUBLISHED, self::ADD_RESOURCE_PUBLISHED], true)) {
            $list = array_pop($this->publicationLists);
            if ($list !== null) {
                $this->modules->retainPublication($list, $registers['a1'] ?? 0, $this->image, $pc !== self::ADD_RESOURCE_PUBLISHED);
            }
        }
    }

    /**
     * @param array<string, int> $registers
     * @param Callback|null $complete
     * @param list<string> $outputRegisters
     */
    private function callModuleVector(array &$registers, int $base, int $offset, ?\Closure $complete = null, bool $forbid = false, array $outputRegisters = []): void
    {
        if ($base === 0) {
            $registers['d0'] = 0;
            $registers = $complete?->__invoke($registers) ?? $registers;

            return;
        }
        $entry = $this->modules->vector($base, $offset);
        $pins = $this->modules->retain($base);
        $this->enterCallback($registers, $entry, $complete, $pins, outputRegisters: $outputRegisters, forbid: $forbid);
        $registers['a6'] = $base;
    }

    private function finishModuleCall(bool $closeLibrary): void
    {
        $module = array_pop($this->moduleCalls);
        if ($module === null) {
            return;
        }
        try {
            if ($module['request'] !== null) {
                $this->modules->forgetDeviceOpen($module['request']);
            } elseif ($closeLibrary) {
                $this->modules->forgetLibraryOpen($module['base']);
            }
        } finally {
            foreach ($module['pins'] as $block) {
                $this->memory->unpin($block);
            }
        }
    }

    /** @param array<string, int> $registers exec.library LibOpen(). */
    private function openExec(array &$registers): void
    {
        $registers['pc'] = self::LIB_OPEN_START;
    }

    private function incrementedWordFlags(int $count): int
    {
        $count &= 0xFFFF;

        return match (true) {
            $count === 0 => 0x15, // Extend, zero and carry after unsigned wrap.
            $count === 0x8000 => 0x0A, // Negative and signed overflow.
            $count > 0x8000 => 0x08,
            default => 0,
        };
    }

    /** @param array<string, int> $registers exec.library LibClose(). */
    private function closeExec(array &$registers): void
    {
        $registers['pc'] = self::LIB_CLOSE_COUNT_UPDATE;
    }

    /** @param array<string, int> $registers exec.library AddHead(). */
    private function addHeadGuest(array &$registers): void
    {
        $registers['pc'] = self::ADD_HEAD_START;
    }

    /** @param array<string, int> $registers exec.library Insert(). */
    private function insertNode(array &$registers): void
    {
        $registers['pc'] = self::INSERT_START;
    }

    /** @param array<string, int> $registers exec.library AddTail(). */
    private function addListTail(array &$registers): void
    {
        $registers['pc'] = self::ADD_TAIL_START;
    }

    /** @param array<string, int> $registers exec.library RemHead() and RemTail(). */
    private function removeListEndpoint(array &$registers, bool $tail): void
    {
        unset($this->listRemovals[$registers['a7'] ?? 0]);
        if ((($registers['ccr'] ?? 0) & 4) !== 0) {
            $registers['pc'] = $tail ? self::REM_TAIL_RETURN : self::REM_HEAD_RETURN;

            return;
        }
        $registers['pc'] = $tail ? self::REM_TAIL_WRITE : self::REM_HEAD_WRITE;
    }

    /** @param array<string, int> $registers */
    private function advanceRemoveCursor(array &$registers, int $next): void
    {
        $node = $registers['a1'] ?? 0;
        $this->listRemovals[$registers['a7'] ?? 0] = $node;
        $registers['a1'] = ($node + 4) & 0xFFFFFFFF;
        $registers['pc'] = $next;
    }

    private function finishListRemoval(int $stack): void
    {
        $node = $this->listRemovals[$stack] ?? null;
        unset($this->listRemovals[$stack]);
        if ($node === null) {
            return;
        }

        $message = $this->ports->finishGuestDequeue($node);
        if ($message !== null) {
            $this->recordReceipt($node, $message);
        } else {
            $this->tasks->removeBootReadyNode($node);
            $this->removedNode($node);
        }
    }

    /** @param array<string, int> $registers exec.library Enqueue(). */
    private function enqueueNode(array &$registers): void
    {
        $registers['pc'] = self::ENQUEUE_STUB_START;
    }

    /** @param array<string, int> $registers */
    private function resumeEnqueue(int $pc, array &$registers): void
    {
        if ($pc === self::ENQUEUE_AFTER_NEXT) {
            $registers['pc'] = (($registers['ccr'] ?? 0) & 4) !== 0 ? self::ENQUEUE_INSERT : self::ENQUEUE_COMPARE;
        } elseif ($pc === self::ENQUEUE_AFTER_COMPARE) {
            $flags = $registers['ccr'] ?? 0;
            $lessOrEqual = ($flags & 4) !== 0 || ((($flags & 8) !== 0) !== (($flags & 2) !== 0));
            $registers['pc'] = $lessOrEqual ? self::ENQUEUE_SCAN_LOOP : self::ENQUEUE_INSERT;
        }
    }

    /** @param array<string, int> $registers exec.library AddPort(). */
    private function addPortFromGuest(array &$registers, int $node): void
    {
        $port = $this->ports->resolve($node);
        if ($port !== null && $this->exec->ports->isPublic($port)) {
            throw new \LogicException('68k message port is already public');
        }
        $registers['pc'] = self::ADD_PORT_START;
    }

    /** @param array<string, int> $registers */
    private function retainPublicLookup(int $pc, array &$registers): void
    {
        $address = $registers['d0'] ?? 0;
        if ($pc === self::FIND_PORT_RETAIN && ($port = $this->ports->resolve($address)) !== null) {
            $registers['d0'] = $this->ports->addressOf($port, $this->portViews);
        } elseif ($pc === self::FIND_SEMAPHORE_RETAIN) {
            $this->semaphores->retainView($address, $this->semaphoreViews);
        }
    }

    private function removedNode(int $address): void
    {
        $port = $this->ports->resolve($address);
        if ($port !== null && $this->exec->ports->isPublic($port)) {
            $this->exec->ports->remPort($port);
        }
        $discardedBid = $this->semaphores->removedNode($address);
        if ($discardedBid !== null) {
            $this->retireBid($discardedBid);
        }
        $this->modules->unlinked($address);
    }

    private function signedWord(int $value): int
    {
        $word = $value & 0xFFFF;

        return $word < 0x8000 ? $word : $word - 0x10000;
    }

    /** @param array<string, int> $registers exec.library OpenDevice(). */
    private function startOpenDevice(array &$registers): void
    {
        $this->moduleCalls[] = ['base' => 0, 'request' => null, 'pins' => []];
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestOpenDevice::START);
    }

    private function pinOpeningDevice(int $base): void
    {
        $call = array_key_last($this->moduleCalls);
        if ($call !== null) {
            $this->moduleCalls[$call] = ['base' => $base, 'request' => null, 'pins' => $this->modules->retain($base)];
        }
    }

    private function recordDeviceOpen(int $request, int $error): void
    {
        $module = array_pop($this->moduleCalls);
        if ($module === null) {
            return;
        }
        try {
            if ($error !== 0 || $module['base'] === 0) {
                $this->modules->forgetDeviceOpen($request);
            } else {
                $openedDevice = $this->memory->isRamRange($request + self::IO_DEVICE, 4)
                    ? $this->memory->readLong($request + self::IO_DEVICE)
                    : 0;
                $this->modules->rememberDeviceOpen($request, [...$module['pins'], ...$this->modules->backingBlocks($openedDevice)]);
            }
        } finally {
            foreach ($module['pins'] as $block) {
                $this->memory->unpin($block);
            }
        }
    }

    /** Retire the host projection before DeleteIORequest() invalidates its guest record. */
    private function untrackDeletedIORequest(int $request): void
    {
        $io = $this->ioRequests[$request] ?? null;
        if ($io !== null) {
            $this->requireCompletedIO($request, $io);
        }
        $message = $this->outgoing[$request] ?? null;
        if ($message !== null && $message->state !== MessageState::Free) {
            throw new \LogicException('Cannot free a 68k message in flight');
        }
        $this->forgetIORequest($request);
    }

    private function assertIORequestAvailable(int $request): void
    {
        $message = $this->ioRequests[$request] ?? null;
        if ($message !== null && ($message->queuedOn !== null || !$this->checkIO($request))) {
            throw new \LogicException('68k I/O request is still in flight');
        }
    }

    /** @param array<string, int> $registers */
    private function startDoIO(array &$registers, int $request): void
    {
        $this->assertIORequestAvailable($request);
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestWaitIO::DO_IO);
    }

    private function pinBeginIODriver(int $request, int $base): void
    {
        $message = $this->ioRequests[$request] ?? null;
        $reply = $this->replyDestination($request);
        if ($message !== null) {
            $message->replyPort = $reply;
        } else {
            $length = max(self::IO_SIZE, $this->memory->readWord($request + 18));
            $this->ioRequests[$request] = $this->registerMessage($request, $length, $reply);
        }
        $this->moduleCalls[] = ['base' => $base, 'request' => null, 'pins' => $this->modules->retain($base)];
    }

    private function checkIO(int $request): bool
    {
        return ($this->memory->readByte($request + self::IO_FLAGS) & self::IO_QUICK) !== 0
            || $this->memory->readByte($request + 8) === 7; // NT_REPLYMSG
    }

    private function finishQuickIO(int $request): void
    {
        if ($this->ports->message($request)?->queuedOn === null) {
            $this->forgetIORequest($request);
        }
    }

    private function prepareWaitIOPort(int $request, int $reply): void
    {
        if ($reply !== 0 && $this->memory->isRamRange($request + 8, 1)
            && $this->memory->readByte($request + 8) !== 7) {
            $this->registerPortForDelivery($reply);
        }
    }

    private function finishWaitIODequeue(int $stack): void
    {
        $request = $this->listRemovals[$stack] ?? null;
        unset($this->listRemovals[$stack]);
        if ($request !== null) {
            $this->ports->finishGuestDequeue($request);
            $this->forgetIORequest($request);
        }
    }

    private function forgetIORequest(int $address): void
    {
        $request = $this->ioRequests[$address] ?? null;
        if ($request !== null) {
            $this->ports->forgetMessage($request);
            unset($this->ioRequests[$address]);
        }
    }

    private function signedByte(int $value): int
    {
        $byte = $value & 0xFF;

        return $byte < 128 ? $byte : $byte - 256;
    }

    /** @param array<string, int> $registers exec.library FindTask(). */
    private function findTask(array &$registers, int $name): void
    {
        if ($name === 0) {
            $this->nameSearch->readTaskIdentity($registers);

            return;
        }
        $this->tasks->refreshQueues(includeUnmapped: true);
        $registers['pc'] = self::FIND_TASK_NAMED;
    }

    /** @param array<string, int> $registers */
    private function syncGuestTaskPriority(array $registers): void
    {
        $address = $registers['a1'] ?? 0;
        $task = $this->tasks->mappedTask($address);
        if ($task === null) {
            return;
        }
        $priority = $this->signedByte($registers['d0'] ?? 0);
        if ($task->state === TaskState::Invalid || $task->state === TaskState::Removed) {
            $task->changePriority($priority);

            return;
        }
        Exec::atomic(fn(): int => $this->exec->setTaskPri($task, $priority));
        if ($task->state === TaskState::Ready && ($registers['a6'] ?? self::SYS_BASE) === self::SYS_BASE) {
            $this->tasks->acknowledgeReadyRequeue($address);
        }
    }

    /** @param array<string, int> $registers */
    private function maskInlineInterrupts(array &$registers): void
    {
        $this->guestInterrupts->maskForExec();
        $registers['ccr'] = ($registers['ccr'] ?? 0) & 0x10;
    }

    /** @param array<string, int> $registers */
    private function unmaskInlineInterrupts(array &$registers): void
    {
        $this->guestInterrupts->setMasterEnabled(true);
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | 8;
    }

    public function release(bool $reset = false): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        while ($this->pendingMemoryListLengths !== []) {
            $this->completeMemoryListRegistration();
        }
        foreach ($this->signalReadyInsertions as $node) {
            $this->tasks->cancelGuestReadyInsertion($node);
        }
        $this->signalReadyInsertions = [];
        foreach ($this->scheduleReturns as $scheduled) {
            $this->tasks->finishScheduledReadyInsertion($scheduled['node'], committed: false);
        }
        $this->scheduleReturns = [];
        if ($this->scheduleAfterReturn !== null) {
            $this->tasks->finishScheduledReadyInsertion($this->scheduleAfterReturn['node'], committed: false);
            $this->scheduleAfterReturn = null;
        }
        $this->modules->retainKickStorage();
        $this->supervisor->release();
        if ($this->debugger !== null) {
            $this->debugger = null;
            if (!$reset) {
                $this->serial->closeDebugger();
            }
        }
        $this->memoryHandlers->cancelPasses($this->task);
        while ($this->memoryHandlerPins !== []) {
            $this->unpinAllocationHandler();
        }
        foreach ($this->callbackFrames as $frame) {
            foreach ($frame['pins'] as $block) {
                $this->memory->unpin($block);
            }
        }
        $this->callbackFrames = [];
        foreach ($this->libraryOpenPins as $pins) {
            foreach ($pins as $block) {
                $this->memory->unpin($block);
            }
        }
        $this->libraryOpenPins = [];
        foreach ($this->moduleCalls as $module) {
            foreach ($module['pins'] as $block) {
                $this->memory->unpin($block);
            }
        }
        $this->moduleCalls = [];
        foreach ($this->semaphores->bidsFor($this->task) as $bid) {
            $bid->queuedOn?->remove($bid);
            $bid->replyPort = null;
            $semaphore = $bid->pendingOn ?? $bid->semaphore;
            if ($semaphore !== null) {
                $this->exec->semaphores->vacate($semaphore, $bid, guest: true);
            }
            $this->semaphores->forgetBid($bid);
        }
        foreach ($this->outgoing as $message) {
            $message->queuedOn?->remove($message);
            $this->ports->forgetMessage($message);
        }
        foreach ($this->ioRequests as $address => $request) {
            $request->queuedOn?->remove($request);
            $this->forgetIORequest($address);
        }
        foreach ($this->ownedPorts as $address => $created) {
            $port = $this->port($address);
            if ($this->exec->ports->isPublic($port)) {
                $this->exec->ports->remPort($port);
            }
            while (($message = $this->exec->ports->getMsg($port)) !== null) {
                $this->ports->reclaimAfterDrain($message);
            }
            $this->ports->unregister($address);
            if ($created) {
                $this->exec->ports->deleteMsgPort($port);
                if ($this->allocations->accessibleSize($this->task, $address) !== 0) {
                    $this->allocations->release($address);
                }
            }
        }
        foreach (array_keys($this->received) as $address) {
            $this->releaseReceipt($address);
        }
        $this->ports->releaseViews($this->portViews);
        $this->semaphores->releaseViews($this->semaphoreViews);
        $this->semaphores->endTask($this->task);
    }

    /** @param array<string, int> $registers */
    private function finishSelectedAllocation(array &$registers): void
    {
        $address = $registers['d0'] ?? 0;
        if ((($registers['d2'] ?? 0) & 0x10000) !== 0) {
            $biased = (($registers['d3'] ?? 0) + 7) & 0xFFFFFFFF;
            $span = $biased & 0xFFFFFFF8;
            if (GuestMemoryClear::needsBusWrites($this->memory, $address, $span)) {
                GuestMemoryClear::startAllocMem($registers, $address, $biased);

                return;
            }
            $this->memory->write($address, str_repeat("\0", $span));
            $registers['a0'] = ($address + $span) & 0xFFFFFFFF;
            $registers['d1'] = 0;
            $registers['ccr'] = ($biased & 4) !== 0 ? 0x10 : 0;
        }
        $registers['pc'] = GuestMemoryClear::RESTORE_ALLOC_MEM;
    }

    private function unpinAllocationHandler(): void
    {
        foreach (array_pop($this->memoryHandlerPins) ?? [] as $block) {
            $this->memory->unpin($block);
        }
    }

    /** @param array<string, int> $registers exec.library AddMemHandler(). */
    private function startAddingMemoryHandler(array &$registers, int $handler): void
    {
        if ($this->memoryHandlers->isRegistered($handler)) {
            throw new \LogicException('68k memory handler is already registered');
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestHandlerVectors::ADD);
    }

    private function finishMemoryHandlerRemoval(int $stack): void
    {
        $handler = $this->listRemovals[$stack] ?? null;
        unset($this->listRemovals[$stack]);
        if ($handler !== null) {
            $this->memoryHandlers->retireUnlinked($handler);
        }
    }

    /** @param array<string, int> $registers */
    private function setLongResult(array &$registers, int $value): void
    {
        $registers['d0'] = $value;
        $this->setLongConditionCodes($registers, $value);
    }

    /** @param array<string, int> $registers */
    private function setLongConditionCodes(array &$registers, int $value): void
    {
        $condition = $value === 0 ? 4 : (($value & 0x80000000) !== 0 ? 8 : 0);
        $registers['ccr'] = (($registers['ccr'] ?? 0) & 0x10) | $condition;
    }

    /** @param array<string, int> $registers exec.library AllocPooled(). */
    private function allocatePooled(array &$registers, int $pool, int $length): void
    {
        $registers['d1'] = $length;
        if ($length === 0 || $pool === 0) {
            $this->setLongResult($registers, 0);

            return;
        }
        $this->setLongResult($registers, $pool);
        $registers['pc'] = self::POOL_ALLOC_SAVE_FRAME;
    }

    /** @param array<string, int> $registers */
    private function resumePuddleAllocation(int $pc, array &$registers): void
    {
        switch ($pc) {
            case self::POOL_ALLOC_AFTER_SAVE:
                $registers['d2'] = $registers['d1'] ?? 0;
                $this->setLongConditionCodes($registers, $registers['d2']);
                $registers['a2'] = $registers['a0'] ?? 0;
                $registers['pc'] = self::POOL_READ_ALLOC_THRESHOLD;
                break;
            case self::POOL_LINK_SMALL_DONE:
                $registers['pc'] = self::POOL_INIT_SMALL;
                break;
            case self::POOL_AFTER_SMALL_NAME:
                $registers['pc'] = self::POOL_INIT_PUDDLE;
                break;
            case self::POOL_SELECT_ALLOC_SIZE:
                $registers['pc'] = (($registers['ccr'] ?? 0) & 1) === 0
                    ? $this->memory->bridgeCodeAddress(GuestPoolBacking::GROW_LARGE)
                    : self::POOL_READ_HEAD;
                break;
            case self::POOL_FINISH_SMALL:
                $node = $registers['a3'] ?? 0;
                $this->allocations->share($node - 4); // AllocVec's size prefix.
                $upper = $registers['a0'] ?? 0;
                $registers['a1'] = $node;
                $this->setLongConditionCodes($registers, $upper);
                $registers['pc'] = self::POOL_READ_HEAD;
                break;
            case self::POOL_FINISH_LINK:
                $node = $registers['a1'] ?? 0;
                $this->allocations->share($node - 4); // AllocVec's size prefix.
                $this->largePoolBackings[] = $node;
                $registers['a1'] = $node + 8;
                $registers['pc'] = self::POOL_WRITE_LARGE_FLAG;
                break;
            case self::POOL_SELECT_NODE:
                $registers['a3'] = $registers['d3'] ?? 0;
                $registers['pc'] = self::POOL_READ_NEXT;
                break;
            case self::POOL_CHECK_NEXT:
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolBacking::GROW_SMALL);
                    break;
                }
                $registers['a0'] = $registers['a3'] ?? 0;
                $registers['pc'] = self::POOL_READ_FLAG;
                break;
            case self::POOL_TRY_ALLOCATE:
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolBacking::GROW_SMALL);
                    break;
                }
                $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolBacking::ALLOCATE_IN_PUDDLE);
                break;
            case self::POOL_CHECK_ALLOCATION:
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $registers['pc'] = self::POOL_SELECT_NODE;
                    break;
                }
                $registers['a0'] = $registers['d0'] ?? 0;
                $registers['pc'] = self::POOL_READ_REQUIREMENTS;
                break;
            case self::POOL_FINISH_ALLOCATION:
                $address = $registers['a0'] ?? 0;
                $length = $registers['d2'] ?? 0;
                $flags = $registers['d0'] ?? 0;
                $this->pools->recordAllocation($registers['a2'] ?? 0, $registers['a3'] ?? 0, $address, $length);
                if (($flags & 0x10000) !== 0) {
                    $blocks = (($length + 7) & 0xFFFFFFFF) >> 3;
                    $span = $blocks * 8;
                    if (GuestMemoryClear::needsBusWrites($this->memory, $address, $span)) {
                        GuestMemoryClear::startPool($registers, $address, $blocks, $flags);

                        return;
                    }
                    $this->memory->write($address, str_repeat("\0", $span));
                    $registers['a1'] = ($address + $span) & 0xFFFFFFFF;
                    $registers['d1'] = ((($blocks - 1) & 0xFFFF) << 16) | 0xFFFF;
                    $registers['ccr'] = $blocks === 0 ? 0x10 : 0;
                }
                $this->setLongResult($registers, $address);
                GuestMemoryClear::restorePoolFrame($registers);
                break;
            case self::POOL_FINISH_LARGE:
                $address = $registers['a1'] ?? 0;
                $node = array_pop($this->largePoolBackings) ?? throw new \LogicException('AllocPooled lost its backing node');
                $this->pools->recordAllocation($registers['a2'] ?? 0, $node, $address, $registers['d2'] ?? 0);
                $this->setLongResult($registers, $address);
                GuestMemoryClear::restorePoolFrame($registers);
                break;
        }
    }

    /** @param array<string, int> $registers exec.library FreePooled(). */
    private function freePooled(array &$registers, int $pool, int $address): void
    {
        $registers['d1'] = $pool === 0 ? 0 : $address;
        if ($pool === 0 || $address === 0) {
            $this->setLongConditionCodes($registers, 0);

            return;
        }
        $registers['pc'] = self::POOL_FREE_READ_THRESHOLD;
    }

    /** @param array<string, int> $registers */
    private function resumePooledFree(int $pc, array &$registers): void
    {
        switch ($pc) {
            case self::POOL_FREE_AFTER_SAVE:
                $registers['pc'] = self::POOL_FREE_READ_HEAD;
                break;
            case self::POOL_FREE_AFTER_THRESHOLD:
                if ((($registers['ccr'] ?? 0) & 1) === 0) {
                    $this->releasePoolBacking($registers, (($registers['a1'] ?? 0) - GuestPools::LARGE_NODE_HEADER) & 0xFFFFFFFF);
                    break;
                }
                $registers['pc'] = self::POOL_FREE_SAVE_A3;
                break;
            case self::POOL_FREE_SELECT_NODE:
                $registers['a3'] = $registers['d1'] ?? 0;
                $registers['pc'] = self::POOL_FREE_READ_NEXT;
                break;
            case self::POOL_FREE_CHECK_NEXT:
                if (($registers['d1'] ?? 0) === 0) {
                    $this->badPooledFree($registers);
                    break;
                }
                $registers['pc'] = self::POOL_FREE_READ_FLAG;
                break;
            case self::POOL_FREE_CHECK_FLAG:
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $this->badPooledFree($registers);
                    break;
                }
                $registers['pc'] = self::POOL_FREE_COMPARE_LOWER;
                break;
            case self::POOL_FREE_CHECK_LOWER:
                $registers['pc'] = (($registers['ccr'] ?? 0) & 1) !== 0
                    ? self::POOL_FREE_SELECT_NODE : self::POOL_FREE_COMPARE_UPPER;
                break;
            case self::POOL_FREE_CHECK_UPPER:
                if ((($registers['ccr'] ?? 0) & 1) === 0) {
                    $registers['pc'] = self::POOL_FREE_SELECT_NODE;
                    break;
                }
                $this->startSmallPooledDeallocation($registers);
                break;
            case self::POOL_FREE_FINISH_UNLINK:
                $node = $registers['d0'] ?? 0;
                $this->pools->forgetBacking($node);
                $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolBacking::RELEASE);
                break;
            case self::POOL_FREE_CHECK_BUBBLE:
                if (($registers['d1'] ?? 0) === 0) {
                    $registers['pc'] = self::POOL_FREE_FINISH_BUBBLE;
                    break;
                }
                $registers['a0'] = $registers['d1'];
                $registers['pc'] = self::POOL_FREE_WRITE_BUBBLE_BEFORE;
                break;
            case self::POOL_FREE_FINISH_BUBBLE:
                $registers['a1'] = $registers['a3'] ?? 0;
                $registers['pc'] = self::POOL_FREE_RESTORE_A3;
                break;
            case self::POOL_FREE_CHECK_RELEASE:
                if ((($registers['ccr'] ?? 0) & 4) !== 0) {
                    $this->releasePoolBacking($registers, $registers['a1'] ?? 0);
                    break;
                }
                $registers['pc'] = self::POOL_RETURN;
                break;
            case self::POOL_FREE_BAD_AFTER_RESTORE:
                $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolBacking::BAD_ADDRESS);
                break;
        }
    }

    /** @param array<string, int> $registers */
    private function badPooledFree(array &$registers): void
    {
        $registers['pc'] = self::POOL_FREE_BAD_RESTORE_A3;
    }

    /** @param array<string, int> $registers */
    private function startSmallPooledDeallocation(array &$registers): void
    {
        $node = $registers['a3'] ?? 0;
        $returnSlot = (($registers['a7'] ?? 0) - 4) & 0xFFFFFFFF;
        $this->poolDeallocations[$returnSlot] = [
            'pool' => $registers['a0'] ?? 0,
            'node' => $node,
            'address' => $registers['a1'] ?? 0,
            'length' => $registers['d0'] ?? 0,
            'alert' => 0,
        ];
        $registers['a0'] = $node;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestPoolBacking::DEALLOCATE_IN_PUDDLE);
    }

    /** @param array<string, int> $registers */
    private function completeSmallPooledDeallocation(array &$registers): void
    {
        $stack = $registers['a7'] ?? 0;
        $returnSlot = ($stack - 4) & 0xFFFFFFFF;
        $request = $this->poolDeallocations[$returnSlot] ?? throw new \LogicException('FreePooled lost its deallocation frame');
        unset($this->poolDeallocations[$returnSlot]);
        if ($request['alert'] === 0) {
            $address = $request['address'];
            $length = $request['length'];
            $start = $address & 0xFFFFFFF8;
            $end = $start + GuestMemoryHeader::deallocationSize($address, $length);
            $this->ports->retireStoredMessages($start, $end);
            $storage = $this->memory->blockContaining($address, 1);
            if ($storage !== null) {
                $this->semaphores->retireBlock($storage, $start, $end);
            }
            $this->pools->releaseRange($request['pool'], $request['node'], $address, $length);
        }
        if ($request['alert'] === GuestMemoryHeader::MEM_CORRUPT) {
            $this->popGuestRegisters($registers, $stack, ['a3']);
            $registers['pc'] = self::POOL_RETURN;

            return;
        }
        $registers['pc'] = self::POOL_FREE_READ_BUBBLE_PREV;
    }

    /** @param array<string, int> $registers */
    private function releasePoolBacking(array &$registers, int $node): void
    {
        $registers['a1'] = $registers['d0'] = $node;
        $this->setLongConditionCodes($registers, $node);
        $registers['pc'] = self::POOL_FREE_READ_SUCCESSOR;
    }

    /** @param array<string, int> $registers exec.library AddMemList(). */
    private function startMemoryListRegistration(array &$registers, int $base, int $length): void
    {
        if ($this->memory->isRamRange($base, $length)) {
            $this->memory->validateRegion($base, $length, $this->donatesAllocatedMemory($base, $length));
        }
        // Keep the allocator from reusing an available range while its header is prepared.
        $this->deferGuestDispatch();
        $this->pendingMemoryListLengths[] = $length;
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestAddMemList::START);
    }

    private function registerPreparedMemoryList(int $base): void
    {
        $length = end($this->pendingMemoryListLengths);
        if ($length === false) {
            throw new \LogicException('AddMemList is missing its input length');
        }
        try {
            $donated = $this->donatesAllocatedMemory($base, $length);
            $this->memory->registerPreparedRegion($base, $length, $donated);
            if ($donated) {
                $this->allocations->forget($base);
            }
        } catch (\Throwable $error) {
            $this->completeMemoryListRegistration();

            throw $error;
        }
    }

    private function completeMemoryListRegistration(): void
    {
        array_pop($this->pendingMemoryListLengths);
        $this->permitGuestDispatch();
    }

    private function donatesAllocatedMemory(int $base, int $length): bool
    {
        return $length !== 0 && $this->allocations->accessibleSize($this->task, $base) === $length;
    }

    /** @param array<string, int> $registers */
    private function claimSystemAllocation(array &$registers): void
    {
        $header = $registers['a0'] ?? 0;
        $address = $registers['a1'] ?? 0;
        $span = $registers['d0'] ?? 0;
        $length = $this->allocation->originalLength($registers['a7'] ?? 0, $span);
        if ($span !== 0) {
            // Reserve the span without replacing the links the guest will update.
            if ($this->memory->regionAt($address) !== $header
                || $this->memory->allocateAt($address, $length, publishHeader: false) === 0
            ) {
                $this->allocation->fail($registers);

                return;
            }
            $this->allocations->claim($this->task, $address, $length);
        }
        $this->allocation->writeSelectedChunk($registers);
    }

    /** @param array<string, int> $registers */
    private function commitSystemDeallocation(array &$registers, bool $join): void
    {
        $header = $registers['a0'] ?? 0;
        $address = $registers['a1'] ?? 0;
        $size = $registers['d0'] ?? 0;
        $end = $address + $size;
        if ($this->memory->regionAt($address) !== $header || $this->memory->regionAt($end - 1) !== $header) {
            $registers['d3'] = $end & 0xFFFFFFFF;
            $registers['ccr'] = $end > 0xFFFFFFFF ? 0x10 : 0;
            $registers['pc'] = GuestDeallocation::CORRUPT_ALERT_PC;

            return;
        }
        $block = $this->allocations->block($address);
        if ($block !== null && (($block['size'] + 7) & ~7) === $size && $this->memory->isPinned($address)) {
            $this->allocationBridge($block['owner'])->prepareGuestAllocationRelease($address, $block['size']);
            if ($this->memory->isPinned($address)) {
                $this->allocations->release($address);
                $registers['pc'] = GuestDeallocation::RESTORE_PC;

                return;
            }
        }
        $this->deallocation->stageSystemRange($registers, $address, $size, $join);
    }

    /** @param array<string, int> $registers */
    private function completeSystemDeallocation(array &$registers): void
    {
        $stack = $registers['a7'] ?? 0;
        $range = $this->deallocation->takeSystemRange($stack) ?? throw new \LogicException('The system deallocation has no range');
        $changes = $this->deallocation->takeChanges($stack);
        $observers = [];
        try {
            [$address, $size] = $range;
            $this->releaseSystemDeallocation($address, $size, static function (\Closure $observer) use (&$observers): void {
                $observers[] = $observer;
            });
        } catch (\Throwable $error) {
            $this->rollbackDeallocation($changes);

            throw $error;
        }
        // A release observer may free or allocate storage of its own.
        foreach ($observers as $observer) {
            $observer();
        }
        $registers['pc'] = GuestDeallocation::RESTORE_PC;
    }

    /** @param \Closure(\Closure(): void): void $deferObserver */
    private function releaseSystemDeallocation(int $address, int $size, \Closure $deferObserver): void
    {
        // The guest already linked and coalesced the free range.
        $block = $this->allocations->block($address);
        if ($block !== null && (($block['size'] + 7) & ~7) === $size) {
            $this->allocationBridge($block['owner'])->prepareGuestAllocationRelease($address, $block['size']);
            $this->allocations->release($address, $deferObserver);
        } else {
            $this->releaseGuestRange($address, $address + $size, $deferObserver);
        }
    }

    /** @param array<string, int> $registers */
    private function alertRepeatedDeallocation(array &$registers): void
    {
        $slot = $registers['a7'] ?? 0;
        if (isset($this->poolDeallocations[$slot])) {
            $this->poolDeallocations[$slot]['alert'] = GuestMemoryHeader::FREE_TWICE;
        }
        // A returning Alert must then return from Deallocate to its own caller.
        $this->callAlertWithSavedD7($registers, GuestMemoryHeader::FREE_TWICE, static function (array $result): array {
            $result['pc'] = GuestDeallocation::RETURN_PC;

            return $result;
        });
    }

    /** @param array<string, int> $registers */
    private function alertCorruptDeallocation(array &$registers): void
    {
        $stack = $registers['a7'] ?? 0;
        $slot = $stack + GuestDeallocation::SAVED_BYTES;
        if (isset($this->poolDeallocations[$slot])) {
            $this->poolDeallocations[$slot]['alert'] = GuestMemoryHeader::MEM_CORRUPT;
        }
        $savedD7 = $registers['d7'] ?? 0;
        $this->deallocation->takeSystemRange($stack);
        $changes = $this->deallocation->takeChanges($stack);
        $this->callAlert($registers, GuestMemoryHeader::MEM_CORRUPT, function (array $result) use ($changes, $savedD7): array {
            $this->rollbackDeallocation($changes);
            $result['d7'] = $savedD7;
            $result['pc'] = GuestDeallocation::RESTORE_PC;

            return $result;
        });
    }

    /** @param array<int, array{int, int}> $changes */
    private function rollbackDeallocation(array $changes): void
    {
        foreach ($changes as $address => [$before, $written]) {
            if ($this->memory->readLong($address) === $written) {
                $this->memory->writeLong($address, $before);
            }
        }
    }

    /**
     * @param array<string, int> $registers
     * @param Callback|null $complete
     */
    private function callAlertWithSavedD7(array &$registers, int $alert, ?\Closure $complete = null): void
    {
        $stack = $this->pushGuestRegisters($registers, ['d7']);
        $this->callAlert($registers, $alert, function (array $result) use ($stack, $complete): array {
            $this->popGuestRegisters($result, $stack, ['d7']);
            $this->setLongConditionCodes($result, $result['d7'] ?? 0);

            return $complete?->__invoke($result) ?? $result;
        });
    }

    /** @param array<string, int> $registers */
    private function finishAllocAbs(array &$registers): void
    {
        $this->absoluteAllocation->forgetLength($registers['a7'] ?? 0);
        $registers['pc'] = self::RETURN_PC + self::PERMIT_OFFSET;
    }

    /** @param array<string, int> $registers */
    private function claimAbsoluteSystemMemory(array &$registers): void
    {
        $header = $registers['a0'] ?? 0;
        $address = $registers['a3'] ?? 0;
        $span = $registers['d0'] ?? 0;
        if ($this->memory->regionAt($address) !== $header) {
            GuestAbsoluteAllocation::finish($registers, 0);

            return;
        }
        $length = $this->absoluteAllocation->reservationLength($registers['a7'] ?? 0, $span);
        $claimed = $span === 0
            ? $this->memory->splitFreeRange($header, $address, publishHeader: false)
            : $this->memory->allocateAt($address, $length, publishHeader: false) !== 0;
        if (!$claimed) {
            GuestAbsoluteAllocation::finish($registers, 0);

            return;
        }
        if ($span !== 0) {
            $this->allocations->claim($this->task, $address, $length);
        }
        $this->absoluteAllocation->writeSelectedChunk($registers);
    }

    /**
     * @param array<string, int> $registers
     * @param list<string> $names
     */
    private function pushGuestRegisters(array &$registers, array $names): int
    {
        $stack = ($registers['a7'] ?? 0) - 4 * count($names);
        $this->memory->write($stack, pack('N*', ...array_map(static fn(string $name): int => $registers[$name] ?? 0, $names)));
        $registers['a7'] = $stack;

        return $stack;
    }

    /**
     * @param array<string, int> $registers
     * @param list<string> $names
     */
    private function popGuestRegisters(array &$registers, int $stack, array $names): void
    {
        foreach ($names as $name) {
            $registers[$name] = $this->memory->readLong($stack);
            $stack += 4;
        }
        $registers['a7'] = $stack;
    }

    private function requireCompletedIO(int $address, GuestMessage $request): void
    {
        if ($request->queuedOn !== null || !$this->checkIO($address)) {
            throw new \LogicException('Cannot free a 68k I/O request in flight');
        }
    }

    /** @param \Closure(\Closure(): void): void $deferObserver */
    private function releaseGuestRange(int $address, int $end, \Closure $deferObserver): void
    {
        $blocks = $this->allocations->coveringRange($address, $end);
        if ($blocks === []) {
            throw new \DomainException('Deallocation range exceeds the tracked guest allocations');
        }
        $this->requireRawStorageRange($address, $end);
        foreach ($blocks as $block => $size) {
            if ($this->memory->isPinned($block)) {
                throw new \LogicException('Cannot split or combine pinned 68k storage');
            }
            $owner = $this->allocationBridge($this->allocations->block($block)['owner'] ?? null);
            if ($owner !== $this) {
                $owner->requireRawStorageRange(max($address, $block), min($end, ($block + $size + 7) & ~7));
            }
        }
        foreach ($blocks as $block => $size) {
            $blockEnd = ($block + $size + 7) & ~7;
            if ($block >= $address && $blockEnd <= $end) {
                $this->allocations->release($block, $deferObserver);
            } else {
                $this->allocations->releasePart($block, max($block, $address), min($blockEnd, $end), $deferObserver);
            }
        }
    }

    private function allocationBridge(?Task $owner): self
    {
        if ($owner === null || $owner === $this->task) {
            return $this;
        }

        return ($this->activeBridge)($owner) ?? $this;
    }

    private function requireRawStorageRange(int $address, int $end): void
    {
        $records = array_fill_keys(array_keys($this->semaphores->bidsFor($this->task)), GuestSemaphoreMessage::RECORD_SIZE)
            + array_fill_keys(array_keys($this->ownedPorts), GuestPorts::PORT_SIZE);
        foreach (array_keys($this->ioRequests + $this->outgoing) as $message) {
            $records[$message] = max(GuestMessage::HEADER_SIZE, $this->memory->readWord($message + 18));
        }
        foreach ($records as $record => $size) {
            if ($record < $end && $record + $size > $address) {
                throw new \LogicException('Cannot split or combine storage holding a guest port or message record');
            }
        }
        if ($this->modules->hasOpenDeviceRequestInRange($address, $end, self::IO_SIZE)) {
            throw new \LogicException('Cannot split or combine storage holding an open 68k I/O request');
        }
    }

    private function prepareGuestAllocationRelease(int $address, int $allocated): void
    {
        foreach (array_keys($this->semaphores->bidsFor($this->task)) as $bidAddress) {
            if ($bidAddress >= $address && $bidAddress < $address + $allocated) {
                throw new \LogicException('Cannot free a 68k semaphore bid in flight');
            }
        }
        foreach ($this->ioRequests as $requestAddress => $request) {
            if ($requestAddress >= $address && $requestAddress < $address + $allocated) {
                $this->requireCompletedIO($requestAddress, $request);
                $this->forgetIORequest($requestAddress);
            }
        }
        foreach ($this->outgoing as $messageAddress => $message) {
            if ($messageAddress >= $address && $messageAddress < $address + $allocated) {
                if ($message->state !== MessageState::Free) {
                    throw new \LogicException('Cannot free a 68k message in flight');
                }
                $this->ports->forgetMessage($message);
                unset($this->outgoing[$messageAddress]);
            }
        }
        foreach ($this->ownedPorts as $portAddress => $created) {
            if ($portAddress >= $address && $portAddress < $address + $allocated) {
                $port = $this->port($portAddress);
                if ($created || $this->exec->ports->isPublic($port) || $port->first() !== null || $this->ports->hasRepliesTo($port)) {
                    throw new \LogicException('Cannot free a 68k port that is still in use');
                }
                $this->ports->unregister($portAddress);
                unset($this->ownedPorts[$portAddress]);
            }
        }
        $this->semaphores->retireBlock($address);
        $this->modules->retireStorage($address);
    }

    /** @param array<string, int> $registers exec.library CopyMem() and CopyMemQuick(). */
    private function copyMem(array &$registers, int $source, int $destination, int $length, bool $quick): void
    {
        if ($this->memoryCopy->needsBusTransfers($source, $destination, $length, $registers['a7'] ?? 0, $quick)) {
            $this->memoryCopy->start($registers, $quick);

            return;
        }
        $extend = ($registers['ccr'] ?? 0) & 0x10;
        $short = $length < 12;
        if (!$quick && !$short && ($source & 1) !== 0) {
            $this->memory->writeByte($destination, $this->memory->readByte($source));
            $source = ($source + 1) & 0xFFFFFFFF;
            $destination = ($destination + 1) & 0xFFFFFFFF;
            --$length;
            $extend = 0;
        }

        if (!$quick && ($short || ($destination & 1) !== 0)) {
            $lastByte = $this->copyMemData($source, $destination, 0, 0, $length);
            $copied = $length;
            $registers['d0'] = (($length & 0xFFFF) << 16) | 0xFFFF;
            $registers['d1'] = ($short ? 0 : ($destination & 0xFFFF0000)) | 0xFFFF;
        } else {
            $blockBytes = $length >= 120 ? $length - $length % 48 : 0;
            $remainder = $length - $blockBytes;
            $longBytes = $remainder & ~3;
            $tailBytes = $quick ? 0 : $length & 3;
            // CopyMem retains the high word of the byte count in its saved counter.
            $residual = $quick ? 0 : ($length & 0xFFFF0000) | $tailBytes;
            $counterSlot = (($registers['a7'] ?? 0) - 4) & 0xFFFFFFFF;
            $this->memory->writeLong($counterSlot, $residual);
            if ($blockBytes !== 0) {
                $saved = ['d2', 'd3', 'd4', 'd5', 'd6', 'd7', 'a2', 'a3', 'a4', 'a5', 'a6'];
                $words = array_map(static fn(string $name): int => $registers[$name] ?? 0, $saved);
                $this->memory->write(($counterSlot - 44) & 0xFFFFFFFF, pack('N*', ...$words));
            }
            $copied = $blockBytes + $longBytes + $tailBytes;
            $lastByte = $this->copyMemData($source, $destination, $blockBytes, $longBytes, $tailBytes);
            $extend = $longBytes === 0 && ($remainder & 2) !== 0 ? 0x10 : 0;

            if ($residual !== 0) {
                $registers['d0'] = 0xFFFF;
                $registers['d1'] = ($residual & 0xFFFF0000) | 0xFFFF;
            } else {
                $registers['d0'] = $longBytes === 0 ? 0 : ((intdiv($longBytes, 4) - 1) << 16) | 0xFFFF;
                $registers['d1'] = 0;
            }
        }

        $registers['a0'] = ($source + $copied) & 0xFFFFFFFF;
        $registers['a1'] = ($destination + $copied) & 0xFFFFFFFF;
        $registers['ccr'] = $extend;
        $this->setLongConditionCodes($registers, $this->signedByte($lastByte));
    }

    /** Return the final byte from the byte-copy phase, or zero when that phase did no work. */
    private function copyMemData(int $source, int $destination, int $blockBytes, int $longBytes, int $tailBytes): int
    {
        $length = $blockBytes + $longBytes + $tailBytes;
        if ($length === 0) {
            return 0;
        }
        if (($destination <= $source || $destination >= $source + $length)
            && $this->memory->isRamRange($destination, $length)
            && ($this->memory->isRamRange($source, $length) || $this->memory->isRomRange($source, $length))
        ) {
            $data = $this->memory->read($source, $length);
            $this->memory->write($destination, $data);

            return $tailBytes === 0 ? 0 : ord($data[$length - 1]);
        }

        // A block reads all twelve longwords before writing any of them.
        $offset = 0;
        for (; $offset < $blockBytes; $offset += 48) {
            $words = [];
            for ($byte = 0; $byte < 48; $byte += 4) {
                $words[$byte] = $this->memory->readLong(($source + $offset + $byte) & 0xFFFFFFFF);
            }
            foreach ($words as $byte => $word) {
                $this->memory->writeLong(($destination + $offset + $byte) & 0xFFFFFFFF, $word);
            }
        }
        $longEnd = $blockBytes + $longBytes;
        for (; $offset < $longEnd; $offset += 4) {
            $word = $this->memory->readLong(($source + $offset) & 0xFFFFFFFF);
            $this->memory->writeLong(($destination + $offset) & 0xFFFFFFFF, $word);
        }
        $lastByte = 0;
        for (; $offset < $length; ++$offset) {
            $lastByte = $this->memory->readByte(($source + $offset) & 0xFFFFFFFF);
            $this->memory->writeByte(($destination + $offset) & 0xFFFFFFFF, $lastByte);
        }

        return $lastByte;
    }

    /** Publish the host projection for an exec.library CreateMsgPort() record. */
    private function bindCreatedMsgPort(int $address, int $bit): void
    {
        $task = $this->exec->running();
        $priority = $this->signedByte($this->memory->readByte($address + 9));
        $port = new MsgPort(priority: $priority, sigTask: $task, sigBit: $bit & 31);
        $port->createdBy($task->run);
        $this->registerGuestPort($address, $port, initialise: false);
        $this->ownedPorts[$address] = true;
    }

    private function registerRawPort(int $address): MsgPort
    {
        $this->assertOwnStorage($address, GuestPorts::PORT_SIZE);
        $port = $this->bindRawPort($address);
        $this->ownedPorts[$address] = false;

        return $port;
    }

    private function bindRawPort(int $address): MsgPort
    {
        if (!$this->ports->hasInitialisedGuestList($address)) {
            throw new \DomainException(sprintf('Unknown or uninitialised 68k message port $%08X', $address));
        }
        $action = match ($this->memory->readByte($address + GuestPorts::FLAGS_OFFSET) & 3) {
            0 => PortAction::Signal,
            1 => PortAction::SoftInt,
            2, 3 => PortAction::Ignore, // Direct guest callbacks run in the context of a guest sender.
        };
        $taskAddress = $this->memory->readLong($address + GuestPorts::SIGNAL_TARGET_OFFSET);
        $task = $action === PortAction::Signal && $taskAddress !== 0 ? $this->tasks->resolve($taskAddress) : null;
        $softInt = $action === PortAction::SoftInt && $taskAddress !== 0
            ? $this->portInterrupt($taskAddress) ?? throw new \DomainException('68k Interrupt record lies outside allocated storage')
            : null;
        $port = new MsgPort(sigTask: $task, sigBit: $this->memory->readByte($address + GuestPorts::SIGNAL_BIT_OFFSET) & 31, action: $action, softInt: $softInt);
        $this->registerGuestPort($address, $port, initialise: false);

        return $port;
    }

    private function bindPersistentPort(int $address): void
    {
        if (!$this->memory->isRamRange($address, GuestPorts::PORT_SIZE)) {
            return;
        }
        $storage = $this->memory->blockContaining($address, GuestPorts::PORT_SIZE);
        if ($storage !== null && !$this->modules->retainsBlock($storage)) {
            return;
        }
        try {
            $port = $this->bindRawPort($address);
        } catch (\DomainException) {
            // AddPort does not require the notification target to be ready.
            return;
        }
        if ($storage !== null) {
            $this->ports->followStorage($this->exec->ports, $address, $port);
        }
    }

    public function discoverRawPort(int $address): ?MsgPort
    {
        if ($this->ownedStorage($address, GuestPorts::PORT_SIZE) === null) {
            return null;
        }
        try {
            return $this->registerRawPort($address);
        } catch (BusFault|\DomainException) {
            // Guest code can publish the pointer before finishing the port record.
            return null;
        }
    }

    private function registerGuestPort(int $address, MsgPort $port, bool $initialise): void
    {
        $this->ports->register($address, $port, $initialise, fn(): array => $this->portNotification($address));
    }

    /** @return PortNotification */
    private function portNotification(int $address): array
    {
        $pointer = $this->memory->readLong($address + GuestPorts::SIGNAL_TARGET_OFFSET);
        $target = $pointer === 0 ? null : match ($this->memory->readByte($address + GuestPorts::FLAGS_OFFSET) & 3) {
            0 => $this->tasks->mappedTask($pointer),
            1 => $this->portInterrupt($pointer),
            3 => fn() => ($this->runPortCallback)($address, $pointer),
            default => null,
        };

        return [$target, $this->portSignalMask($address)];
    }

    private function portInterrupt(int $interrupt): ?Interrupt
    {
        if ($this->memory->blockContaining($interrupt, GuestInterrupts::INTERRUPT_SIZE) === null) {
            return null;
        }
        $priority = $this->signedByte($this->memory->readByte($interrupt + 9));
        $registered = $this->portInterrupts[$interrupt] ?? null;
        if ($registered !== null && ($registered->pending || $registered->priority === $priority)) {
            return $registered;
        }

        return $this->portInterrupts[$interrupt] = new Interrupt(
            priority: $priority,
            code: function () use ($interrupt): void {
                $this->guestInterrupts->cause($interrupt, $this->image, $this->exec->interrupts->nextSequence());
                ($this->wakeGuestInterrupts)();
            },
        );
    }

    /** Release the host projection after exec.library DeleteMsgPort() invalidates its record. */
    private function unbindDeletedMsgPort(int $address): void
    {
        $port = $this->ports->resolve($address);
        if ($port !== null) {
            $this->ports->unregister($address);
            unset($this->ownedPorts[$address]);
            $port->sigTask = null;
        }
    }

    private function deletableMsgPort(int $address): ?MsgPort
    {
        $port = $this->ports->resolve($address);
        if ($port === null) {
            return null;
        }
        if (!($this->ownedPorts[$address] ?? false)) {
            throw new \LogicException('DeleteMsgPort needs a port created by this guest');
        }
        if ($this->ports->hasRepliesTo($port)) {
            throw new \LogicException('Cannot delete a reply port with a 68k message in flight');
        }
        $this->exec->ports->assertCanDeleteMsgPort($port);

        return $port;
    }

    /** @param array<string, int> $registers exec.library PutMsg(). */
    private function putMsg(array &$registers, int $portAddress, int $address): void
    {
        $port = $this->ports->resolve($portAddress);
        if ($port === null || $this->ports->guestAddressOf($port) !== 0) {
            $this->putMsgRecord($address);
            $registers['pc'] = self::PUT_MSG_START;

            return;
        }
        $this->exec->ports->putMsg($port, $this->preparePutMsg($address));
        $this->releaseReceipt($address);
    }

    private function putMsgRecord(int $address): ?Message
    {
        $previous = $this->outgoing[$address] ?? null;
        if ($previous?->state === MessageState::Free) {
            return null;
        }
        $existing = $this->ports->message($address);
        if ($existing !== null) {
            $known = $this->ioRequests[$address] ?? $this->received[$address]['message'] ?? null;
            if ($existing->queuedOn !== null || ($known !== $existing && !$this->returnedStorageMessage($address, $existing))) {
                throw new \LogicException('68k message is already in flight');
            }
        }

        return $existing;
    }

    private function preparePutMsg(int $address): Message
    {
        $existing = $this->putMsgRecord($address);
        // A recipient can initialise the reply port after PutMsg.
        try {
            $reply = $this->ports->resolveOrDiscover($this->memory->readLong($address + 14));
        } catch (BusFault|\DomainException) {
            $reply = null;
        }
        if ($existing !== null) {
            if (!$this->returnedStorageMessage($address, $existing)) {
                $existing->replyPort = $reply;

                return $existing;
            }
            $this->releaseReceipt($address);
            $this->ports->forgetMessage($existing);
        }
        $previous = $this->outgoing[$address] ?? null;
        if ($previous?->state === MessageState::Free) {
            $this->ports->forgetMessage($previous);
            unset($this->outgoing[$address]);
        }

        return $this->registerOutgoingMessage($address, $reply);
    }

    /** @phpstan-assert-if-true GuestMessage $message */
    private function returnedStorageMessage(int $address, Message $message): bool
    {
        return $message instanceof GuestMessage && $this->ports->tracksMessageStorage($address)
            && ($message->state === MessageState::Replied || $message->state === MessageState::Free);
    }

    private function finishPortAppend(int $address): void
    {
        if (!$this->memory->isRamRange($address, 4)) {
            return;
        }
        // The new successor identifies the linked queue even if a fault
        // handler changed the register used for notification.
        $portAddress = ($this->memory->readLong($address) - GuestPorts::LIST_OFFSET - 4) & 0xFFFFFFFF;
        $port = $this->ports->resolveOrDiscover($portAddress);
        if ($port === null) {
            $this->bindPersistentPort($portAddress);
            $port = $this->ports->resolve($portAddress);
        }
        $message = $this->ports->message($address);
        if ($port === null || ($message === null && !$this->messageHeaderInRam($address))) {
            return;
        }
        if ($this->memory->readByte($address + 8) === 7) { // NT_REPLYMSG
            $message ??= $this->registerOutgoingMessage($address, $port);
            $message->replyPort = $port;
            $port->enqueue($message, MessageState::Replied, project: false);
        } else {
            $port->enqueue($this->preparePutMsg($address), MessageState::Queued, project: false);
        }
        $this->releaseReceipt($address);
    }

    private function registerOutgoingMessage(int $address, ?MsgPort $reply): GuestMessage
    {
        if (!$this->messageHeaderInRam($address)) {
            throw new \DomainException('Guest message header lies outside its storage');
        }
        $storage = $this->memory->blockContaining($address, GuestMessage::HEADER_SIZE);
        $local = $storage !== null
            && ($this->allocations->owns($this->task, $storage) || in_array($storage, $this->segmentsAndStack, true));
        $length = max(GuestMessage::HEADER_SIZE, $this->memory->readWord($address + 18));
        if (!$this->memory->isRamRange($address, $length)
            || $this->memory->blockContaining($address, $length) !== $storage
            || ($this->pools->contains($address, GuestMessage::HEADER_SIZE) && !$this->pools->contains($address, $length))) {
            $length = GuestMessage::HEADER_SIZE;
        }

        $message = $this->registerMessage($address, $length, $reply, opaqueName: true, trackStorage: !$local);
        if ($local) {
            $this->outgoing[$address] = $message;
        }

        return $message;
    }

    private function messageHeaderInRam(int $address): bool
    {
        return $this->memory->isRamRange($address, GuestMessage::HEADER_SIZE)
            && $this->memory->blockContaining($address, 1) === $this->memory->blockContaining($address, GuestMessage::HEADER_SIZE);
    }

    private function registerMessage(int $address, int $length, ?MsgPort $reply, bool $opaqueName = false, bool $trackStorage = false): GuestMessage
    {
        if (!$trackStorage) {
            $this->assertOwnStorage($address, $length);
        }
        $name = $this->memory->readLong($address + 10);
        try {
            $label = $name === 0 ? null : $this->memory->readString($name);
        } catch (BusFault|\DomainException $error) {
            if (!$opaqueName) {
                throw $error;
            }
            $label = null;
        }
        $message = new GuestMessage(
            $this->memory,
            $address,
            $this->memory->read($address + GuestMessage::HEADER_SIZE, $length - GuestMessage::HEADER_SIZE),
            $label,
            $this->signedByte($this->memory->readByte($address + 9)),
            $reply,
        );
        $this->ports->rememberMessage($message, $trackStorage ? $length : null);

        return $message;
    }

    private function finishFreeReply(int $address): void
    {
        $message = $this->ports->message($address);
        if ($message !== null) {
            $message->replyPort = null;
            $this->exec->ports->replyMsg($message);
        }
        $this->releaseReceipt($address);
    }

    /** @param array<string, int> $registers exec.library ReplyMsg(). */
    private function deliverReply(array &$registers, int $address, int $portAddress): void
    {
        $reply = $this->ports->resolve($portAddress);
        if ($reply === null || $this->ports->guestAddressOf($reply) !== 0) {
            $registers['pc'] = self::PORT_APPEND_START;

            return;
        }

        $message = $this->ports->message($address) ?? $this->registerOutgoingMessage($address, $reply);
        $message->replyPort = $reply;
        $this->exec->ports->replyMsg($message);
        $this->releaseReceipt($address);
        $registers['pc'] = self::REPLY_MSG_RETURN;
    }

    /**
     * @param array<string, int> $registers
     * @param \Closure(array<string, int>): int $execute
     */
    public function invokePortCallback(array $registers, int $address, int $entry, \Closure $execute): void
    {
        $frameDepth = count($this->callbackFrames);
        $disableDepth = $this->disableDepth;
        $this->disableFromGuest($registers);
        try {
            $registers['d0'] = (($address + GuestPorts::LIST_OFFSET + 4) & 0xFFFF0000) | 3;
            $registers['d1'] = $entry;
            $registers['a1'] = $address;
            $this->enterPortCallback($registers, $entry, softInt: false);
            $execute($registers);
        } catch (\Throwable $error) {
            while (count($this->callbackFrames) > $frameDepth) {
                $frame = array_pop($this->callbackFrames);
                foreach ($frame['pins'] as $block) {
                    $this->memory->unpin($block);
                }
                if ($frame['forbid']) {
                    Exec::atomic($this->permit(...));
                }
            }
            if ($this->disableDepth > $disableDepth) {
                $this->setInterruptDisableNest($disableDepth - 1);
                if ($disableDepth <= 0) {
                    $this->guestInterrupts->setMasterEnabled(true);
                }
            }
            while ($this->interruptPermits > 0) {
                --$this->interruptPermits;
                Exec::atomic($this->exec->permit(...));
            }

            throw $error;
        }
    }

    /** @param array<string, int> $registers */
    private function enterPortCallback(array &$registers, int $target, bool $softInt): void
    {
        $entry = $softInt ? self::SYS_BASE - self::CAUSE_OFFSET : $target;
        $this->enterCallback($registers, $entry, function (array $result): array {
            $result['ccr'] = $this->enableConditionCodes(($this->disableDepth - 1) & 0xFF);

            return $result;
        }, permit: $this->enableInterrupts(...));
        $registers[$softInt ? 'a1' : 'a0'] = $target;
        $this->setLongConditionCodes($registers, $softInt ? 0 : 1);
        $registers['a6'] = self::SYS_BASE;
    }

    private function replyDestination(int $address): ?MsgPort
    {
        $reply = $this->memory->readLong($address + 14);

        return $reply === 0 ? null : $this->port($reply);
    }

    private function releaseReceipt(int $address): void
    {
        if ($this->received[$address]['native'] ?? false) {
            $this->ports->releaseNative($address);
        }
        unset($this->received[$address]);
    }

    private function portSignalMask(int $address): int
    {
        return 1 << ($this->memory->readByte($address + GuestPorts::SIGNAL_BIT_OFFSET) & 31);
    }

    /** @param array<string, int> $registers exec.library GetMsg(). */
    private function getMsg(array &$registers): void
    {
        unset($this->listRemovals[$registers['a7'] ?? 0]);
        $registers['pc'] = self::GET_MSG_START;
    }

    private function recordReceipt(int $address, Message $message): void
    {
        $sent = $this->outgoing[$address] ?? null;
        if ($sent === $message && $sent->state === MessageState::Replied) {
            unset($this->outgoing[$address]);
            $this->ports->forgetMessage($sent);
        } elseif ($message instanceof GuestMessage && $message->state === MessageState::Replied && $this->ports->isStaticMessage($address)) {
            $this->ports->forgetMessage($message);
        } elseif ($message instanceof GuestSemaphoreMessage) {
            $this->retireBid($message);
        } elseif (($this->ioRequests[$address] ?? null) === $message && $message->state === MessageState::Replied) {
            $this->forgetIORequest($address);
        } elseif (!isset($this->received[$address])) {
            $this->received[$address] = ['message' => $message, 'native' => $this->ports->retainNative($address)];
        }
    }

    private function port(int $address): MsgPort
    {
        return $this->ports->resolveOrDiscover($address) ?? $this->registerRawPort($address);
    }

    private function registerPortForDelivery(int $address): void
    {
        if ($this->ports->resolve($address) === null && $this->ownedStorage($address, GuestPorts::PORT_SIZE) !== null) {
            $this->registerRawPort($address);
        }
    }

    /** @param array<string, int> $registers Import an exec.library Procure() grant before delivery. */
    private function recordProcureGrant(array $registers): void
    {
        $semaphore = $this->semaphores->mapped($registers['a0'] ?? 0);
        $address = $registers['a1'] ?? 0;
        if ($semaphore === null || !$this->memory->isRamRange($address, GuestSemaphoreMessage::RECORD_SIZE)) {
            return;
        }
        $previous = $this->ports->message($address);
        if ($previous instanceof GuestSemaphoreMessage) {
            $this->retireBid($previous);
        }
        $current = (($registers['a6'] ?? self::SYS_BASE) + self::THIS_TASK - self::SYS_BASE) & 0xFFFFFFFF;
        $taskAddress = $this->memory->isRamRange($current, 4) ? $this->memory->readLong($current) : 0;
        $task = $this->tasks->mappedTask($taskAddress) ?? $this->task;
        $bid = new GuestSemaphoreMessage(
            $this->memory,
            $address,
            $task,
            $taskAddress,
            $this->semaphores,
            null,
            ($registers['d1'] ?? 0) !== 0,
        );
        $this->semaphores->rememberBid($bid);
        $bid->recordGuestGrant($semaphore);
    }

    private function discoverBidReplyPort(int $address): void
    {
        if (!$this->memory->isRamRange($address, GuestSemaphoreMessage::RECORD_SIZE)) {
            return;
        }
        $reply = $this->memory->readLong($address + 14);
        if ($reply !== 0 && $this->ports->resolveOrDiscover($reply) === null) {
            $this->bindPersistentPort($reply);
        }
    }

    private function retainVacatedBid(int $stack, int $address): void
    {
        $bid = $this->semaphores->bidAt($address);
        if ($bid !== null) {
            $this->vacatingSemaphoreBids[$stack] = $bid;
        }
    }

    private function finishVacatedBid(int $stack): void
    {
        $bid = $this->vacatingSemaphoreBids[$stack] ?? null;
        unset($this->vacatingSemaphoreBids[$stack]);
        if ($bid !== null) {
            $this->retireBid($bid);
        }
    }

    private function retireBid(GuestSemaphoreMessage $bid): void
    {
        if ($bid->pendingOn === null && $bid->semaphore === null && $bid->queuedOn === null
            && !in_array($bid, $this->vacatingSemaphoreBids, true)) {
            $this->semaphores->forgetBid($bid);
        }
    }

    public function readSemaphoreRecords(): void
    {
        foreach ($this->semaphores->readGuestRecords() as $bid) {
            $this->retireBid($bid);
        }
    }

    /** Bind the record after exec.library InitSemaphore() finishes its guest stores. */
    private function bindInitialisedSemaphore(int $address, int $stack): void
    {
        $recovering = $this->memory->isRamRange($stack, 4)
            && $this->memory->readLong($stack) === $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::AFTER_RELEASE_INIT);
        $discarded = $recovering ? $this->semaphores->importResetRecord($address) : null;
        if ($discarded === null) {
            $this->semaphores->initialise($address, guestInitialised: true);
        } else {
            foreach ($discarded as $bid) {
                if ($bid instanceof GuestSemaphoreMessage) {
                    $this->retireBid($bid);
                }
            }
        }
    }

    /** @param array<string, int> $registers */
    private function awaitGuestSemaphore(array &$registers): void
    {
        $request = $this->semaphores->linkedRequestAt($registers['a7'] ?? 0);
        $wait = function () use (&$registers): int {
            $registers = $this->runSemaphoreCode($registers, GuestSemaphoreVectors::CALL_WAIT);

            return $registers['d0'] ?? 0;
        };
        if ($request === null) {
            $wait();
        } else {
            $this->exec->semaphores->awaitLinkedGuestRequest($request, $wait);
        }
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::OBTAIN_RESUME);
    }

    private function rememberGuestListRequest(int $address): void
    {
        $index = array_key_last($this->obtainingSemaphoreLists);
        if ($index === null) {
            throw new \LogicException('Semaphore list request without an active obtain');
        }
        $request = $this->semaphores->linkedRequestAt($address);
        if ($request !== null) {
            $this->semaphores->placeRequest($request[1], $address);
            $this->obtainingSemaphoreLists[$index]['pending'][] = $request;
        }
    }

    private function rememberGuestListHold(int $address): void
    {
        $index = array_key_last($this->obtainingSemaphoreLists);
        if ($index === null) {
            throw new \LogicException('Semaphore list hold without an active obtain');
        }
        $semaphore = $this->semaphores->resolve($address);
        $this->obtainingSemaphoreLists[$index]['locked'][] = [$semaphore, $semaphore->resetGeneration];
    }

    /** @param array<string, int> $registers */
    private function awaitGuestSemaphoreList(array &$registers): void
    {
        $obtain = array_pop($this->obtainingSemaphoreLists) ?? throw new \LogicException('Semaphore list wait without an active obtain');
        if ((($registers['ccr'] ?? 0) & 4) !== 0) {
            return;
        }
        $this->exec->semaphores->awaitLinkedGuestList($obtain['pending'], $obtain['locked'], function () use (&$registers): void {
            $registers = $this->runSemaphoreCode($registers, GuestSemaphoreVectors::OBTAIN_LIST_SCAN);
        });
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::OBTAIN_LIST_PERMIT);
    }

    /** @param array<string, int> $registers */
    private function recoverGuestSemaphoreRelease(array &$registers): void
    {
        $this->semaphores->recoverReleaseUnderflow($registers['a0'] ?? 0, function () use (&$registers): void {
            $registers = $this->runSemaphoreCode($registers, GuestSemaphoreVectors::CALL_RELEASE_ALERT);
        });
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::RELEASE_AFTER_ALERT);
    }

    /** @param array<string, int> $registers */
    private function handOffGuestSemaphoreRelease(array &$registers): void
    {
        $address = $registers['a2'] ?? 0;
        $semaphore = $this->semaphores->resolve($address);
        $stagedLinks = null;
        $selected = null;
        $first = $semaphore->waiters()[0] ?? null;
        if (($registers['d0'] ?? 0) !== 0 && $first !== null && $first->isLive()
            && $this->semaphores->requestAddress($address, $first) === ($registers['a1'] ?? 0)) {
            $this->semaphores->unlinkGuestWaiter($address, function () use (&$registers, &$stagedLinks, &$selected, $address, $semaphore, $first): void {
                $registers = $this->runSemaphoreCode($registers, GuestSemaphoreVectors::RELEASE_UNLINK_HEAD);
                $stagedLinks = [$registers['a0'] ?? 0, $registers['a1'] ?? 0];
                $registers['a1'] = $registers['d0'] ?? 0;
                $registers = $this->runSemaphoreCode($registers, GuestSemaphoreVectors::RELEASE_WAITER_FIELD);
                $selected = $this->classifyReleaseHead($registers, $address, $semaphore, $first);
            });
        }
        $this->exec->semaphores->handOffGuestRelease(
            $semaphore,
            function (array $handoff, array $following, bool $first) use (&$registers, &$stagedLinks): ?array {
                return $this->continueSemaphoreHandoff($registers, $handoff, $following, $first, $stagedLinks);
            },
            $selected,
        );
        $registers['pc'] = $this->memory->bridgeCodeAddress(GuestSemaphoreVectors::RELEASE_AFTER_HANDOFF);
    }

    /** @param array<string, int> $registers */
    private function classifyReleaseHead(
        array &$registers, int $address, SignalSemaphore $semaphore, SemaphoreWaiter $first,
    ): SemaphoreWaiter {
        $request = $registers['a1'] ?? 0;
        $linked = $this->semaphores->linkedRequestAt($request);
        $selected = $linked[1] ?? $first;
        $encoded = $registers['d0'] ?? 0;
        $shared = ($encoded & 1) !== 0;
        $recipient = $encoded & ~1;
        $unqueued = $linked === null && $request !== $this->semaphores->requestAddress($address, $first);
        if ($encoded === 0 && ($unqueued || $selected->bid instanceof GuestSemaphoreMessage)) {
            $registers = $this->runSemaphoreCode($registers, GuestSemaphoreVectors::RELEASE_BID_OWNER);
            $recipient = $registers['d0'] ?? 0;
        }
        if ($unqueued) {
            $request = $registers['a1'] ?? 0;
            $selected = $this->readUnqueuedReleaseRequest($request, $encoded, $shared ? null : $recipient) ?? $first;
            if ($selected !== $first) {
                $this->semaphores->stageReleaseRequest($semaphore, $selected, $request);
            }
        }
        if ($selected !== $first) {
            $discarded = $this->semaphores->redirectReleaseHead($address, $semaphore, $first, $request, $linked[0] ?? null, $selected);
            if ($discarded !== null) {
                $this->retireBid($discarded);
            }
        }
        $selected->setGuestShared($shared);
        $task = $this->tasks->mappedTask($recipient);
        if ($task !== null && $task->state !== TaskState::Removed) {
            $selected->setGuestRecipient($task);
        }

        return $selected;
    }

    private function readUnqueuedReleaseRequest(int $request, int $encoded, ?int $bidOwner): ?SemaphoreWaiter
    {
        if (($encoded & ~1) === 0) {
            $this->discoverBidReplyPort($request);
        }

        return $this->semaphores->readRawWaiter($request, $encoded, $bidOwner);
    }

    /**
     * @param array<string, int> $call
     * @param SemaphoreHandoff $handoff
     * @param list<SemaphoreWaiter> $following
     * @param array{int, int}|null $stagedLinks
     * @return SemaphoreHandoff|null
     */
    private function continueSemaphoreHandoff(array &$call, array $handoff, array $following, bool $first, ?array &$stagedLinks): ?array
    {
        ['queue' => $queue, 'destination' => $destination, 'waiter' => $waiter] = $handoff;
        $cursor = $this->notifySemaphoreWaiter($call, $queue, $destination, $waiter, $first, $stagedLinks);
        $stagedLinks = null;
        if (!$waiter->shared && $waiter->bid === null) {
            return null;
        }
        if ($cursor !== null && !$waiter->shared) {
            $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_OWNER);
        }
        if ($cursor !== null && ($call['a3'] ?? 0) !== 0) {
            $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_CURSOR);
        }
        $next = $call['a3'] ?? 0;
        foreach ($this->semaphoreHandoffSuffix($call, $queue, $following, $cursor, $next, $waiter->shared) as [$queue, $candidate, $owner]) {
            $unqueued = $candidate->queuedOn === null;
            if ($owner !== null && $owner !== ($call['d1'] ?? 0)) {
                continue;
            }
            if ($cursor !== null && $waiter->shared) {
                $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_DESTINATION);
            }
            if ($cursor !== null) {
                $destination = $this->semaphores->resolve($call['a2'] ?? 0);
            }
            if ($waiter->shared || $owner !== null || $candidate->recipient() === $destination->owner) {
                $address = $this->semaphores->addressOf($queue);
                $request = $unqueued ? ($call['a1'] ?? 0) : $this->semaphores->requestAddress($address, $candidate);
                if ($request !== 0 && $candidate->isLive()) {
                    $call['a1'] = $request;
                    $this->semaphores->unlinkGuestWaiter($address, function () use (&$call): void {
                        $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_UNLINK_WAITER);
                    });
                    $stagedLinks = [$call['a0'] ?? 0, $call['a3'] ?? 0];
                }
                if ($unqueued) {
                    $this->semaphores->stageReleaseRequest($queue, $candidate, $request);
                }

                return ['queue' => $queue, 'destination' => $destination, 'waiter' => $candidate];
            }
        }

        return null;
    }

    /**
     * @param array<string, int> $call
     * @param list<SemaphoreWaiter> $following
     * @return iterable<array{SignalSemaphore, SemaphoreWaiter, int|null}> Guest exclusive candidates include the owner address.
     */
    private function semaphoreHandoffSuffix(
        array &$call, SignalSemaphore $semaphore, array $following, ?int $originalCursor, int $cursor, bool $shared,
    ): iterable {
        if ($originalCursor === null || $cursor === $originalCursor) {
            // Unrepresented PHP waiters retain their place ahead of an unchanged guest cursor.
            $address = $this->semaphores->addressOf($semaphore);
            foreach ($following as $waiter) {
                if ($originalCursor !== null && $this->semaphores->requestAddress($address, $waiter) !== 0) {
                    break;
                }
                if ($waiter->queuedOn === $semaphore && $waiter->shared === $shared) {
                    yield [$semaphore, $waiter, null];
                }
            }
        }
        if ($originalCursor === null) {
            return;
        }

        while ($cursor !== 0 && ($successor = $call['d0'] ?? 0) !== 0) {
            $call['a1'] = $cursor;
            $call['a3'] = $successor;
            $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_WAITER_FIELD);
            $encoded = $call['d0'] ?? 0;
            if ((($encoded & 1) !== 0) === $shared) {
                if (!$shared && $encoded === 0) {
                    $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_BID_OWNER);
                }
                $address = $call['a1'] ?? 0;
                $linked = $this->semaphores->linkedRequestAt($address);
                $owner = $shared ? null : ($call['d0'] ?? 0);
                if ($linked !== null) {
                    yield [$linked[0], $linked[1], $owner];
                } elseif ($owner === null || $owner === ($call['d1'] ?? 0)) {
                    $candidate = $this->readUnqueuedReleaseRequest($address, $encoded, $owner);
                    if ($candidate !== null) {
                        yield [$semaphore, $candidate, $owner];
                    }
                }
            }
            $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_CURSOR);
            $cursor = $call['a3'] ?? 0;
        }
    }

    /**
     * @param array<string, int> $call
     * @param array{int, int}|null $stagedLinks
     * @return int|null The successor before the guest callback, or null for a PHP delivery.
     */
    private function notifySemaphoreWaiter(
        array &$call, SignalSemaphore $queue, SignalSemaphore $destination, SemaphoreWaiter $waiter, bool $first, ?array $stagedLinks,
    ): ?int
    {
        $address = $this->semaphores->addressOf($queue);
        $destinationAddress = $this->semaphores->addressOf($destination);
        $bid = $waiter->bid;
        $recipient = $waiter->recipient();
        $target = 0;
        if ($bid instanceof GuestSemaphoreMessage && $this->ports->message($bid->guestAddress()) === $bid) {
            $target = $bid->guestAddress();
        } elseif ($bid === null && $waiter->grantedLock !== null && $waiter->isLive()) {
            $target = $this->tasks->addressOf($recipient);
        }
        if ($target === 0) {
            if ($bid instanceof GuestSemaphoreMessage && $bid->semaphore === $destination) {
                $bid->grantTo($destination);
            }
            $this->semaphores->refreshRecord($address, $queue);
            if ($queue !== $destination) {
                $this->semaphores->refreshRecord($destinationAddress, $destination);
            }
            $this->exec->semaphores->notifyWaiter($waiter);

            return null;
        }

        $revision = $bid?->queueRevision;
        $state = $bid?->state;
        $complete = false;
        $published = false;
        try {
            // The grant is already made in PHP. Read the projected links before
            // the next guest callback refreshes the queue.
            [$previous, $next] = $stagedLinks ?? $this->semaphores->requestNeighbours($address, $waiter);
            $call['a0'] = $previous;
            $call['a1'] = $target;
            $call['a2'] = $destinationAddress;
            if ($waiter->shared || $bid !== null || !$first) {
                $call['a3'] = $next;
            }
            if (!$first && !$waiter->shared) {
                $call['d1'] = $this->tasks->addressOf($recipient);
            }
            $call['d0'] = $bid === null ? Semaphores::SIGF_SINGLE : 0;
            if ($waiter->grantedLock !== null) {
                $call = $this->semaphores->publishGuestGrant(
                    $destinationAddress,
                    $destination,
                    fn(): array => $this->writeSemaphoreGrant($call, $waiter, $first),
                );
                $published = true;
            }
            if ($published) {
                if ($bid === null) {
                    $call['d0'] = Semaphores::SIGF_SINGLE;
                    $call['ccr'] = ($call['ccr'] ?? 0) & 0x10;
                }
            } else {
                $countFlags = $this->incrementedWordFlags($destination->nestCount);
                $call['ccr'] = match (true) {
                    $bid === null => $countFlags & 0x10,
                    $waiter->shared => ($countFlags & 0x10) | 4,
                    default => $countFlags,
                };
            }
            $offset = $bid === null ? GuestSemaphoreVectors::CALL_RELEASE_SIGNAL : GuestSemaphoreVectors::CALL_RELEASE_REPLY;
            $call = $this->runSemaphoreCode($call, $offset);
            $complete = true;

            return $next;
        } finally {
            if (!$complete && ($bid !== null
                ? $bid->queueRevision === $revision && $bid->state === $state
                : $waiter->isLive() && $recipient->state === TaskState::Waiting
                    && ($recipient->sigWait & Semaphores::SIGF_SINGLE) !== 0)) {
                if ($bid instanceof GuestSemaphoreMessage && $this->ports->message($bid->guestAddress()) === $bid) {
                    if (!$published && $bid->semaphore === $destination) {
                        $bid->grantTo($destination);
                    }
                    $this->ports->refreshReplyPort($bid);
                }
                $this->exec->semaphores->notifyWaiter($waiter);
            }
        }
    }

    /**
     * @param array<string, int> $call
     * @return array<string, int>
     */
    private function writeSemaphoreGrant(array $call, SemaphoreWaiter $waiter, bool $first): array
    {
        $bid = $waiter->bid instanceof GuestSemaphoreMessage;
        if ($first && !$waiter->shared) {
            $call = $this->runSemaphoreCode($call, $bid
                ? GuestSemaphoreVectors::RELEASE_BID_TASK_OWNER
                : GuestSemaphoreVectors::RELEASE_TASK_OWNER);
        }
        if ($bid && !$waiter->shared) {
            if (!$first) {
                $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_NEST_INCREMENT);
            }
            $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_EXCLUSIVE_BID_RESULT);
        }
        $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_NEST_INCREMENT);
        if ($bid && $waiter->shared) {
            $call = $this->runSemaphoreCode($call, GuestSemaphoreVectors::RELEASE_SHARED_BID_RESULT);
        }

        return $call;
    }

    /**
     * @param array<string, int> $registers
     * @return array<string, int>
     */
    private function runSemaphoreCode(array $registers, int $offset): array
    {
        $registers['pc'] = $this->memory->bridgeCodeAddress($offset);

        return ($this->runSubroutine)($this, null, $registers);
    }

    private function assertOwnStorage(int $address, int $length): int
    {
        return $this->ownedStorage($address, $length)
            ?? throw new \DomainException('Guest record lies outside the task\'s storage');
    }

    private function ownedStorage(int $address, int $length): ?int
    {
        $block = $this->memory->blockContaining($address, $length);
        if ($block === null
            || ($this->allocations->accessibleSize($this->task, $block) === 0
                && !in_array($block, $this->segmentsAndStack, true)
                && !$this->pools->contains($address, $length))
        ) {
            return null;
        }

        return $block;
    }
}
