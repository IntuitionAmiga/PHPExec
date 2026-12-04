<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# Porting ledger: exec V40 (3.1) to PHP 8.5

The subsystem tables describe the native PHP API. Their `out` entries identify functions whose
semantics belong in the 68k ABI, or which have no separate native entry point. The binary ABI
targets all V40 vectors, including their observable hardware and structure semantics.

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
libraries, devices and resources), which also keep them alive. Native PHP tasks have no `tc_MemEntry` list.
The 68k compatibility layer provides its own guest RAM allocator.

## 68000 binary ABI

The guest sees big-endian, 32-bit addresses with unaligned word and long accesses. Library vectors
are at negative offsets from the base stored at `$4`. Guest tasks share the interpreter's opcode
table and keep their own task registers and stacks. VBR belongs to the shared CPU and stays active
across task switches. Interrupts, CPU exceptions, quick-vector allocation and SAD use its live value.
Quick-vector addresses wrap at the 32-bit boundary, as they do on interrupt entry.
ColdCapture sees the previous VBR. Restart clears it before running cold-start residents.

The bridge calls into the same Exec instance that schedules native tasks. PHPExec enables
68PHPhousand's JIT by default in its bounded execution loop. For revisions with a delegated
instruction cache, the bridge attaches it to the mapped RAM and ROM spans and splits the
ranges around Exec stubs and interrupt registers. The cache rechecks writable code. The earlier
JIT uses code page versions. Writes to interrupt registers return to the runner before the next
guest instruction so pending interrupts can be delivered. Restart attaches a fresh cache to the
new memory. The bridge dispatches every V40 slot from −6 to −822.
The table below records the current behaviour and remaining compatibility work.
The per-vector sign-off checklist is in [V40-AUDIT.md](V40-AUDIT.md).

`Remove` reads the node links and updates both neighbours through guest instructions.
A guest fault handler can repair the node or neighbour pointer and resume with any
earlier write still visible. The bridge updates any associated PHP queue after the
guest writes finish.

`RemHead` and `RemTail` read the endpoint and its outward link through guest instructions.
A guest fault handler can repair either pointer before retrying. A zero outward link
terminates the list and returns zero with the endpoint in A1.
The unlink writes run as guest instructions. A guest handler can repair a faulting
write and resume with the earlier update still in RAM. The owning port removes a
tracked message from its PHP queue once the guest writes finish.
The bridge remembers the removed node by its guest return slot, so a fault handler
can change D0 without redirecting the PHP dequeue.

`FindName` resumes at a guest instruction when it revisits a node, so a guest
handler can repair the live list and let the scan finish.

The default guest CPU profile reports zero from `CacheControl`. When live
attention flags advertise cache support, the vector uses Supervisor to read
and update instruction-cache controls and report the previous flags. The
coherent memory backend retains data-cache control flags as Exec state.
The vector saves D2–D4 and A5 on the guest stack and reads the attention word
through a guest instruction. A fault handler can repair A6 and edit the
saved values before the read resumes. A handler can also repair the user
stack before retrying the register save or restore.

`CopyMem` and `CopyMemQuick` execute their guest stack operations when the
copy frame can fault or overlaps either buffer. `CopyMemQuick` saves its
counter even when there are no complete longwords to copy. The bulk path
writes the same counter and saved register values into the guest stack.

`StackSwap` reads the task from the live ExecBase and exchanges the bounds
and return address through guest instructions. A fault handler can repair the
descriptor while Exec interrupts are disabled. The return slot is installed
on the new stack before Exec restores interrupt delivery.

`AllocSignal` and `FreeSignal` read ThisTask from the live ExecBase and
change its masks through guest instructions. A fault handler can repair the
ExecBase or task record pointer before the operation resumes.

`AllocTrap` and `FreeTrap` read ThisTask from the live ExecBase, then
select the trap word from the task or its extension. These reads and the
final write run as guest instructions. The read helper's return address
is on the guest stack during recovery.

`SetSignal` and `SetExcept` read ThisTask through A6, save the previous
mask on the guest stack and update the live task through guest instructions.
They publish pending exceptions before restoring interrupt delivery.
The shared signal return reloads the previous mask through a guest instruction
and uses the live ExecBase for the tail call to `Reschedule`.
`Signal` also saves the old mask and posts the new bits through guest
instructions. When a matching signal wakes a task, guest instructions unlink
it from the wait list before the shared scheduler marks it ready.
Guest Enqueue then links it into the ready list. The scheduler leaves that
insertion to the guest and records the completed links before signal delivery
sets the scheduling attention bit and compares the live ready-list head.

`Wait` reads ThisTask through A6 and writes the wait mask before masking
interrupt delivery. When the task already has a requested signal, guest
instructions consume the matching bits and restore interrupt delivery.
When the task must sleep, guest instructions publish its waiting state and
link it at the tail of the wait list before the shared scheduler parks it.
A fault handler can inspect the completed writes and repair the failing link.
Guest instructions save, clear and restore the interrupt nesting byte through
A6 and adjust the task nesting byte around the blocking path. After a sleep,
the guest restores the byte returned by Switch before reading the wait and
received masks. The task sleeps again if there is no match. A nested Wait in
a task exception restores the enclosing wait mask when it returns.
Blocking Wait calls Supervisor through A6 with the corresponding Switch entry
in A5. A caller in supervisor mode keeps its current stack. The call runs in
guest code so vector fetches can fault and resume. With no saved supervisor
stack, the handoff uses the reserved stack instead of allocating guest RAM.
Native PHP Wait also rereads its task's wait mask on wake. An enclosing wait
keeps its mask when a task exception handler finishes a signal or device wait.
Guest instruction checkpoints defer host timeslice preemption while the
interrupt master bit is cleared. A pending signal is consumed before Wait
reenables interrupts and makes that scheduling point available again.

The guest Disable, Enable and Forbid vectors update the nesting bytes through
A6. Disable masks delivery before the counter access. Enable uses the signed
decrement flags to decide when to reenable delivery, then allows pending
interrupts to run before returning. A guest bus handler can repair the counter
address and resume the access in any of the three vectors.
The guest Permit vector decrements the task counter, checks interrupt nesting
and reads the scheduling attention word through A6. With attention pending it
saves A5 on the guest stack and calls the live Supervisor vector. A user-mode
caller enters the live Schedule vector. A supervisor-mode caller leaves
attention pending. A fault saving A5 can resume that write after the task
counter has already changed.

AddLibrary, AddDevice and AddResource select the list from A6 and link the
node through the stock guest Enqueue routine. A bus handler can repair a
faulting link access with earlier writes intact. PHPExec records backing
storage before stock Permit can schedule a peer. AddLibrary and AddDevice
then jump through the live SumLibrary vector with the caller's return address
on the stack.

FindPort and FindSemaphore search the lists addressed by A6 through stock
FindName. Guest code can retry a faulting name comparison. The bridge retains
a returned native object's guest address before Permit can run another task.

Host allocations and releases preserve adjacent free chunks in a system
MemHeader when the guest chain describes exactly the free ranges tracked by
PHP. This keeps guest-created splits visible and prevents host allocations
from spanning them.

Allocate records the live byte count just before rounding. A bus handler
that repairs the request can donate the resulting block through AddMemList
using the repaired byte count.

System Deallocate uses guest instructions to insert or coalesce a chunk and
update the free count. PHP then retires ownership of the entire range before
notifying release observers. If PHP still holds a pin on a block, its physical
release and free-list publication wait until the pin is dropped.

| Guest vectors | Status |
|---|---|
| Allocate, Deallocate | Operate on private or system MemHeaders. Allocate leaves the selected chunk or the final scan cursor in A1 after a scan. On success, D1 holds the remaining size or the exact-fit chunk. Its guest bus reads and chunk writes can resume after a fault with earlier writes preserved. System allocations use the live successor when splitting or unlinking a chunk. Deallocate rounds the range to eight-byte chunks, returns the merged chunk in A1 and sets flags from the free-count addition. Guest bus-error handlers can resume free-list reads and merges with earlier changes preserved. System heaps release ownership after the scan and any recoverable merge. Deallocate can return another task’s system allocation, preserving the original owner on any surviving slices. FreeMem and small-puddle FreePooled use the same deallocation logic. A repeated free calls the current Alert vector with the rounded range and the caller's D7 on the stack. |
| AllocEntry, FreeEntry | Call AllocMem and FreeMem at live A6 for MemList records and members. The vectors see the live guest cursors and counters and the caller's saved registers. A guest exception handler can repair the count reads. Empty allocation templates remain supported. AllocEntry releases earlier members in reverse order on failure and sets the condition flags from the failed requirement mask and failure bit. |
| AllocMem | Guest instructions save the request and registers, then search the MemList under Forbid at the ExecBase in A6. Fault handlers can repair both nesting accesses, region reads and the reverse chunk scan. MEMF_REVERSE uses the current AllocAbs vector. After a reverse attempt, MEMF_CLEAR uses the address returned by that vector, including zero. The low-memory path follows the live handler list, updates its cursor before each call and reloads the handler's retry request. A guest handler can resume a clear write with a repaired cursor, fill value or loop count, preserving earlier writes. Failure reads ThisTask at live A6 and writes ERROR_NO_FREE_STORE to a process's pr_Result2 through guest instructions. |
| AllocVec, FreeVec | Call AllocMem and FreeMem through live A6. AllocVec adds the size word using 32-bit arithmetic and saves the adjusted size for AllocMem. It reads the size from the stack returned by AllocMem and carries the callback's live registers back to the caller. A guest handler can repair and retry either size-word access. A zero AllocVec length or null FreeVec pointer returns with the zero flag set. |
| FreeMem | Computes the MemList cursor from A6 before incrementing the task nesting byte. Guest instructions can resume faults at both nesting accesses, during the list search and in Deallocate. A successful search tail-calls stock Permit after Deallocate publishes the release. A repeated free calls Alert under Forbid with Deallocate's internal return on the guest stack. An address outside the list calls Alert through live A6 after stock Permit processes pending scheduling. A null address returns with D1 zero and the zero flag set. |
| AllocAbs | Increments task nesting at live A6, rounds the address and size using guest arithmetic, and scans the MemList under Forbid. Stock Permit sees the rounded size and the resulting chunk cursors. Guest handlers can resume both nesting accesses and recover reads and split writes. System reservations retain the pre-rounding byte count for AddMemList donations. A zero-byte reservation inside a chunk splits it. At a chunk's start, V40 leaves the chunk's successor pointing to itself. |
| AvailMem, TypeOfMem | Read the MemList at the ExecBase in A6 under Forbid and process pending scheduling at Permit. TypeOfMem leaves the matching header or tail sentinel in A0. The default system header excludes donated ranges so even a lower-priority donation supplies its own attributes. When a guest edits the system header bounds, TypeOfMem uses the first matching live header. AvailMem leaves the tail in A1 and returns the aggregate after Permit. MEMF_TOTAL uses each matching header's visible bounds and deducts donated ranges from the default system header. Explicit guest edits to either system bound use the visible size directly. A guest bus-error handler can resume a faulting header or chunk read with the live cursors and partial results preserved. MEMF_LARGEST calls the current Alert vector with AN_MemoryInsane when the visible chunk sizes disagree with the header. If Alert returns, the scan uses the successor of the live header in A1 and carries the live largest result in D2. |
| AddMemList | Registers an available range within mapped guest RAM or transfers a whole guest allocation to the system. Guest instructions build the aligned header and first free chunk, then link the header in the caller's ExecBase under Forbid. A guest exception handler can repair the header store or Enqueue scan and resume. The insertion registers and free chunks are visible before Permit can reschedule. |
| CreatePool, DeletePool | CreatePool saves the rounded puddle size and flags on the guest stack and calls AllocMem through live A6. It reads the saved arguments back, initialises the list beginning at the tail predecessor and writes the remaining header fields through guest instructions. A guest exception handler can repair and resume the stack and header writes. DeletePool reads each successor through guest instructions and passes it to the FreeVec vector at live A6. A guest handler can repair a faulting node cursor. DeletePool restores the caller's saved registers and enters the live FreeMem vector with the pool header. |
| AllocPooled | Reads the live threshold and scans reusable puddles through guest instructions. Growth calls AllocVec at live A6 and follows the returned pool pointer, request length and stack. Guest instructions publish the large-node links before clearing its flag, and publish the small-puddle attributes and aligned cursor before reading its size. A handler can repair frame, list, header and clear-loop accesses. MEMF_CLEAR returns the clearing cursors and restores the caller's saved registers. |
| FreePooled | Reads the live threshold and releases a large block by its node pointer. Small releases follow the pool list and can free a subrange, trimming its host ownership record. Guest instructions move a used puddle one place up the list and use the longword after the header for the backing release check. The guest can repair a threshold, cursor or link fault. FreeVec and Alert use live A6. A repeated free exposes the internal Deallocate return and the saved caller A3 beneath D7 at Alert. Pools can be passed between guest tasks. |
| AddMemHandler, RemMemHandler | Protect priority-ordered list changes at live A6 with Forbid and process pending scheduling at Permit. A guest exception handler can repair the insertion and unlink accesses. RemMemHandler advances the live recovery cursor before unlinking the node. Low-memory callbacks receive the request buffer in A0 and A3, handler data in A1 and Interrupt record in A2. The caller's A2, A3 and A5 are saved below the request buffer and restored from the guest stack after Permit. Allocation retries read the size and flags from the live A3 buffer. Edits carry through to later handlers. MEMF_NO_EXPUNGE in the saved request suppresses recovery. |
| CopyMem, CopyMemQuick | Copy bytes through guest memory, advance A0 and A1, and expose the final counters and flags. CopyMem handles arbitrary lengths. CopyMemQuick transfers complete longwords. Overlaps follow the forward byte, longword or 48-byte block transfers selected by the vector. Ranges that can fault use individual bus transfers. The bus-error handler sees the faulting operation, retains earlier writes, and can redirect an operand before resuming the transfer. |
| Insert, AddHead, AddTail, Remove, RemHead, RemTail, Enqueue, FindName | Operate on guest-owned lists with classic sentinel and node layouts. Mutations expose the affected links and condition codes. Insert, AddHead and AddTail read and write links through guest instructions, so a handler can repair a faulting pointer and resume with earlier writes intact. Insert follows the live predecessor's successor, including the tail sentinel; a null predecessor uses AddHead. AddTail advances A0 to the tail sentinel before reading it. Enqueue reads priorities, scans the list and updates its links through guest instructions; a handler can repair a faulting node or scan pointer and resume. FindName compares guest names byte by byte and leaves the original query in A1 and D1 and the final candidate position in A0. A guest bus-error handler can resume a faulting name pointer or byte read. Protected public lookups keep Forbid across the handler and the resumed comparison. |
| AddTask | Guest instructions build the initial context on the caller's stack. The entry, finaliser and name may be in mapped ROM. The AllocVec vector at live A6 can edit the saved task pointer and return the entry and finaliser in A2 and A3. Extended tasks store the parent from that base, update its ID counter under Forbid and call its Permit vector. The task inherits signal and trap defaults from the live ExecBase and is inserted into that base's ready list. After restoring interrupt delivery, guest code compares the live D0 and A1. If they match, the Reschedule vector at live A6 can edit the saved task pointer on the stack. A guest exception handler can repair the initial frame write and resume AddTask. |
| Schedule, Reschedule, Switch, Dispatch | Use the shared ready queue. Reschedule sets scheduling attention through a guest instruction at the caller's ExecBase and exposes the previous attention state in D0's low byte. It posts a software interrupt for the first pending request when interrupts are disabled and task switching is allowed. Immediate rescheduling and the final Permit share the call to the current Supervisor vector. That includes the internal Permit at the end of protected library, device, message-port and semaphore calls. A user-mode request then calls the current Schedule vector before dispatching a ready peer. A supervisor-mode request leaves attention pending. Scheduling uses the reserved Exec stack when the caller has no saved supervisor stack. Schedule and ExitIntr read the caller's current task, attention and ready list through a common guest path. It clears attention before reading the task's exception flag. A guest handler can repair that read and resume the decision. When a switch is due, Schedule links the task through guest Enqueue and writes TS_READY. It restores the saved registers and transfers to the live Switch address with the supervisor frame intact. PHPExec commits the native switch as that frame returns and preserves the guest FIFO order if an interrupt wakes another equal-priority task during the transfer. Switch saves the outgoing user frame through guest instructions and reopens the interrupt master before copying the final status and return address. It publishes the saved counters and stack pointer and calls the task hook through the live ExecBase. The shared scheduler adopts that frame when it suspends the task and restores the caller’s nesting on resume. `tc_Switch` sees the saved interrupt and task nesting counts in the low word of D0 while the live counters are reset. Its live A4 supplies the next dispatch's launch entry. Dispatch abandons the current context, resets both nesting bytes and enables interrupts. Its guest entry reads LaunchPoint at the caller’s A6. The incoming task and quantum fields are published through guest instructions at that base, which the launch hook receives. The handoff retains the selected launch entry across idle interrupts. The launch entry sees the updated `TaskReady` in A0, its head in A1 and the successor address with its low byte replaced by the dispatch options in D0. Entering idle increments `IdleCount` and sets scheduling attention. An idle interrupt uses the supervisor stack and leaves `ThisTask` at the last dispatched task until a task is selected. |
| Exception | `tc_Launch` receives the launch and exception options in the low bytes of D0 and D2. The returned D2 controls exception delivery for that dispatch. The hook can leave a request pending for a later dispatch or request a handler call with a zero signal mask. Its supervisor stack contains both return addresses. Dispatch follows the live outer continuation, including after an exception handler waits and another task uses the supervisor stack. Guest instructions clear `TF_EXCEPT`, read `tc_ExceptCode`, and remove delivered bits from both signal masks before calling the handler with those bits in D0 and `tc_ExceptData` in A1. A direct supervisor call loads the user stack from `tc_SPReg`. The handler returns through the current Supervisor vector. Guest instructions restore the saved task state, publish the user stack pointer, and enable the returned exception bits through the live ExecBase. A patched launch entry receives the live supervisor registers, including the returned mask in D0 and the saved user frame in A5. Launch restores the user registers from that frame. Guest writes to `TF_EXCEPT` are read back independently of the signal masks. |
| ChildFree, ChildOrphan, ChildStatus, ChildWait | Work with private extended-task lists through the task at live A6. ChildFree puts the child in A2, saves the caller's A2 on the stack and calls the FreeVec vector at that base. Live registers carry from the FreeVec call for the extended argument to the FreeVec call for the child record and back to the caller. ChildFree reloads A2 from the stack returned by the final callback. The caller controls the list links and argument field. Orphaning one child exposes the removal cursors. Orphaning all clears their parent fields and reinitialises the list head, preserving the detached nodes' link fields. ChildStatus exposes the child or tail sentinel in A1 and the requested ID in D1. ChildWait returns immediately with the ID copied to D1 and the flags set from that copy. |
| RemTask | Guest instructions unlink another task before restoring interrupt delivery. A pending handler sees the previous task state, the unlink registers and the saved caller frame. RemTask then marks the task removed and calls FreeVec through live A6 before reading its memory list. The vector can edit the list and the saved task pointer. Each FreeEntry call uses live A6 and receives the current node in A0, its cached successor in D2 and the tail sentinel in D4. An empty list leaves its address in A0 and its live head in D2 before the caller registers are restored. Self-removal exposes those registers and the extend flag from Forbid to the current Supervisor vector, discards the transition frame and enters the current Dispatch vector. |
| FindTask, SetTaskPri, Forbid, Permit | Use the shared scheduler. FindTask without a name reads ThisTask from the ExecBase in A6 and can resume the read after a guest bus fault. Named FindTask derives both queue addresses and the FindName vector from A6. It updates that base's interrupt nesting byte and reloads the query from the guest stack for the waiting queue and current task. The guest can repair a fault in the nesting update or name comparison and resume the access. SetTaskPri can update a caller-owned task record before AddTask. It updates the byte through a guest instruction, requeues ready tasks through the ready list in A6, and synchronises the PHP scheduler. The live Reschedule vector sees the saved priority and the insertion registers when the target becomes the ready head. SetTaskPri enables interrupts before reloading the saved byte into D0 and setting the return flags. |
| Wait, Signal, SetSignal, SetExcept, AllocSignal, FreeSignal | Share signal state with the native scheduler. Exec publishes the four signal masks for mapped tasks before guest execution and reads back guest stores after each instruction batch. Wait records its mask even when it returns immediately. Each sleep exposes the Wait registers to the current Switch vector and temporarily enables interrupts. Wait restores the caller's nesting on wake and can sleep again after an exception. On completion it clears the received bits and restores interrupt delivery before returning. Signal jumps to the current Reschedule vector when a wake puts the target at the ready head in user mode or when it posts an exception to an already runnable task. SetSignal and SetExcept do so when they leave an exception pending. All three reload the previous mask from the guest stack after restoring interrupt delivery. The hook sees that mask and its flags, the affected signal field or ready-list predecessor, the pending exception mask or enqueue priority, and the caller's original return slot. AllocSignal returns flags from the updated wait mask on success or the failure value on error. FreeSignal returns flags from the updated allocation mask or the low-byte comparison for the no-op input. |
| Supervisor, SetSR, SuperState, UserState, GetCC, StackSwap | SetSR and SuperState call the current Supervisor vector. SetSR uses the live ExecBase and edits the saved status through guest instructions. The guest return can switch stack banks. Supervisor uses the live privilege vector for ordinary user-mode entry. A supervisor-mode caller builds its six-byte or format-zero eight-byte frame through guest instructions. The callback sees the profile-specific live flags and RTE returns through the caller's live stack. SuperState updates the saved supervisor bit through the guest bus, uses the live attention byte to calculate the old stack pointer, and returns through the promoted user stack. UserState pops the return address into A0 through the guest bus, then restores the supervisor stack and returns on the user stack. A guest handler can repair and retry the pop. GetCC executes inline, writing the full status word on the baseline profile and the condition word on the 68010-compatible profile. It preserves the high word of D0 and the flags. The CPU interrupt mask governs delivery at instruction boundaries. StackSwap exchanges the bounds, marks the outgoing stack and moves the return address before restoring interrupt delivery. It leaves the return address in D0 and its new stack slot in A1. The task record retains the saved stack pointer between scheduler saves. |
| Disable, Enable, Cause | Honour nested interrupt masking and run software interrupts in priority order. Disable and Enable expose the condition codes from updating interrupt nesting and the interrupt-enable register. The last Enable sets the master interrupt bit, and pending interrupts can run before it returns. Cause marks the request pending before reading the priority and links it to the caller's queue through guest instructions. A guest fault handler can repair the priority read without repeating the type write. Cause exposes the queue tail and preceding node, or NT_SOFTINT in D0 for a duplicate. Pending interrupts can see those registers before Cause returns. The software dispatcher masks its own source while callbacks run at supervisor priority zero. Level-one hardware can preempt them, and newly queued software callbacks run within the same dispatch. ExitIntr sees the completed scan's cursor in A0, the counter in D0 and the flags from re-enabling the source. |
| SetIntVector, AddIntServer, RemIntServer, ExitIntr | Install direct handlers and priority-ordered server chains under nested interrupt masking. SetIntVector returns the previous node and leaves the vector address in A0. It uses the table and nesting byte in the caller's ExecBase and writes the new node before reading its data and code through guest instructions. The server calls read the selected chain before masking, then apply the list changes through guest instructions. The source remains enabled until its last server is removed. Pending interrupts can run with the source in D2 before the registration call restores the caller's D2. During delivery, each server sees the current node in A2 and its successor in D0. The dispatcher follows the live A2 between handlers, acknowledges the chain's live request mask and restores A2 from the guest stack. The stock autovector samples live requests after a guest wrapper and loads the active request mask into only the low word of D1. Level-four delivery rechecks the enabled audio requests after each handler, reloads the saved ExecBase and services the requests in one interrupt frame. Ordinary Exec interrupts return through the patchable ExitIntr vector, which pops the saved ExecBase and reads the task-nesting and scheduling fields through guest instructions. When returning to a user task with scheduling attention pending, ExitIntr allows lower-priority interrupts to run in supervisor mode before the scheduler decides whether to switch tasks. |
| ObtainQuickVector | Returns zero in the default profile. When quick interrupts are enabled, uses the current Supervisor vector and searches with interrupts masked. The scan and vector store run through guest instructions, so an exception handler can repair the active slot access. A0 holds the handler and A1 carries the saved A5 into Supervisor. The result leaves the final scan address in A1 and the empty-vector marker in D1, restores A5, and returns through the supervisor frame. Guest quick handlers return with RTE. |
| ReadGayle | Calls the current Supervisor vector, returns the configured ID, and leaves the probe addresses in A0 and A1. The default ID and the all-ones ID both return zero. |
| AllocTrap, FreeTrap | Reserve and release trap numbers in the current Task. If its extended-task flag is set, both calls use the live ETask pointer. The V40 default reserves trap 15. Explicit guest signal and trap requests select a bit from the low five bits of D0 and retain D0 on success. Trap operations store the low 16 bits of D1 and set condition flags from that word. |
| Task traps and CPU faults | Deliver TRAP, divide by zero, CHK, TRAPV, ILLEGAL, privilege faults, trace, emulator line exceptions and bus faults through the CPU table and `tc_TrapCode`. The default handler raises a fatal alert. |
| CreateMsgPort, DeleteMsgPort | Allocate and release guest port records and their signals through the current memory and signal vectors. The signal hooks see the saved port pointer on the guest stack and can change which record is initialised or passed to FreeMem. CreateMsgPort returns the port in D0 and A0 and the message-list address in A1 on success. A failed signal allocation frees the unfinished port. |
| AddPort, RemPort, FindPort | Share the native registry through the ExecBase `PortList`. AddPort resets the guest message list before Forbid, then links the port through stock Enqueue on the list addressed by A6. The bridge mirrors the insertion before Permit and retires retained image ports when the backing storage is reclaimed. A native port needs a guest RAM view to appear in the list and be returned by FindPort. |
| PutMsg, ReplyMsg | Share queues with native PHP, forward dequeued messages and accept header-only guest messages. ReplyMsg also accepts a guest message that was never queued. It reads the live reply pointer through a guest instruction, so a guest fault handler can repair the read. Without a reply port it writes the free type through the CPU, clears D1 and A0 and leaves NT_REPLYMSG in D0. For guest-backed ports both vectors use the same guest append and notification path. It updates the existing list links and mirrors the message into PHP before reading the port action at the destination. A guest fault handler can repair the final predecessor write after the reply type and earlier links are visible. It exposes the append registers and the action's condition codes at the current Signal or Cause vector or the direct port callback. Signal runs under Forbid. Cause and the direct callback run with interrupts disabled and return through Enable. Delivery with no notification returns the append registers and Enable flags. |
| WaitPort, GetMsg | Follow the message list in RAM, including messages linked directly by the guest. Both make a private port available for cross-task delivery when its owner reads it. WaitPort can resume a faulting head-successor read with interrupts enabled. It saves A2 on the guest stack and calls the Wait vector at live A6 with flags from saving that register. It checks the queue in live A2 on return, calls Wait again with the zero flag set if the queue is empty, and leaves the message queued when it returns. Live registers from Wait carry through the retry or return, with A2 restored from the guest stack on completion. GetMsg unlinks the first message through guest accesses with interrupts disabled. The PHP queue removes that message once the guest link writes finish, even if a fault handler edits the return value. It leaves the successor or tail sentinel in A1 and returns the condition codes from restoring interrupt nesting. |
| InitSemaphore, AddSemaphore, RemSemaphore, FindSemaphore | Share the native registry and expose its priority order through the ExecBase `SemaphoreList`. InitSemaphore writes the record through the guest bus, leaves the wait queue address in A0 and sets the flags from writing its head. Allocated records follow the lifetime of their storage, including pool suballocations. AddSemaphore saves A1 on the guest stack, calls InitSemaphore through live A6 and reloads the node from the saved slot. Stock Enqueue links it under Forbid. The PHP registry mirrors the resulting position for the system list before Permit. |
| ObtainSemaphore, ReleaseSemaphore, AttemptSemaphore, ObtainSemaphoreShared, AttemptSemaphoreShared | Use the shared scheduler for exclusive and shared locks. Guest records expose ownership, nesting and the wait queue. Both attempts update the guest fields at live A6 before Permit can reschedule. Guest handlers can repair a faulting queue write. A contended single obtain clears stale SIGF_SINGLE and links a request on the caller's stack through guest accesses. It calls Wait at live A6 under Forbid with the queue in A0 and the request in A1. It restores D0, D1, A0 and A1 from the stack returned by Wait, then carries the other live registers through Permit. It withdraws the request if Wait returns without a grant. A guest release publishes each grant before calling the current Signal or ReplyMsg vector with the saved caller frame, queue cursors and handoff flags. Live registers carry back through the handoff and the saved caller slots are restored. An extra release calls the current Alert vector with AN_SemCorrupt, the underflow flags and the saved D7 and A0 under Forbid. Recovery carries live registers back and initialises the record named by the saved A0 slot. It accepts fresh guest storage or resets an existing record in place, including its owner, nest count and wait queue. Discarded requests receive no signal or reply, and task removal skips holds already cleared by recovery. A bid dropped by the reset can reuse its guest record once any existing reply is taken. When redirected, the original retains its decremented nest count through subsequent guest execution. Native delivery completes pending handoffs when the releaser is removed. |
| ObtainSemaphoreList, ReleaseSemaphoreList | Read the caller's intrusive list. ObtainSemaphoreList links the embedded request in each contended semaphore before calling the current Wait vector under Forbid. On return it checks the live semaphore in A3 against the owner address in A2, then advances from the live D2. A skipped request stays queued. A preposted SIGF_SINGLE remains available to Wait. ReleaseSemaphoreList passes the successor in D2 to the current ReleaseSemaphore vector and continues using its live value after the call. It exposes the caller's saved D2 on the stack, restores it on exit, and leaves A0 at the tail with condition flags from the restored D2. |
| Procure, Vacate | Queue and reply to guest SemaphoreMessage records at their original addresses under Forbid, including records and private reply ports in static guest RAM. Procure reads ThisTask at live A6, and a queued bid returns the AddTail cursors through Permit. An immediate grant publishes the semaphore pointer before calling ReplyMsg with the requested mode in D1. Vacate clears the bid and walks the live queue. It calls ReplyMsg with the unlinked bid's successor in A0, or ReleaseSemaphore with the wait-queue tail in A1 when the walk finds no match. Guest fault handlers can repair the layout check and queue reads. The guest calls the current callbacks through live A6 and carries their register changes through Permit. An obsolete layout calls Alert with the dead-end AN_BadSemaphore code and its condition flags, with the caller's D7 saved on the guest stack. |
| AddLibrary, RemLibrary, OpenLibrary, OldOpenLibrary, CloseLibrary | Publish guest libraries in the ExecBase list and call their open, close and expunge vectors. AddLibrary links under Forbid, then calls the current SumLibrary vector after Permit with the insertion registers. OldOpenLibrary passes version zero to the OpenLibrary vector addressed by A6 and keeps the original return slot. OpenLibrary uses live A6 for the library list, FindName and Forbid. It compares signed version words using live D2 after FindName returns and retries with the returned node as the next search cursor. Live registers carry from FindName to the next lookup or the open vector. The caller’s D2 and the name are reloaded from the guest stack where saved. Guest faults can resume the version access without losing the candidate or nesting. One Forbid covers the lookups and the open callback. Open, CloseLibrary, RemLibrary and RemDevice save ExecBase on the guest stack and restore A6 from that frame before Permit. CloseLibrary accepts a null base without entering Forbid. The close and expunge callbacks run under Forbid at the caller's live ExecBase, and a guest handler can repair that nesting access before the frame is saved. The bridge retains the module's backing until the callback finishes. |
| SetFunction, SumLibrary | SetFunction replaces the jump slot under Forbid and saves the library base and old function address on the guest stack. Guest instructions call CacheClearU and SumLibrary through live A6, with the stock Permit between them. The caller's actual stack carries callback edits and the final old address. SumLibrary scans under Forbid and calls Alert through live A6 on a mismatch. Alert receives the scan registers and can update the saved D7 and live D1. SumLibrary reloads D7, writes the live checksum to the library addressed by A1, then balances task nesting. Those memory and stack operations can resume after a guest bus fault with earlier writes intact. |
| AddDevice, RemDevice, OpenDevice, CloseDevice | Use the ExecBase device list. AddDevice links under Forbid, then calls the current SumLibrary vector after Permit with the insertion registers. The open, close and expunge callbacks run under Forbid and see the saved ExecBase. CloseDevice reads IO_DEVICE after saving the live ExecBase, leaves the field intact, and restores A6 from the guest stack before Permit. A guest fault handler can repair the request pointer during the driver read. OpenDevice accepts the private timer and input name tags and calls FindName on the device list at live A6. Guest handlers can repair the request during IO_DEVICE publication. The open callback can edit the saved A6 so the restored base receives Permit. FindName can inspect the resolved name and edit the saved unit, flags and caller A2 before the driver opens. Live registers carry from FindName to the driver, and OpenDevice reads the live request in A2 after each callback. It restores the caller's A2 from the guest stack. On a lookup miss A1 contains the restored name pointer. |
| CreateIORequest, DeleteIORequest, DoIO, SendIO, CheckIO, WaitIO, AbortIO | Use guest IORequest records and shared reply queues. CreateIORequest passes the full size to the current AllocMem vector, uses the live D2 and D3 returned by that vector for the length and reply port, and restores the caller's saved registers. DeleteIORequest invalidates the record through guest writes and passes the unsigned length to FreeMem at live A6, with condition flags from the 16-bit field. BeginIO and AbortIO receive the condition codes from saving the caller's A6. SendIO clears the flags through a guest instruction before reading the live driver pointer. It restores A6 from the guest stack and returns the driver's registers and flags. AbortIO reads the driver through a guest instruction and preserves the driver result while restoring A6 from the live stack slot. DoIO saves the request before setting the quick flag through a guest instruction, then calls the driver through a guest frame. It restores A6 and the request pointer from the live stack after BeginIO and enters stock WaitIO with that restored request. CheckIO reports completion in D0 and the condition flags. It tests the quick flag before reading the message type and leaves replies queued. Guest handlers can repair faulting reads. Pending WaitIO and asynchronous DoIO make private reply ports available for delivery and call Wait at live A6 with the message-type comparison flags. Live registers from Wait carry through the retry or return. WaitIO follows the live request in A2, unlinks its reply with guest instructions and restores interrupt delivery with the successor in A0 and predecessor in A1. A repeated WaitIO follows the request's stale links. WaitIO then reloads A2 from the guest stack and reads the signed error. Guest fault handlers can repair either link write or the error read. |
| AddResource, RemResource, OpenResource | Publish and find named guest records in the resource list addressed by A6. OpenResource calls the stock guest FindName routine under Forbid before tail-calling Permit. RemResource shares the protected removal routine with RemPort and RemSemaphore. The guest can repair a fault in either link write. The bridge updates the registries and releases public backing after both writes and before Permit. |
| InitStruct, MakeFunctions, MakeLibrary | Decode guest initialisers and emit classic absolute jump slots. InitStruct advances the table and destination cursors and exposes the final D0, D1 and condition flags, including for reserved commands. It clears the long-offset mode before the read and uses the repaired live command after a fault. MakeLibrary accepts compact resource records. It adds the full data and vector sizes as a 32-bit value and passes the wrapped result and extend flag to AllocMem. AllocMem, CacheClearU and InitStruct run at live A6. Their register changes carry into the remaining steps. MakeLibrary restores the caller's saved registers from the guest stack. MakeFunctions reads the next target after writing each jump and exposes the terminator flags and saved A3 to the current CacheClearU vector. The optional initializer supplies the MakeLibrary result. |
| FindResident, InitResident, InitCode | FindResident reports the final name comparison positions in A0 and A1. Guest bus-error handlers can resume resident-table and name reads, including reads through linked extension tables. A trace handler can repair an extension-table cycle while FindResident is scanning. InitCode compares signed version bytes and carries live registers between guest calls to the InitResident vector at the caller's A6. It follows the live selection in D2, D3 and A2, then restores those three registers from the guest stack. InitResident passes the original return address to a direct initializer. Autoinit keeps the saved arguments and result on the guest stack. It calls MakeLibrary and the selected Add vector through live A6 and carries live registers across those calls and the delayed initializer. Registration uses the tag's type after the initializer returns. Boot scans mounted ROM images and merges preserved kick tags before cold-start initialisation. |
| TaggedOpenLibrary | Opens standard library tags through the current OpenLibrary vector, including the empty prefix for tag zero. On a miss, calls FindResident and InitResident through live A6 before retrying. The guest builds the writable name on its stack and uses that same buffer on both attempts. A guest exception handler can repair the name-buffer write and the live stack. The retry uses the ExecBase left by InitResident. Live registers carry between calls and back to the caller. Negative tags return the address in D0 and A0 and clear the low byte of D1. Tags −6 and −7 expose the library suffix and the ExecBase library identification string. |
| SumKickData | Computes the checksum over linked kick memory lists and resident tag arrays using the wrapped 16-bit longword count. It temporarily clears and restores the two kick-data pointers at the live ExecBase. A guest bus handler can repair the scan cursor without losing the partial checksum. It leaves the final cursor in A0, the completed count in the low word of D1 if it visited a memory list, and Z and X from the scan. Reboot uses the same checksum to validate the saved ranges before restoration. |
| RawDoFmt | Reads packed arguments through an editable guest stack cursor and calls PutChProc for each byte, including the final NUL. A NUL consumed as a conversion code reaches PutChProc and formatting continues from the live format cursor. A string with no NUL in its first 65536 bytes has a scanned length of zero. Guest bus handlers can repair format and argument fetches, C string and BCPL scans, scratch writes and output reads. The callback sees the saved registers, formatting buffer, updated argument cursor in A1 and live source cursor in A5. A0 holds the scan end after a NUL-terminated field is scanned. The callback can change the next callback, the format or source cursor, the padding byte in D2, the format flags in D3 or the low-word counters in D5 and D6. Padding adds the internal return slot. A zero-padded minus sign exposes the condition codes from decrementing the field count. An escaped percent exposes the conversion comparison flags and full D0. Each conversion uses the live A6 to locate its scratch buffer. RawDoFmt restores saved registers from that frame and returns the next argument address in D0. |
| RawIOInit, RawMayGetChar, RawPutChar | Use the machine's serial endpoint at 9600 baud, with non-blocking input, CRLF output and Ctrl-S flow control. RawIOInit preserves pending input. RawMayGetChar returns the seven-bit byte in D0 and D1 on receipt, or −1 in D0 and the idle status and last receive frame in D1 when empty. It acknowledges only a consumed receive. RawPutChar saves and restores each nonzero character on the guest stack. Delete jumps to Debug at live A6, and Debug called during CR can edit the saved newline or return frame. |
| Debug | Saves and restores the caller's A5 through guest stack instructions around the current Supervisor vector. An invalid ExecBase pointer or address complement causes a restart before the debugger opens. SAD gives each serial byte a fresh timeout and handles memory transfers, context edits, guest calls, allocation and single-stepping. Memory writes and trace-vector changes call the current CacheClearU vector before reporting completion. The reset command delegates to ColdReboot. |
| Alert | Validates the ExecBase pointer at address four and records the error and ThisTask in that base. Recoverable alerts build three text runs on the guest stack, call RawDoFmt at the validated base and open Intuition through the stock tagged library routine. Callbacks can edit saved guest registers and the live D2 passed to TimedDisplayAlert. The display uses the live timeout, and CloseLibrary receives its result in A2. Alert clears the active record after closing and enables interrupt delivery when the validated base's live interrupt nest is negative. Nested alerts preserve the first error across restart. A queued serial Delete enters SAD on the fatal path. |
| ColdReboot | Disables interrupt delivery, sets zero and all-ones cache arguments, calls the current CacheControl vector, then loads the restart continuation and calls the current Supervisor vector through guest instructions. Validates the old ExecBase address complement and static checksum. Clears and runs ColdCapture on the old guest RAM with the restart continuation in A5, then reads the state to preserve. Removes guest tasks, discards pending callbacks and replaces RAM and device state without returning to the caller. Restores the capture vectors and runs CoolCapture from preserved RAM or mapped ROM before cold-start residents. Retains the alert timeout only when the Exec version also matches. |
| LibOpen, LibClose, LibExpunge, LibReserved, ExecReserved04 to 06, ExecReserved08 | Open and close update the 16-bit count at the base in A6 through guest instructions, so a bus-error handler can repair a faulting base and retry. LibOpen loads D0 and sets the condition flags from A6 before the increment, so these values are visible if the count access faults. LibClose clears D0 after the decrement, preserving its extend flag. Expunge and the reserved slots return zero and preserve the extend flag. |
| CacheClearU, CacheClearE, CacheControl, CachePreDMA, CachePostDMA | Use coherent RAM with identity bus addresses. CacheControl returns zero for the default guest profile and honours the live ExecBase’s cache capability flags. The host JIT keeps translated code coherent with guest writes. CachePreDMA returns the full address, leaves the transfer length intact and sets the condition flags from the address. |

MakeLibrary scans absolute and relative function tables through guest compares before
AllocMem. A bus-error handler can repair the table cursor and resume the scan with its
current count. It writes the negative and positive size fields through guest instructions
after AllocMem returns. A handler can repair the library pointer or size registers and
resume a faulting write; a size field already written remains visible. The later table-mode
read also runs as a guest compare, so a handler can redirect A1 before MakeFunctions.
MakeLibrary saves and restores D2-D7 and A2-A3 through guest stack instructions. A handler
can repair the user stack on entry or after the optional initializer returns.
MakeFunctions reads each absolute or relative entry and writes each target and jump opcode
through guest instructions. A handler can repair the source or destination cursor and resume
the faulting transfer while earlier vector writes remain visible. It saves and restores A3
through guest stack instructions, allowing a handler to repair a faulting user stack on entry
or after the CacheClearU callback.
InitStruct clears words and processes commands through guest reads and writes. A bus-error
handler can repair a table or destination cursor and resume the current transfer without
repeating earlier writes. Literal longwords transfer as consecutive words.

CreatePool clears A0 and compares the threshold and puddle size through guest instructions. It saves flags and
rounded puddle size through separate guest stack writes before calling AllocMem. A bus-error handler
can repair a faulting write; an earlier write remains visible.
DeletePool saves D2 and A2 through a guest MOVEM before reading the pool list. A handler can
repair the stack and resume, with any earlier register write still visible.
AllocPooled saves D2, D3, A2 and A3 through a guest MOVEM. A handler can repair the stack,
pool pointer or request length before the threshold check; earlier register writes remain visible.
Its success and backing-allocation failure paths restore those registers through the same guest
MOVEM, so a handler can also repair a fault during the return.
FreePooled saves A3 through a guest instruction on the small-block path. It restores A3 through
a guest instruction on both the normal and bad-address paths. A handler can repair either stack
access and resume it.
Pool growth reads flags and puddle size through guest instructions before calling AllocVec.
Small backing growth links the new node before writing its type, name and memory header.
It rereads flags and puddle size from the live A2 after the link and type/name writes.
A guest can construct a pool header in RAM without host registration.

InitCode saves and restores D2, D3 and A2 through guest MOVEM instructions. A bus-error handler
can repair either stack access and resume it; input changes made during the save are used for
resident selection.
Direct InitCode calls read the resident table, version and flags through guest instructions. A guest
bus-error handler can repair the faulting pointer and resume with the live scan cursor. Boot scans
use the same guest reads and skip the selected `exec.library` tag, which is already active.
InitResident tests the tag flags and follows the direct initializer pointer through guest
instructions. A bus-error handler can repair either read and resume; a direct initializer sees
the original caller return slot.
Autoinit saves its input frame, reads the init pointer and loads the construction table through
guest instructions before calling MakeLibrary. A handler can repair a faulting stack or table
access without losing earlier register changes.
After MakeLibrary, it restores the saved frame, copies the tag fields into the library record,
and reads the delayed initializer through guest instructions. A handler can redirect a faulting
field write while earlier copies remain visible.
After the delayed initializer returns, guest instructions store its result on the caller's stack,
restore the tag pointer, read the returned base and read the tag type. A bus-error handler can
repair the stack or tag pointer and resume the faulting access before registration.

Guest-backed ports update the message list in RAM before waking the receiver. Native port
views expose their queued messages through `mp_MsgList`. If guest RAM fills, the native view
shows the leading messages it can represent and retries once memory is available. The list
removal vectors dequeue the same message as GetMsg and preserve its identity for ReplyMsg or
forwarding. PutMsg and ReplyMsg can discover a guest-built port through the task that owns
its storage. ReplyMsg reads the current reply pointer, including after a replacement vector
changes it. Guest messages expose live payload bytes to PHP. Native delivery reads the current
guest port action, target and signal bit. PutMsg links guest-owned queues through the guest CPU. PHP mirrors the linked queue independently of the notification port and represents messages in task allocations or static guest RAM. A direct guest port callback runs synchronously in
the sending task on the same Exec instance after the message is linked. A send from outside
a task queues the callback for the next scheduler run. A restart unwinds any suspended
guest callback in the native sender's task and removes guest ports from the public list.
The native sender resumes after delivery. The public list uses the original guest nodes and
retains native views while published. FindPort retains a native view across republication.
When a guest vector triggers a PHP software interrupt, Exec queues the notification and
checks delivery at the guest instruction boundary. Nested Disable calls, a raised CPU
interrupt priority and the guest software interrupt enable state all defer delivery.
When both PHP and 68k software handlers are pending, the dispatcher checks their priority
bands after each callback and takes the earliest queued handler within a band. The idle
interrupt worker uses the same order when a guest blocks in Wait.

Guest allocation recovery calls the installed routines on the caller's stack. This lets a handler
free memory and retry even when guest RAM is full. A nested allocator call can use available RAM
while recovery is already active. A guest memory region's attributes describe its allocation
policy. Device DMA and memory mapping beyond the modelled registers are pending.

FreeMem calls the current Alert vector for an address outside the system MemHeaders. FreeMem,
Deallocate and small FreePooled requests distinguish a repeated free at the start of a free chunk
from an overlap. A fatal overlap exposes the scan registers and saved D3/A2 beneath the
Alert return address. An overlap with the following chunk also exposes the interrupted
link or size updates. If a replacement Alert returns, the interrupted free's writes are
reverted where the handler left them untouched, allowing recovery without discarding handler edits.
Recoverable free alerts also carry live register changes through the outer return frame.

Guest semaphore calls share lock state with native PHP tasks. Native semaphore views remain
usable while held after removal from the public list. Native waiters need guest RAM for their
projected requests. Guest obtains supply their own request storage. `Remove()`, `RemHead()`
and `RemTail()` unlink those requests from the shared wait queue and leave the queue-count
word intact. Exec reads guest writes to the nest count, owner and queue count after each
instruction batch. Each field can change independently. A guest release decrements the nest
count and clears the owner on the last release. A bid removed
by a list vector or direct link edits keeps its guest fields and receives no reply. Exec reads
completed links into the shared queue, including task requests and bids assembled directly in
RAM, and reads edits to each queued request's shared bit and task pointer. Waking a task
or granting an exclusive bid uses the live pointer. The original task still owns the
request's lifetime. A bid can reply to a guest-built port at its original message address.
Exec reads edits to a pending bid's reply port so releases from PHP use the same destination.
The bidder owns the message for cleanup even when another task linked it.
Partial links remain in RAM across instruction batches while the host queue is unchanged.
A completed move between queues keeps the original waiter or bid and preserves both queue
counts. A live obtain can relink its detached request and withdraw it from its current queue
if the wait ends early. The next release follows the guest's visible waiter order.
A shared release and a release that first grants an exclusive bid resume their handoff scan
at the live A3 returned by Signal or ReplyMsg, including requests queued on another semaphore.
For a represented head request, the guest reads the waiter field after publishing both
unlink stores. A fault handler can repair the waiter pointer before classification.
If the repaired pointer selects another queued request, that request receives the
grant. The unlinked head is detached and either queue keeps its recorded count.
The later scan can also reach an unqueued bid or task request. It unlinks the
request through the live predecessor and successor, then replies at the
original bid address or signals the named task.
A repaired head pointer can also select an unqueued bid. Its original guest record
receives the grant and is passed to ReplyMsg.
The scan reads each successor and waiter field through guest instructions. A fault
handler can repair the cursor or the waiter pointer. Unlinking uses the successor
already in A3.
After an exclusive bid reply, the scan first loads the owner into D1 through the guest CPU.
A fault handler can repair A2 at that read. The scan compares the live D1 with the
waiter address or the owner read from a candidate bid.
The live A2 supplies the semaphore that receives subsequent grants. The next destination
is read through a guest instruction before its native record is selected, so a guest fault handler
can repair A2 after the first reply. A redirected grant removes
the request from its queue, applies the hold to the destination and leaves both queue counts
unchanged. A replied bid carries the destination address and Vacate releases its hold there.
The guest stores a bid's result pointer before clearing the shared marker and calling ReplyMsg.
For an exclusive bid, the guest writes the owner and result before the first nest increment.
For a shared bid, it increments the nest count before writing the result and clearing the marker.
A guest bus handler can repair the result write or nest increment while retaining the
grant fields already written.
A skipped waiter or bid remains queued.
A guest release that grants a second exclusive bid from the same task adds two holds for
that bid while keeping the queue count unchanged. Later guest obtains and releases use the
queue-count word for idle and handoff decisions. The same handoff can also grant a pending
exclusive obtain from the bidder so the task can resume.

Published guest modules retain their backing image after the publishing task exits. Guest
expunge code controls unlinking and release. Each open library retains its backing image and
the returned base's storage until the last `CloseLibrary()` on that base finishes. This
works across tasks and with a base that differs from the published one. An open IORequest
keeps the device image pinned after unlinking. `CloseDevice()` drops the request's pins after
the close vector returns.
Guest library, device, resource and resident registries currently contain guest records.
Native PHP services can exchange messages and complete requests with guest drivers through
the shared ports.

Drive the serial endpoint with `$machine->serial->feed($bytes)` and retrieve guest output
with `drain()`. Advance serial time with `advanceTime($milliseconds)` and dispatch again
to process debugger heartbeats and timeouts. A guest can enable debugger entry from the level-seven
interrupt by advancing its NMI vector two bytes past the default RTE.

A restart rebuilds the synthetic Exec image in RAM. Construct the machine with `romImages`
to map read-only bytes outside guest RAM. The array keys are the original guest load addresses.
Boot scans each image for valid resident tags and runs the ROM single-task entries first in
supervisor mode with interrupts masked and a null `ThisTask`. The single-task and cold-start
phases use the current `InitCode()` vector. The ROM tag for `exec.library` remains available
for lookup while PHP supplies the running Exec. The guest `exec.library` starts with
priority −100 and one system open. Resident startup calculates its vector checksum through
the current `SumLibrary()` vector before multitasking starts. The system task then runs as
`exec.library` at task priority zero for CoolCapture and cold-start residents. It inherits the
live signal and trap allocations and the default trap and exception handlers at that transition.
Startup calls the current `AllocEntry()` vector to allocate the system stack and task record
together. The current `AddHead()` vector links the returned MemList into `tc_MemEntry`.
Startup registers the task through the current `AddTask()` vector and unlinks it from
`TaskReady` through the current `Remove()` vector. The boot task participates in priority
and FIFO ordering on `TaskReady` while it is linked. A task added or requeued by a hook can
call the current `Reschedule()` vector when it heads that list. Startup switches to the user
stack and raises the task nesting count before calling the current `Permit()` vector. `Remove()`, `Permit()`,
`CoolCapture` and the current `InitCode()` vector share the live boot registers.
Native tasks and tasks created by residents can run at their normal priorities during this phase. Programs
submitted through `startHunk()` let the boot task finish resident startup or enter a wait
before they begin.

Valid `KickMemPtr` ranges stay reserved
when the installer exits and are restored at their original addresses on reboot. Include the
MemList records, linked tag arrays and resident storage in these ranges. `KickCheckSum` must
match `SumKickData()`. The boot task merges the ROM and RAM tags for cold start. It picks the
newest tag for each name, breaks ties by priority, and runs the cold-start tags in descending
priority.

Native ports and tasks in the shared scheduler survive. The host can load another executable
with `startHunk()`. A Kickstart image lets integration tests exercise unmodified residents
against PHP Exec. Accesses to unsupported peripherals can stop those tests.

Guest device code can read `INTENAR` and `INTREQR` and write `INTENA` and `INTREQ`.
Host devices assert an interrupt with `$machine->requestInterrupt($source)`.
They can assert a quick interrupt with `requestQuickInterrupt($vector, $level)` when the
machine enables that profile. The quick-interrupt profile sets the 68010 capability in ExecBase
so vector allocation uses VBR. Clearing that capability selects the table at address zero for
allocation. An unallocated quick vector calls the current Alert vector with `AN_BadQuickInt`.
Alert sees the saved D7, A5 and A6 above the interrupt frame. An interrupt can wake an idle machine.
CPU interrupt handlers can also be installed in a relocated vector table, return with RTE or tail-chain to the
original Exec handler. The Exec dispatcher saves the interrupted registers on the supervisor
stack. `ExitIntr()` restores them. When returning to user mode with scheduling attention
pending, `ExitIntr()` can dispatch a ready peer before resuming the interrupted Exec call.
`Forbid()` defers that scheduling until `Permit()`.

A CPU handler receives the processor exception frame. If it passes control to the stock
vector, Exec adds the vector number before dispatching to `tc_TrapCode`. An unhandled task
trap and a fault in supervisor mode enter the fatal-alert path. Unmapped CPU accesses and
writes to ROM use vector 2. The 14-byte frame records the access status, address, opcode
when available, saved SR and instruction start PC. A recovering handler removes the
eight-byte bus-fault prefix before executing RTE. An Exec task handler also removes the
vector number. When exception, interrupt or trace entry faults reading its vector or fetching
the first handler opcode, vector 2 receives the vector address as the saved PC, plus the failed
access address. The original frame remains on the supervisor stack. PHPExec restarts the
guest with a fatal bus-error alert if the exception stack is unwritable or entry to vector 2
itself faults. When TRAP, TRAPV, CHK or division by zero occurs in trace mode, the trap frame
is stacked before the trace frame. A bus fault during trap entry cancels the queued trace.
An interrupt raised by a traced instruction stacks after trace entry, so the handlers run in
interrupt, trace and trap order when all three are pending. Prefetch timing is pending.

A guest child retains the loaded segments, stack and Task record it needs until removal. Exec
reclaims blocks listed in its `tc_MemEntry` even when it is removed before its first dispatch.
Unlisted allocations made by an `AddTask()` child remain allocated until explicitly freed.
`AddTask()` does not enrol children in the private extended-task list. `ChildFree()` releases
a listed record and its result storage through FreeVec. List maintenance is the caller's
responsibility.

`AddTask()` uses the ExecBase signal and trap allocation masks and clears pending signal
state. It uses `TaskTrapCode`, `TaskExceptCode` and `TaskExitCode` when the caller leaves
the corresponding handlers or finaliser unset. The stock finaliser reloads ExecBase from
address 4 and enters self-removal directly, preserving the task's exit value in D0 for cleanup
hooks. An unhandled task exception enters the stock fatal alert handler.

When a guest task waits or is preempted, Exec saves its user context on its stack before
calling `tc_Switch`. `tc_Launch` runs on first dispatch and each resume. Both hooks execute
in supervisor mode and expose the Task address in A3. Launch restores the frame pointed to
by `tc_SPReg` after the hook. The ExecBase `TaskReady` and `TaskWait` lists reflect scheduler
order for tasks with a guest Task record. Inspect the lists under `Forbid()` and use the
scheduler calls to change membership.

Guest `Quantum` and `Elapsed` start at four ticks. On each guest dispatch, Exec increments
`DispCount`, reloads `Elapsed` from the current `Quantum`, and clears the quantum-expired
flag before the launch hook. Guest `Schedule()` uses that flag when deciding whether to
rotate the ready queue. Native scheduler checkpoints use the host clock. A pending task
exception causes `Schedule()` to requeue the current task even when it is the only runnable task.
This runs `tc_Switch` and `tc_Launch` before delivery. The supervisor entry can dispatch with live guest nesting,
which the switch saves and dispatch restores. `ExitIntr()` honours scheduling
attention before resuming a user-mode caller with task switching enabled, even if the caller
reopened the interrupt master with `IDNestCnt` still nonnegative.

The private ExecBase `ex_LaunchPoint` can be overridden. It runs in supervisor mode after
`tc_Launch` and pending task exceptions. A3 holds the task address and A5 points to its saved
frame. A replacement can put a different frame from the task's stack in A5 before chaining
to the default launcher.

When a guest blocks or is preempted, a patched `Switch` vector runs in supervisor mode with
the outgoing context's exception frame on the stack. A patch can adjust the registers or the
frame and tail-chain to the original vector. A blocking `Wait()` also calls the current
`Supervisor()` vector if patched. The wrapper's entry runs before the task sleeps, and its
continuation runs after the task wakes. The shared scheduler commits the task switch.

ExecBase exposes the running guest's signed nesting counters in `IDNestCnt` and `TDNestCnt`.
Guest writes to these bytes take effect before the next Exec call or scheduler checkpoint.
`Disable()` and the final `Enable()` update the interrupt master bit, which guest code can also
write directly. A switch saves both counters in the task record and dispatch restores them
before the launch hook. `tc_Switch` runs with both live counters at −1 and the interrupt master
enabled. If a switch is cancelled, Exec restores the outgoing counters, master bit and saved
stack pointer. A blocking `Wait()` adds one task-disable level and opens interrupt delivery
while it sleeps. When it wakes, it restores the interrupt nesting byte returned in D1 by
`Switch()` and removes the extra task-disable level.

## Tasks, signals, scheduling
| Function | Status |
|---|---|
| AddTask, RemTask, FindTask, SetTaskPri | done: `Exec::{addTask,remTask,findTask,setTaskPri}` |
| SetSignal, SetExcept, Wait, Signal, AllocSignal, FreeSignal | done: `Exec::{setSignal,setExcept,wait,signal,allocSignal,freeSignal}` (bit logic on `Task`) |
| Forbid, Permit | done: `Exec::{forbid,permit}` |
| Disable, Enable | done: `Exec::{disable,enable}` mask software interrupt delivery and task preemption |
| Schedule, Reschedule, Switch, Dispatch, Exception, ExitIntr | guest ABI entries backed by the shared scheduler and interrupt dispatcher |
| AllocTrap, FreeTrap | out: 68k TRAP vectors |
| StackSwap | out: CPU stack |
| ChildFree, ChildOrphan, ChildStatus, ChildWait | guest ABI only, operating on extended-task records |

Scheduler notes:
- `Exec::run()` delivers unmasked software interrupts before selecting the next ready task. Once neither is
  pending, `run()` returns. Code outside any task can then `signal()` and `run()` again.
- Standalone guest `Dispatch` reads the ready head and its successor through guest instructions at
  the caller's ExecBase. A fault handler can repair the read and select a different ready task.
  The guest writes the new head before updating its predecessor. A fault handler can repair
  that second store with the head already visible. Exec carries the choice and its live A0,
  A1 and D0 to the next launch. The dispatch options replace only the low byte of D0.
  When the ready list is empty, the guest increments IdleCount and sets scheduling
  attention at live A6. Exec records the idle transition once. On return from an
  idle interrupt, the guest checks the ready list again with the saved dispatcher
  registers, including the caller's ExecBase and LaunchPoint.
- On return from a task exception handler, guest instructions reload A6 from
  address 4 before loading the supervisor continuation into A5 and entering the
  Supervisor vector. The guest saves the status word before writing the return
  PC and, for the extended frame, the format word. A bus handler can repair the
  supervisor stack while the earlier status write remains visible. Guest
  instructions discard the frame using the profile selected at the live ExecBase.
- Recoverable Alert reads ThisTask from the validated ExecBase and stores the
  alert number before the task address through guest instructions. A fault
  handler can repair the second store with the first already visible.
  Alert first records the error and stack address at `$100` and `$104`, then
  replaces the stack address with ThisTask if the base is valid. A fatal alert
  keeps this record available to the debugger and carries it into restart.
  CPU exception alerts use the same record while preserving the original
  fault PC and registers for the debugger. Before display, guest instructions
  check that the current stack retains a probe value.
  If the initial register save faults and the guest cannot recover it, Alert
  uses the emergency supervisor stack and preserves the caller's alert number.
- A switch happens at a preemption point. Every rescheduling call gives the CPU to a ready task that outranks
  the running one, or to the next ready task of the same priority once the running one's quantum is used up;
  the preempted task goes behind its equals. The rescheduling calls are AddTask, RemTask, SetTaskPri, Cause,
  Signal and everything that signals a task (PutMsg and ReplyMsg to a signalling port, semaphore releases,
  Procure, Vacate), the last Permit (including the one that ends each library and device call made under
  Forbid), the last Enable, and `Exec::checkpoint()`. Waiting and ending switch too. Each dispatch starts a
  fresh quantum. Forbid and Disable both hold off preemption until their matching calls have balanced them.
- `AddTask` takes a `Closure(): void` body instead of initialPC/finalPC. Returning from it ends the task.
- Each task keeps its own Forbid and Disable nesting on its fiber stack. A blocking Wait opens interrupt
  delivery and task switching until the task resumes. A task exit releases its nesting.
- `Permit()` without `Forbid()`, `Enable()` without `Disable()`, `allocSignal(n)` with n outside -1..31, and Wait, AllocSignal, FreeSignal,
  SetSignal or SetExcept called outside a task throw, where exec would corrupt state. Signal may be called
  from anywhere.
- Exceptions: `Task::$exceptCode` is tc_ExceptCode. Pending exceptions run when the task regains the CPU, or at
  once for a self-signal or SetExcept. tc_ExceptData is not ported: the closure captures what it needs.
- Removing a task before its code ends (RemTask, or shutdown) makes PHP unwind its fiber. Its `finally` blocks
  run at once with its own Forbid and Disable nesting. The remover's interrupt mask still applies. They can't Wait(): that throws. Exec has no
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
- `run()` starts with normal interrupt delivery and task switching. It restores the caller's Forbid and Disable nesting on return.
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
  cycle, it may unwind a suspended Fiber before calling the Exec destructor. Semaphore cleanup can still
  release as the waiting task. PHPExec reports a cleanup failure as an `E_USER_WARNING` in either collection
  order.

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
- Last release: an exclusive head waiter gets the lock. If it is a Procure bid, pending exclusive
  requests from the bidder can nest as part of the handover. A shared head wakes every shared waiter
  in the queue, skipping exclusive ones. The wake-ups are signalled under Forbid.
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

`RawDoFmt::format()` accepts a PHP argument array and returns the formatted bytes as a string.
Specs use `%[-][0][width][.limit][l]type`. Width and limit wrap to 16 bits. A zero limit leaves the full
field, and padding uses the signed 16-bit difference between the width and field length.
Types `d/D`, `u/U`, `x/X` and `c` read words by default and longwords with `l`. Unsigned decimal extends
the word's sign before formatting it as an unsigned longword. Hex digits are upper case.
Type `s` scans for NUL within the first 65536 bytes. Type `b` takes the first 255 bytes of BCPL text
from a PHP string and drops one trailing NUL. Null skips either string field, and a zero character
leaves an empty field. Zero padding emits a minus byte at the current source position before the zeros.
Unrecognised conversion characters print directly and consume no argument, which includes `%%`.
Missing or wrongly typed arguments throw an exception.

| Function | Status |
|---|---|
| Cause | done: `Interrupts::cause` (`$exec->interrupts`) |

Soft interrupt notes: five bands (-32, -16, 0, 16, 32), highest first and FIFO within a band, as in exec. Soft
interrupts run before the caller continues when enabled. A task can receive pending interrupts at its last Enable.
If it blocks while disabled, the scheduler handles pending interrupts before selecting the next task. A `Cause()`
during a handler only queues; causing a pending interrupt again doesn't queue it twice. Priorities outside
-32..47 throw. Handlers run under Forbid, so a task they make ready runs only after the queue is empty, and it
finds the dispatcher idle, so its own `Cause()` runs at once. If a handler throws, the exception leaves
`cause()`. The remaining interrupts run the next time Exec dispatches that queue, including on a repeat Cause of
an interrupt that is already pending. A handler can't `Wait()` (nor WaitPort, WaitIO or a blocking obtain), nor
`remTask()` the task it interrupted, nor `run()` any Exec: that throws, as waiting in interrupt code is not
allowed in exec either. A `Cause()` on one Exec from a task of another forbids that task's Exec too while the
handlers run, so they keep the same rules there.

| Function | Status |
|---|---|
| Alert, ColdReboot | guest ABI entries for alerts and machine restart |
| Supervisor, SetSR, GetCC, SuperState, UserState | out: 68k CPU state |
| SetIntVector, AddIntServer, RemIntServer, ObtainQuickVector | out: hardware interrupts |
| CacheClearU, CacheClearE, CacheControl, CachePreDMA, CachePostDMA | out: CPU caches |
| RawIOInit, RawMayGetChar, RawPutChar, Debug | out: serial hardware / ROM debugger |
| SumKickData, ReadGayle, ExecReserved04 to 08 | out: hardware / reserved |
