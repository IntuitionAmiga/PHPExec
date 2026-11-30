<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# Porting ledger: exec V40 (3.1) to PHP 8.5

Status is `todo`, `done` with the PHP symbol, or `out` with the reason.

**Exclusion rule:** a function is out if its only observable effect is 68k/hardware state or byte-level
memory layout, if PHP already does its job (memory), or if it is unfinished in exec 3.1. Internal scheduler
entry points are folded into the scheduler.

Tasks are PHP Fibers, preempted at preemption points: every exec call that waits or reschedules, and the top
of every loop and function body in code loaded through `PreemptiveLoader`. There, a task gives way to a
higher-priority ready task, or to the next ready task of its own priority once its quantum (80 ms by default)
is used up.

## Lists
| Function | Status |
|---|---|
| Insert, AddHead, AddTail, Remove, RemHead, RemTail, Enqueue, FindName | done: `NodeList::{insert,addHead,addTail,remove,remHead,remTail,enqueue,findName}` |

`Remove(node)` takes the list as well (`$list->remove($node)`), because nodes don't hold link fields. Exec doesn't check
membership and would corrupt memory; here, removing a node that isn't on the list, or adding one that already is, throws
`LogicException`. Being on two different lists at once is not detected; nothing needs that yet.
`Enqueue` rejects priorities outside the signed-byte range -128..127 with `RangeException`, rather than wrapping like `CMP.B`.

## Memory
| Function | Status |
|---|---|
| Allocate, Deallocate, AllocMem, AllocAbs, FreeMem, AvailMem, TypeOfMem, AddMemList | out: PHP manages memory |
| AllocEntry, FreeEntry, AllocVec, FreeVec | out: PHP manages memory |
| CreatePool, DeletePool, AllocPooled, FreePooled | out: PHP manages memory |
| AddMemHandler, RemMemHandler | out: there is no allocator to run low |
| CopyMem, CopyMemQuick | out: no byte memory |

Exec's objects are PHP objects in host memory. Object references play the part of pointers, and PHP frees an
object once nothing refers to it. Tasks share objects through exec's public lists (ports, semaphores,
libraries, devices and resources), which also keep them alive. An allocator over a simulated address space
would only hand out addresses with nothing behind them, so none is ported, and a task has no tc_MemEntry list.

## Tasks, signals, scheduling
| Function | Status |
|---|---|
| AddTask, RemTask, FindTask, SetTaskPri | done: `Exec::{addTask,remTask,findTask,setTaskPri}` |
| SetSignal, SetExcept, Wait, Signal, AllocSignal, FreeSignal | done: `Exec::{setSignal,setExcept,wait,signal,allocSignal,freeSignal}` (bit logic on `Task`) |
| Forbid, Permit | done: `Exec::{forbid,permit}` |
| Disable, Enable | out: nothing is interrupted asynchronously; Forbid() is what holds off preemption |
| Schedule, Reschedule, Switch, Dispatch, Exception, ExitIntr | out: internal, folded into scheduler |
| AllocTrap, FreeTrap | out: 68k TRAP vectors |
| StackSwap | out: CPU stack |
| ChildFree, ChildOrphan, ChildStatus, ChildWait | out: unfinished in exec 3.1 (ChildWait does nothing, and only extended tasks have children, which exec's public API never creates) |

Scheduler notes:
- `Exec::run()` dispatches ready tasks until none is ready, then returns. That is exec's idle loop, and code outside
  any task (a test, a caller) can then `signal()` and `run()` again.
- A switch happens at a preemption point. Every rescheduling call gives the CPU to a ready task that outranks
  the running one, or to the next ready task of the same priority once the running one's quantum is used up;
  the preempted task goes behind its equals. The rescheduling calls are AddTask, RemTask, SetTaskPri, Cause,
  Signal and everything that signals a task (PutMsg and ReplyMsg to a signalling port, semaphore releases,
  Procure, Vacate), the last Permit (including the one that ends each library and device call made under
  Forbid), and `Exec::checkpoint()`. Waiting and ending switch too. Each dispatch starts a fresh quantum, and under Forbid
  nothing switches until the last Permit, which then catches up.
- `AddTask` takes a `Closure(): void` body instead of initialPC/finalPC. Returning from it ends the task.
- Each task keeps its own Forbid nesting on its fiber's stack: a Wait() breaks a Forbid and it is restored on
  resume (exec saves and restores TDNestCnt per task). A task that ends while forbidding does not leak the Forbid.
- `Permit()` without `Forbid()`, `allocSignal(n)` with n outside -1..31, and Wait, AllocSignal, FreeSignal,
  SetSignal or SetExcept called outside a task throw, where exec would corrupt state. Signal may be called
  from anywhere.
- Exceptions: `Task::$exceptCode` is tc_ExceptCode. Pending exceptions run when the task regains the CPU, or at
  once for a self-signal or SetExcept. tc_ExceptData is not ported: the closure captures what it needs.
- Removing a task before its code ends (RemTask, or shutdown) makes PHP unwind its fiber: its `finally` blocks
  run at once, as that task, with its own Forbid nesting. They can't Wait(): that throws. Exec has no
  unwinding; this is the PHP-side contract. A task whose own code throws unwinds normally, still running.
  Task code that keeps its own fiber (`Fiber::getCurrent()`) in a local variable still unwinds at once, through
  the cycle collector. If anything else holds it, the fiber can't be unwound: the removal throws, and the
  cleanup runs only when the fiber is let go, as nobody in particular, leaving the running task's Forbid alone.
- A task that throws ends (Removed) and the exception leaves `run()`. Exec stays usable afterwards.
- `run()` from inside a task or a soft interrupt handler, and `addTask()` of a task already in the system, throw.
  A removed task may be re-added.
- A task belongs to the Exec it was last added to. Passing it to another Exec's `remTask`, `setTaskPri` or
  `signal` throws before anything changes, and so does putting a message on a port that signals it.
- Task code that suspends its own fiber (`Fiber::suspend()`, as some async libraries do) ends the task: it is
  removed and `run()` throws. Only Exec may suspend a task.
- `SetSignal` raising an exception bit runs the handler, like Signal/SetExcept. Under Forbid, which soft
  interrupt handlers run under too, the handler runs at the last Permit instead, as exec runs it only when the
  task is next dispatched.
- Signal masks are 32 bits wide, as in exec: higher bits given to Signal, SetSignal or SetExcept, or returned by
  an exception handler, are dropped.
- `addTask` gives the task fresh signal state (nothing received, waited for or exception-enabled; only the
  system signals allocated). `allocSignal` also clears the bit from the exception and wait masks.
- A Forbid taken outside any task doesn't reach the tasks `run()` dispatches; it is restored when `run()` returns.
- `setTaskPri` of a task that isn't in the system throws. `remTask(other)` reschedules once the removed task's
  cleanup has run, in case that cleanup made a higher-priority task ready. It does so even if that cleanup throws.
- During its own removal a task may still call `remTask()` on itself (it does nothing), but `wait()` throws:
  a removed task can't sleep. That covers WaitPort, WaitIO and blocking obtains too. An exception it raises
  for itself there still runs its handler. Its cleanup can find the task removing it by name (and, if that is
  itself a cleanup, the ones before it), but can't remove them: that throws.
- A task running a second Exec isn't switched out from inside it: a switch only suspends the task's own fiber,
  so it waits for the task's next scheduling point back in its own code. A task of the inner Exec can't wait
  as the outer task, or remove it with `remTask()`: that throws. An exception it raises in the outer task (by
  Signal, or SetSignal as that task) waits the same way, so the handler runs as the outer task. That holds for
  a removed task's cleanup that runs a second Exec too.
- `Signal()` is a scheduling point even when it wakes nobody (a self-signal included), so it ends an expired
  quantum. An exception handler that posts and re-enables its own signal is called again.
- `shutdown()` removes every task even when a cleanup throws, and rethrows the first failure at the end.
- An `Exec` that is destroyed tries to remove the tasks still in it. If PHP collects an Exec in a reference
  cycle, fibers may unwind with no task running; semaphore cleanup copes with that by releasing as the
  waiting task. A cleanup that throws there becomes an `E_USER_WARNING`, since an exception would surface at
  whatever statement happened to start the collector.

Teardown: exec's behaviour never depends on PHP destructors. Call `Exec::shutdown()` (or let the tasks
finish) before dropping an Exec: it removes every remaining task at once, ready ones first, each unwinding as
itself, including any task a cleanup adds meanwhile. `__destruct` runs it too, but only on a best-effort
basis: an Exec's subsystems refer back to it, so it is always in a reference cycle, and PHP frees it through
the cycle collector at a time and in an order of its choosing. The tests call `shutdown()` in `tearDown` for
the same reason.

Preemption notes:
- Exec switches tasks on the way out of any interrupt that readies a higher-priority task, and its VBlank
  interrupt ends a quantum, so a task can lose the CPU at any instruction. PHP refuses to switch fibers from a signal
  handler or a tick function ("Cannot switch fibers in current execution context"), so preemption happens at
  preemption points instead, the way green-thread runtimes do it. A preemption point reached from such a place
  does nothing, so the switch waits for the next one; a Wait() or RemTask() of the caller there throws that
  `FiberError`, and the task carries on running. A `run()` there throws it too, leaving the task ready.
- `PreemptiveLoader::register(['App\\Tasks\\'])` loads the classes in those namespaces through `Instrumenter`,
  which inserts `Exec::checkpoint()` first in every function, method and closure body and every `for`, `foreach`,
  `while` and `do` body, one holding only comments included. The source is patched in place, so line numbers don't
  move, and `__DIR__`/`__FILE__` keep naming the original file. Instrumented copies are cached, keyed by the
  file's path and content, the instrumenter and the php-parser version; once a file's new copy is loaded it
  replaces the old ones, unless another loader is busy in the cache then. Loaders hold a shared lock on the
  cache's `.lock` file from finding a copy until it is loaded, and pruning skips while any do, so one process
  never deletes a copy another is about to load. Copies are written to a temporary file created owner-only, under
  a random name, whatever the umask, then renamed into place.
  The cache holds executable PHP, so it must not be writable by anyone else: the default is a directory in the
  system temp directory named after the user id (`phpexec-preemptive-<uid>`), created with mode 0700. A directory
  that is a symbolic link, and a directory or cached file that belongs to someone else or that others can write
  to, is refused. The directory is used by its real path and checked again before each load. Its parents must
  belong to the user or root, and must not be writable by everyone unless they are sticky, as the system temp
  directory is; group write is allowed, for systems that give each user a private group. Exec's own namespace
  (`PHPExec\`) and anything under `PhpParser\` can't be registered: the loader and the scheduler depend on them.
  Each namespace given to the loader is matched whole, with or without its trailing `\`. Register the loader after
  Composer's autoloader; registering it earlier throws instead of silently loading code without preemption points.
- Instrumenting refuses files with any text outside PHP tags: HTML, a `#!` line, or blank lines after `?>`. It
  also refuses an unbraced `do` body ended by `?>`, which has no room for a block. Expression-bodied property
  hooks are left alone, like arrow functions. A body that starts with `<?=` gets its preemption point before the
  `?>` that leaves PHP, so it stays code. A relative include inside an instrumented file resolves against the
  cache directory; build such paths from `__DIR__`, which still names the original directory.
- Instrumented code can also run where nobody called it: a property hook when a list reads a node's `name` or
  `priority`, a destructor whenever PHP frees an object. Exec's own multi-step updates are atomic, as exec makes
  them with Disable(): the task lists and task state in Exec; NodeList's `enqueue` and `findName`, the two
  operations that read those properties; putting a message on a port and taking it off; Cause(); and queueing,
  withdrawing and handing over semaphores. No task is switched inside one: a preemption point there does nothing,
  a switch asked for there waits for the next scheduling point, and Wait() or RemTask() of the caller, or a
  `run()`, throws.
  Library and device open, close and expunge already run under Forbid.
- The loader finds classes through Composer's autoloader; a class loaded any other way is not instrumented.
- Not preemptible: code that wasn't instrumented (PHP's own functions, vendor packages, closures written in other
  files), arrow function bodies and loops made with `goto`. A task is preempted at its next preemption point
  after such code.
- The clock is injectable (`Clock`; `HrtimeClock` by default, which needs a 64-bit PHP). Tests use a fake clock so
  every switch is exact.

## Messages and ports
| Function | Status |
|---|---|
| AddPort, RemPort, PutMsg, GetMsg, ReplyMsg, WaitPort, FindPort | done: `Ports::{addPort,remPort,putMsg,getMsg,replyMsg,waitPort,findPort}` |
| CreateMsgPort, DeleteMsgPort | done: `Ports::{createMsgPort,deleteMsgPort}` |

Ports notes:
- `$exec->ports` is the subsystem. `Message` is extendable, so payloads are subclasses; `MessageState` is the
  message's ln_Type (unused / queued / replied / free).
- A message on one port can't be put on another, or replied, until it has been taken off: that throws, with or
  without a reply port. Exec would corrupt both lists.
- `MsgPort::$softInt` holds the SoftInt target, which exec keeps in mp_SigTask. The undocumented "call
  mp_SigTask as a function" action (PA flags value 3) is not ported.
- `AddPort` does not reset the port's message list as exec does; a PHP port is always initialised.
- `DeleteMsgPort` throws if the port isn't the caller's, still has messages, or is still public. Exec just
  frees it. A deleted port forgets its task, so deleting it again throws instead of freeing a bit another port
  may own. For the same reason a port CreateMsgPort made in an earlier run of the task (removed and added
  again since) isn't the caller's.

## Semaphores
| Function | Status |
|---|---|
| InitSemaphore | done: `new SignalSemaphore()` |
| ObtainSemaphore, ReleaseSemaphore, AttemptSemaphore | done: `Semaphores::{obtainSemaphore,releaseSemaphore,attemptSemaphore}` |
| ObtainSemaphoreShared, AttemptSemaphoreShared | done: `Semaphores::{obtainSemaphoreShared,attemptSemaphoreShared}` |
| ObtainSemaphoreList, ReleaseSemaphoreList | done: `Semaphores::{obtainSemaphoreList,releaseSemaphoreList}` |
| AddSemaphore, RemSemaphore, FindSemaphore | done: `Semaphores::{addSemaphore,remSemaphore,findSemaphore}` |
| Procure, Vacate | done: `Semaphores::{procure,vacate}` with `SemaphoreMessage` (V39+ semantics) |

Semaphore notes (`$exec->semaphores`):
- Exclusive: granted if free or already the caller's (it nests); otherwise FIFO wait.
- Shared: granted if free, held shared, or held exclusively by the caller, even with exclusive waiters
  queued (exec doesn't prevent writer starvation). Otherwise the caller waits.
- Last release: an exclusive head waiter gets the lock alone; a shared head wakes every shared waiter in the
  queue, skipping exclusive ones. The wake-ups are signalled under Forbid, as in exec.
- Blocked tasks sleep on SIGF_SINGLE until their own request is granted, so a stray SIGF_SINGLE can't wake them early.
  A task's exception handler may obtain semaphores while the task is blocked in an obtain; a grant that arrives
  before or while the handler runs isn't lost (in exec the handler's own obtain would clear or take the signal).
  If the blocked obtain is granted the very semaphore the handler is waiting for, the handler's obtain nests on
  it instead of waiting behind its own task for good.
- A semaphore belongs to the Exec whose tasks use it first. Another Exec's obtain, attempt, release, procure or
  vacate of it throws before anything changes, as does a Procure bid whose reply port signals a task of another
  Exec: their tasks couldn't be woken.
- Releasing more than obtained, or releasing another task's exclusive lock, throws (exec alerts or corrupts).
- A shared holder asking for the exclusive lock deadlocks, as in exec; shared holders aren't tracked.
- `addSemaphore` does not reinitialise the semaphore as exec does; a PHP semaphore is initialised when it is
  constructed.
- A task removed while blocked in Obtain/ObtainShared/ObtainSemaphoreList gives up its queued places and
  releases whatever that call had already locked; the call never returned, so its caller can't. Exec would hand
  the lock to the dead task.
- A release grants every waiter it hands the lock to before notifying any of them, so one failing reply (a
  Procure bid whose reply port's soft interrupt throws) can't strand the others; the first failure is
  rethrown after all are notified.
- A release first withdraws the queued Procure bids of tasks that have been removed (each is replied with no
  semaphore), so the lock never goes to a task that can't release it. Each request belongs to one run of its task, so a
  task that is removed and added again doesn't inherit its earlier run's bids.
- A release is checked before anything changes, so a refused release leaves the queue as it was. `vacate` clears
  a granted bid once its release is known to be allowed, before the next holder is notified.
- If a blocking ObtainSemaphoreList unwinds, every lock it holds is released even if one release fails; the first failure
  is rethrown afterwards.
- `procure` of a bid still on a port, or one already queued on or holding a semaphore, throws before taking
  the lock. `vacate` of a bid that is neither queued on nor holding this semaphore throws, instead of releasing
  one of the caller's other holds.
- A blocking obtain clears SIGF_SINGLE without running exception code. A pending task exception fires when the
  task next runs; if it throws there, the cleanup releases anything the call was granted.
- `SemaphoreMessage::$shared` replaces V39's SM_SHARED marker in ln_Name. The ObtainSemaphoreList link-field
  restriction (a listed semaphore can't also be public) is layout-only and not enforced.

## Libraries, devices, resources, residents
| Function | Status |
|---|---|
| AddLibrary, RemLibrary, OpenLibrary, OldOpenLibrary, CloseLibrary | done: `Libraries::{addLibrary,remLibrary,openLibrary,oldOpenLibrary,closeLibrary}` |
| SetFunction | out: PHP methods can't be replaced at run time; the idiomatic equivalent is a decorator subclass added in the original's place |
| MakeLibrary, MakeFunctions, InitStruct, SumLibrary | out: jump table / struct layout |
| AddDevice, RemDevice, OpenDevice, CloseDevice | done: `Devices::{addDevice,remDevice,openDevice,closeDevice}` |
| DoIO, SendIO, CheckIO, WaitIO, AbortIO | done: `Devices::{doIO,sendIO,checkIO,waitIO,abortIO}` |
| CreateIORequest | done: `Devices::createIORequest` |
| DeleteIORequest | out: nothing to free; PHP collects the object |
| AddResource, RemResource, OpenResource | done: `Resources::{addResource,remResource,openResource}` |

Library/device notes (`$exec->libraries`, `$exec->devices`, `$exec->resources`):
- `Library` is the struct Library with its LIB_OPEN/CLOSE/EXPUNGE entry points as overridable methods. The
  defaults follow exec's protocol: an open count, and expunge delayed while open (LIBF_DELEXP, cleared by a new open).
  Closing more often than opened throws.
- `Device extends Library` adds DEV_OPEN/CLOSE per request (`openUnit`/`closeUnit`) and abstract `beginIO`/`abortIO`.
  A device that needs exec (to reply requests) takes the `Exec` in its own constructor.
- OpenDevice presets IOERR_OPENFAIL and zeroes io_Unit before asking the device; on error the request is left without a device.
  Opening a request that is already open throws (exec would leak the old open); CloseDevice it first.
- A request is complete when QUICK is still set, it was replied, or it was never started. WaitIO takes it off the
  reply port and throws if it would wait without one (exec hangs).
- Deviation: SendIO/DoIO mark the request in progress before calling the device (exec leaves that to each
  device), so CheckIO can't mistake a reused, already-replied request for a finished one. Starting IO on a request
  still on a port, or with no open device, throws.
- CreateIORequest marks the new request replied, as exec does, so CheckIO/WaitIO treat an unused request as
  finished. Its optional class argument stands in for exec's size argument: a device-specific `IORequest`
  subclass, whose constructor must take the reply port as `replyPort`. Opening an unknown device leaves the request
  with no device.
- Library and device open/close/expunge hooks, and the list update after them, run under Forbid, so no task
  can open a library that is on its way out.
- If a device's `beginIO` throws, the request counts as finished (Free), so CheckIO/WaitIO don't hang on it.
  If its `openUnit` throws, the request is left without a device, with whatever error the hook left. A task already
  waiting in WaitIO for a request whose `beginIO` throws is woken. CloseDevice detaches the request before any
  task it wakes can run. RemLibrary/RemDevice returns false for something that was never added, and also for
  one still open, whose expunge waits for its last close.
- Loading libraries and devices from disk belongs to ramlib/DOS, not exec. Resources are any named node.

| Function | Status |
|---|---|
| FindResident, InitResident, InitCode | done: `Residents::{findResident,initResident,initCode}` with `Resident` |

Resident notes (`$exec->residents`): `addResident()` stands in for exec's boot-time ROM/KickTag scan. `RTF_AUTOINIT`
throws (it builds jump tables, which is layout), and InitResident's segList isn't ported (no loading from disk).

| Function | Status |
|---|---|
| TaggedOpenLibrary | out: private, internal table index |

## Misc
| Function | Status |
|---|---|
| RawDoFmt | done: `RawDoFmt::format` |

RawDoFmt notes: returns the string instead of calling a PutChProc per character, and doesn't return V36's "next
data" pointer: callers slice their own array. Specs are `%[-][0][width][.limit][l]type`. A limit truncates the
converted text of any type, numbers included; a `.` with no digits after it, or a limit of 0, means no limit.
d/u/x/c read 16-bit words unless `l` is given; D/U/X are accepted too. Hex is upper case. Zero padding goes
between the sign and the digits of `%d`/`%D`, and with `-` the zeros go on the right, as exec pads with the
same character on either side. Any other type character prints itself and uses no data, and a spec cut off
by the end of the format prints nothing, padding included. A width above 65535 counts as 65535, as exec keeps
it in 16 bits; a bigger one would only exhaust PHP's memory. Missing data, or the wrong kind of data, throws (exec reads garbage).

| Function | Status |
|---|---|
| Cause | done: `Interrupts::cause` (`$exec->interrupts`) |

Soft interrupt notes: five bands (-32, -16, 0, 16, 32), highest first and FIFO within a band, as in exec. Soft
interrupts outrank every task, so `Cause()` from a task runs the queue before the task continues. A `Cause()`
during a handler only queues; causing a pending interrupt again doesn't queue it twice. Priorities outside
-32..47 throw. Handlers run under Forbid, so a task they make ready runs only after the queue is empty, and it
finds the dispatcher idle, so its own `Cause()` runs at once. If a handler throws, the exception leaves
`cause()`; interrupts still queued run at the next `Cause()`, including a repeat Cause of
one that is already pending. A handler can't `Wait()` (nor WaitPort, WaitIO or a blocking obtain), nor
`remTask()` the task it interrupted, nor `run()` any Exec: that throws, as waiting in interrupt code is not
allowed in exec either. A `Cause()` on one Exec from a task of another forbids that task's Exec too while the
handlers run, so they keep the same rules there.

| Function | Status |
|---|---|
| Alert | out: as a call; internal alerts become exceptions |
| Supervisor, SetSR, GetCC, SuperState, UserState | out: 68k CPU state |
| SetIntVector, AddIntServer, RemIntServer, ObtainQuickVector | out: hardware interrupts |
| CacheClearU, CacheClearE, CacheControl, CachePreDMA, CachePostDMA | out: CPU caches |
| RawIOInit, RawMayGetChar, RawPutChar, Debug | out: serial hardware / ROM debugger |
| ColdReboot, SumKickData, ReadGayle, ExecReserved04 to 08 | out: hardware / reserved |
