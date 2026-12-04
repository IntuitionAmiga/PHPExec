<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use ABadCafe\G8PHPhousand\Processor\TTranslation;
use PHPExec\Exec;
use PHPExec\MsgPort;
use PHPExec\Task;
use PHPExec\TaskState;

/** Runs 68000 programs as tasks in an existing PHPExec instance. */
final class Machine
{
    private const int IDLE_TASK = 0x1E00;
    private const int SINGLE_TASK_START = 2;
    private const int BOOT_STACK_SIZE = 4096;
    private const int CALLBACK_STACK_SIZE = 4096;
    private const int BOOT_TASK_RECORD_OFFSET = self::BOOT_STACK_SIZE + 8;
    private const int BOOT_TASK_STORAGE_SIZE = self::BOOT_TASK_RECORD_OFFSET + GuestTasks::RECORD_SIZE;

    public readonly SerialPort $serial;

    private InterpreterBus $memory;
    private GuestTasks $tasks;
    private GuestPorts $ports;
    private GuestSemaphores $semaphores;
    private GuestAllocations $allocations;
    private GuestModules $modules;
    private GuestPools $pools;
    private GuestMemoryHandlers $memoryHandlers;
    private GuestInterrupts $guestInterrupts;
    private ?Interpreter $interpreter = null;
    private ?Task $interruptWorker = null;
    private ?Task $bootTask = null;
    private bool $idle = false;
    /** @var array<string, int>|null Supervisor registers at the guest idle wait. */
    private ?array $idleDispatchContext = null;
    /** @var \Closure(?Task): void */
    private readonly \Closure $idleObserver;
    private bool $rebooting = false;

    /** @var \WeakMap<Task, int> */
    private readonly \WeakMap $exits;
    /** @var \WeakMap<Task, true> */
    private readonly \WeakMap $guestTasks;
    /** @var \WeakMap<Task, true> */
    private readonly \WeakMap $runningGuests;
    /** @var \WeakMap<Task, \WeakReference<GuestExec>> */
    private \WeakMap $guestBridges;
    /** @var \WeakMap<Task, array{bridge: GuestExec, memory: Memory, tasks: GuestTasks, allocations: GuestAllocations}|false> */
    private readonly \WeakMap $nativeBridges;
    /** @var \WeakMap<Task, array<int, int>> Supervisor return slots held while a task exception can wait. */
    private readonly \WeakMap $launchReturnSlots;
    /** @var \WeakMap<Task, array{entry: int, base: int|null, ready: array{a0: int, a1: int, d0: int}|null}> */
    private readonly \WeakMap $dispatchLaunchEntries;

    /** @param array<int, string> $romImages Read-only ROM data keyed by its guest load address. */
    public function __construct(
        private readonly Exec $exec,
        string $interpreterRoot,
        private readonly int $memorySize = 2 * 1024 * 1024,
        private readonly int $instructionsPerBatch = 256,
        private readonly bool $quickInterrupts = false,
        private readonly int $gayleId = 0,
        private readonly array $romImages = [],
    ) {
        if ($instructionsPerBatch <= 0) {
            throw new \ValueError('68k instruction batch size must be positive');
        }
        if ($gayleId < 0 || $gayleId > 255) {
            throw new \ValueError('Gayle ID must be in 0..255');
        }
        $bootstrap = $interpreterRoot . '/src/bootstrap.php';
        if (!is_file($bootstrap)) {
            throw new \InvalidArgumentException('Expected a 68PHPhousand checkout with src/bootstrap.php');
        }
        require_once $bootstrap;
        if (!trait_exists(TTranslation::class)) {
            throw new \InvalidArgumentException('Expected a 68PHPhousand checkout with JIT support');
        }

        $this->serial = new SerialPort($exec);
        $this->exits = new \WeakMap();
        $this->guestTasks = new \WeakMap();
        $this->runningGuests = new \WeakMap();
        $this->nativeBridges = new \WeakMap();
        $this->launchReturnSlots = new \WeakMap();
        $this->dispatchLaunchEntries = new \WeakMap();
        $this->initialiseMachine();
        $machine = \WeakReference::create($this);
        $this->idleObserver = static function (?Task $task) use ($machine): void {
            $machine->get()?->schedulerIdleChanged($task);
        };
        $this->exec->observeIdle($this->idleObserver);
        $this->scheduleBoot([]);
    }

    private function initialiseMachine(): void
    {
        $this->idle = false;
        $this->idleDispatchContext = null;
        $this->guestBridges = new \WeakMap();
        $this->memory = new InterpreterBus($this->memorySize, $this->romImages);
        $this->tasks = new GuestTasks($this->memory, $this->exec);
        $machine = \WeakReference::create($this);
        $memory = \WeakReference::create($this->memory);
        $this->ports = new GuestPorts($this->memory, static function (int $address) use ($machine, $memory): ?MsgPort {
            $owner = $machine->get();

            return $owner !== null && $owner->memory === $memory->get() ? $owner->discoverGuestPort($address) : null;
        });
        $this->semaphores = new GuestSemaphores($this->memory, $this->tasks, $this->exec->semaphores, $this->ports);
        $this->allocations = new GuestAllocations($this->memory);
        GuestExec::install($this->memory, $this->quickInterrupts);
        GuestExec::installBridgeCode($this->memory);
        $this->modules = new GuestModules($this->memory, new GuestLists($this->memory), $this->allocations);
        $this->pools = new GuestPools($this->memory);
        $this->memoryHandlers = new GuestMemoryHandlers($this->memory, $this->allocations);
        $this->guestInterrupts = new GuestInterrupts($this->memory, $this->quickInterrupts);
        $this->memory->connectInterrupts($this->guestInterrupts);
        $this->interpreter?->resetMemory($this->memory);
    }

    private function schedulerIdleChanged(?Task $task): void
    {
        if ($task === null) {
            $this->enterIdle();
        } elseif ($task !== $this->interruptWorker) {
            // The interrupt worker consumes the current idle wait when it services a request.
            $this->idle = false;
            $this->idleDispatchContext = null;
        }
    }

    private function enterIdle(): void
    {
        if (!$this->idle) {
            GuestExec::recordIdle($this->memory);
            $this->idle = true;
        }
    }

    /**
     * @param \Closure(): void $body
     * @param (\Closure(): void)|null $discardUnstarted
     */
    private function addMachineTask(Task $task, \Closure $body, ?\Closure $discardUnstarted = null): void
    {
        $this->guestTasks[$task] = true;
        $this->exec->addTask($task, function () use ($task, $body): void {
            try {
                $body();
            } catch (GuestReboot $reboot) {
                $this->restart($task, $reboot);
            } finally {
                unset($this->guestTasks[$task], $this->dispatchLaunchEntries[$task]);
            }
        }, function () use ($task, $discardUnstarted): void {
            try {
                $discardUnstarted?->__invoke();
            } finally {
                unset($this->guestTasks[$task], $this->dispatchLaunchEntries[$task]);
            }
        });
    }

    private function restart(Task $caller, GuestReboot $reboot): void
    {
        $this->rebooting = true;
        try {
            $peers = [];
            foreach ($this->guestTasks as $guest => $_) {
                if ($guest !== $caller) {
                    $peers[] = $guest;
                }
            }
            $failure = null;
            foreach ($peers as $guest) {
                if ($guest->state === TaskState::Waiting || $guest->state === TaskState::Ready) {
                    try {
                        $this->exec->remTask($guest);
                    } catch (\Throwable $error) {
                        $failure ??= $error;
                    }
                }
            }
            foreach ($this->runningGuests as $task => $_) {
                if ($task !== $caller && !isset($this->guestTasks[$task])) {
                    $this->exec->interruptSuspendedTask($task, new GuestReset($this->memory));
                }
            }
            $this->ports->removePublicGuestRecords($this->exec->ports);
            $this->semaphores->removePublicGuestRecords();
            $this->serial->reset();
            $this->memory->disconnectInterrupts();
            $this->initialiseMachine();
            $this->memory->writeLong(GuestExec::LAST_ALERT, $reboot->alert);
            $this->memory->writeLong(GuestExec::LAST_ALERT + 4, $reboot->taskAddress);
            $this->memory->writeLong(GuestExec::LAST_ALERT + 12, $reboot->alertTimeout);
            $kick = $reboot->kickData !== null && $this->modules->restoreKick($reboot->kickData) ? $reboot->kickData['residents'] : [];
            if ($reboot->captureVectors !== null) {
                GuestExec::restoreCaptureVectors($this->memory, $reboot->captureVectors);
            }
            $this->scheduleBoot($kick);
            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            $this->rebooting = false;
        }
    }

    /** @param list<int> $kickTags */
    private function scheduleBoot(array $kickTags): void
    {
        $romTags = $this->modules->scanRomResidents();
        if ($romTags === [] && $kickTags === [] && $this->memory->readLong(GuestExec::COOL_CAPTURE) === 0) {
            $checksum = $this->modules->calculateChecksum(GuestExec::SYS_BASE);
            $this->modules->writeChecksum(GuestExec::SYS_BASE, $checksum['sum']);

            return;
        }
        $boot = $this->bootTask = new Task('exec.library', priority: 127);
        $this->addMachineTask($boot, function () use ($boot, $romTags, $kickTags): void {
            try {
                $this->runBoot($boot, $romTags, $kickTags);
            } finally {
                $this->finishBoot($boot);
            }
        }, fn() => $this->finishBoot($boot));
    }

    /**
     * @param list<int> $romTags
     * @param list<int> $kickTags
     */
    private function runBoot(Task $boot, array $romTags, array $kickTags): void
    {
        $bootstrapStack = $this->memory->reserve(self::BOOT_STACK_SIZE);
        $bootStack = null;
        $bootAddress = 0;
        try {
            $address = $this->tasks->addressOf($boot);
            if ($address === 0) {
                throw new \OverflowException('68k RAM is full while creating the boot task');
            }
            $this->tasks->setStackBounds($address, $bootstrapStack, $bootstrapStack + self::BOOT_STACK_SIZE);
            $bridge = $this->makeBridge($boot, [], [$bootstrapStack]);
            try {
                $rom = $this->modules->orderResidents($romTags);
                if ($rom !== []) {
                    $this->modules->installResidentTable($rom);
                }
                $memoryList = $this->runSingleTaskBoot($bridge, $address, $bootstrapStack, $rom !== []);
                $this->modules->installResidentTable($this->modules->orderResidents([...$romTags, ...$kickTags]));
                GuestExec::updateStaticExecChecksum($this->memory);
                [$bootAddress, $bootStack] = $this->installBootTask(
                    $boot,
                    $bridge,
                    $memoryList,
                    $address,
                    $bootstrapStack + self::BOOT_STACK_SIZE,
                );
                $top = $bootStack + self::BOOT_STACK_SIZE;
                // Publish the system task at its cold-start priority before letting peers run.
                Exec::atomic(function () use ($boot, $bootAddress): void {
                    $this->exec->setTaskPri($boot, 0);
                    $this->tasks->activate($bootAddress);
                });
                $this->startBootTask($bridge, $bootAddress, $bootstrapStack + self::BOOT_STACK_SIZE, $top);
            } finally {
                $bridge->release();
            }
        } finally {
            try {
                if ($bootStack !== null) {
                    $this->allocations->releaseEntries($this->tasks->takeMemoryEntries($bootAddress));
                }
            } finally {
                $this->tasks->forget($boot);
                $this->allocations->endTask($boot, reclaimUnlisted: false);
                if ($bootStack !== null) {
                    $this->memory->unpin($bootStack);
                }
                $this->memory->release($bootstrapStack);
            }
        }
    }

    /** @return array{int, int} The boot task record and user stack base. */
    private function installBootTask(Task $boot, GuestExec $bridge, int $memoryList, int $bootstrapAddress, int $supervisorTop): array
    {
        if ($memoryList <= 0) {
            throw new \OverflowException('AllocEntry could not allocate the guest boot task');
        }
        $stack = $this->memory->readLong($memoryList + 16);
        $size = $this->memory->readLong($memoryList + 20);
        if ($this->memory->readWord($memoryList + 14) !== 1 || $stack === $memoryList || $size < self::BOOT_TASK_STORAGE_SIZE) {
            throw new \DomainException('AllocEntry returned an invalid boot task memory list');
        }
        $entries = [$memoryList => 24, $stack => $size];
        $this->allocations->adopt($boot, $entries);
        $address = $stack + self::BOOT_TASK_RECORD_OFFSET;
        $top = $stack + self::BOOT_STACK_SIZE;
        try {
            $this->tasks->prepareBootTaskRecord($address, $stack, $top);
            $this->tasks->setSingleTaskBoot($bootstrapAddress);
            try {
                $this->runBootRoutine($bridge, $bootstrapAddress, $supervisorTop, GuestExec::SYS_BASE - GuestExec::ADD_HEAD_OFFSET, [
                    'a0' => $address + GuestTasks::MEMORY_LIST,
                    'a1' => $memoryList,
                    'usp' => $top,
                    'sr' => GuestSupervisor::SUPERVISOR,
                ]);
            } finally {
                $this->tasks->setSingleTaskBoot(null);
            }
            $this->tasks->forget($boot);
            $this->tasks->beginBootRegistration($boot, $address);
            // RemTask can free the guest allocation before its host Fiber unwinds.
            $this->memory->pin($stack);
        } catch (\Throwable $error) {
            $this->tasks->forget($boot);
            $this->tasks->finishBootRegistration();
            foreach (array_keys($entries) as $block) {
                if ($this->allocations->accessibleSize($boot, $block) !== 0) {
                    $this->allocations->release($block);
                }
            }

            throw $error;
        }

        return [$address, $stack];
    }

    private function startBootTask(GuestExec $bridge, int $address, int $supervisorTop, int $userTop): void
    {
        $registers = $this->initialRegisters(
            GuestExec::SYS_BASE - GuestExec::ADD_TASK_OFFSET,
            $supervisorTop,
            GuestExec::BOOT_TASK_REGISTERED_PC,
        ) + ['a1' => $address, 'a6' => GuestExec::SYS_BASE, 'usp' => $userTop, 'sr' => GuestSupervisor::SUPERVISOR];
        try {
            $this->run($bridge, $address, $registers, null, countInitialDispatch: false);
        } finally {
            $this->tasks->finishBootRegistration();
        }
    }

    private function finishBoot(Task $boot): void
    {
        if ($this->bootTask === $boot) {
            $this->bootTask = null;
            // Let the boot task finish unwinding before starting queued binaries.
            Exec::atomic(fn() => $this->exec->wakeForEvent($boot));
        }
    }

    private function runSingleTaskBoot(GuestExec $bridge, int $address, int $stack, bool $hasRomResidents): int
    {
        $stackTop = $stack + self::BOOT_STACK_SIZE;
        $master = $this->guestInterrupts->setMasterEnabled(false);
        $this->tasks->setSingleTaskBoot($address);
        try {
            if ($hasRomResidents) {
                $this->runBootRoutine($bridge, $address, $stackTop, GuestExec::BOOT_INIT_PC, [
                    'd0' => self::SINGLE_TASK_START,
                    'sr' => GuestSupervisor::SUPERVISOR | 7,
                ]);
            }
            $this->modules->markChecksumChanged(GuestExec::SYS_BASE);
            $this->runBootRoutine($bridge, $address, $stackTop, GuestExec::SYS_BASE - GuestExec::SUM_LIBRARY_OFFSET, [
                'a1' => GuestExec::SYS_BASE,
                'sr' => GuestSupervisor::SUPERVISOR | 7,
            ]);
            $this->memory->write($stack, str_repeat("\0", 14) . pack('nNN', 1, 0x10001, self::BOOT_TASK_STORAGE_SIZE));

            return $this->runBootRoutine($bridge, $address, $stackTop, GuestExec::SYS_BASE - GuestExec::ALLOC_ENTRY_OFFSET, [
                'a0' => $stack,
                'sr' => GuestSupervisor::SUPERVISOR | 7,
            ]);
        } finally {
            $this->tasks->setSingleTaskBoot(null);
            $this->guestInterrupts->setMasterEnabled($master);
        }
    }

    /** @param array<string, int> $arguments */
    private function runBootRoutine(GuestExec $bridge, int $address, int $stackTop, int $entry, array $arguments): int
    {
        $registers = $this->initialRegisters($entry, $stackTop) + $arguments;
        $registers['a6'] = GuestExec::SYS_BASE;
        $frame = (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0 && $this->tasks->saveSchedulerFrame($address, $registers);
        return $this->run($bridge, $address, $registers, $frame, countInitialDispatch: false);
    }

    /** Queues a Hunk program. Loading and execution take place in the task's Fiber. */
    public function startHunk(string $binary, string $name, int $priority = 0, int $stackSize = 8192): Task
    {
        if ($this->rebooting) {
            throw new \LogicException('Cannot start a 68k program during machine restart');
        }
        if ($stackSize < 4 || ($stackSize & 1) !== 0) {
            throw new \ValueError('68k stack size must be even and at least four bytes');
        }
        $task = new Task($name, $priority, $this->memory->readLong(GuestExec::TASK_SIG_ALLOC));
        $this->addMachineTask($task, function () use ($binary, $stackSize, $task): void {
            while (($boot = $this->bootTask) !== null && $boot->state !== TaskState::Waiting) {
                $this->exec->waitForEvent($boot);
            }
            $stack = $this->memory->reserve($stackSize);
            $segments = [];
            try {
                $segments = new HunkLoader($binary)->load($this->memory);
                $taskAddress = $this->tasks->addressOf($task);
                if ($taskAddress === 0) {
                    throw new \OverflowException('68k RAM is full while creating the task record');
                }
                $this->tasks->setStackBounds($taskAddress, $stack, $stack + $stackSize);
                $bridge = $this->makeBridge($task, $segments, [...$segments, $stack]);
                try {
                    $registers = $this->initialRegisters($segments[0], $stack + $stackSize);
                    $frame = $this->tasks->saveSchedulerFrame($taskAddress, $registers);
                    $this->exits[$task] = $this->run($bridge, $taskAddress, $registers, $frame);
                } finally {
                    $bridge->release();
                }
            } finally {
                $this->tasks->forget($task);
                $this->allocations->endTask($task, reclaimUnlisted: true);
                foreach ($segments as $address) {
                    $this->memory->release($address);
                }
                $this->memory->release($stack);
                $this->semaphores->collectRetired();
            }
        });

        return $task;
    }

    /** D0 as a signed 32-bit value once the program returns, or null until then. */
    public function exitCode(Task $task): ?int
    {
        return $this->exits[$task] ?? null;
    }

    /** Assert a device interrupt. An idle machine can service it even while every guest is waiting. */
    public function requestInterrupt(int $source): void
    {
        $this->guestInterrupts->request($source);
        $this->scheduleInterruptWorker();
    }

    /** Assert a vectored interrupt on a machine configured for quick interrupts. */
    public function requestQuickInterrupt(int $vector, int $level): void
    {
        $this->guestInterrupts->requestQuick($vector, $level);
        $this->scheduleInterruptWorker();
    }

    private function scheduleInterruptWorker(): void
    {
        $running = $this->exec->findTask();
        if ($this->rebooting || $this->interruptWorker !== null
            || $this->guestInterrupts->pendingInterrupt(0, idle: true) === null
        ) {
            return;
        }
        if ($running !== null && isset($this->runningGuests[$running])) {
            if ($running->state === TaskState::Removed) {
                $next = $this->exec->guestReadyHead();
                if ($next !== null && isset($this->guestTasks[$next])) {
                    return; // Dispatch restores the incoming guest's nesting before delivering interrupts.
                }
            } elseif ($running->state !== TaskState::Waiting) {
                return;
            }
        }
        $worker = new Task('guest interrupt dispatch', priority: 127);
        $this->exec->registerInterruptDispatcher($worker, $this->guestInterrupts->pendingSoftwareOrder(...));
        $this->interruptWorker = $worker;
        $discard = function () use ($worker): void {
            if ($this->interruptWorker === $worker) {
                $this->interruptWorker = null;
            }
        };
        $this->addMachineTask($worker, function () use ($worker, $discard): void {
            try {
                $this->runIdleInterrupts($worker);
            } finally {
                $discard();
            }
        }, $discard);
    }

    private function runIdleInterrupts(Task $worker): void
    {
        if ($this->guestInterrupts->pendingInterrupt(0, idle: true) === null) {
            return;
        }
        $serviceFromIdle = $this->idle || $this->exec->guestReadyHead() === null;
        if ($serviceFromIdle) {
            $this->enterIdle();
        }
        $this->idle = false;
        $address = self::IDLE_TASK;
        $this->memory->write($address, str_repeat("\0", GuestTasks::RECORD_SIZE));
        $this->memory->writeByte($address + 8, 1); // NT_TASK
        new GuestLists($this->memory)->initialise($address + 74); // tc_MemEntry
        $this->tasks->attach($worker, $address, 0);
        $this->tasks->setStackBounds($address, GuestInterrupts::STACK_LOWER, GuestInterrupts::STACK_TOP);
        $bridge = $this->makeBridge($worker, [], []);
        try {
            $idleContext = $serviceFromIdle ? $this->idleDispatchContext : null;
            $registers = array_replace($idleContext ?? [], [
                'pc' => $idleContext === null ? GuestExec::RETURN_PC : $this->memory->bridgeCodeAddress(GuestDispatch::HANDOFF),
                'a7' => GuestInterrupts::STACK_TOP,
                'ssp' => GuestInterrupts::STACK_TOP,
                'sr' => GuestSupervisor::SUPERVISOR,
                'ccr' => 0,
            ]);
            $this->run($bridge, $address, $registers, null);
        } finally {
            try {
                $bridge->release();
            } finally {
                $this->tasks->forget($worker);
                $this->allocations->endTask($worker, reclaimUnlisted: false);
            }
        }
    }

    /**
     * @param list<int> $image
     * @param list<int> $storage
     */
    private function makeBridge(Task $task, array $image, array $storage): GuestExec
    {
        $memory = $this->memory;
        $bridge = new GuestExec(
            $this->exec,
            $this->memory,
            $this->tasks,
            $this->ports,
            $this->semaphores,
            $this->allocations,
            $this->modules,
            $this->pools,
            $this->memoryHandlers,
            $this->guestInterrupts,
            $this->serial,
            $task,
            $storage,
            $image,
            fn(int $address, int $extension): Task => $this->addGuestTask($address, $extension, $image),
            $this->scheduleInterruptWorker(...),
            function (int $port, int $entry) use ($memory): void {
                if ($this->memory === $memory) {
                    $this->runPortCallback($port, $entry);
                }
            },
            $this->latchLaunchEntry(...),
            fn(): int => $this->interpreter?->getRegister('vbr') ?? 0,
            $this->runSubroutine(...),
            fn(Task $owner): ?GuestExec => ($this->guestBridges[$owner] ?? null)?->get(),
            $this->gayleId,
        );
        $this->guestBridges[$task] = \WeakReference::create($bridge);

        return $bridge;
    }

    private function makeNativeBridge(Task $task): GuestExec
    {
        if (!isset($this->nativeBridges[$task])) {
            $this->exec->onTaskExit(function () use ($task): void {
                try {
                    $this->releaseNativeBridge($task);
                } finally {
                    unset($this->nativeBridges[$task]);
                }
            });
        } else {
            $this->releaseNativeBridge($task);
        }
        $bridge = $this->makeBridge($task, [], []);
        $this->nativeBridges[$task] = [
            'bridge' => $bridge,
            'memory' => $this->memory,
            'tasks' => $this->tasks,
            'allocations' => $this->allocations,
        ];

        return $bridge;
    }

    private function releaseNativeBridge(Task $task): void
    {
        $context = $this->nativeBridges[$task] ?? false;
        if ($context === false) {
            return;
        }
        $this->nativeBridges[$task] = false;
        try {
            $context['bridge']->release(reset: $context['memory'] !== $this->memory);
        } finally {
            $context['tasks']->forget($task);
            $context['allocations']->endTask($task, reclaimUnlisted: false);
        }
    }

    private function runPortCallback(int $port, int $entry): void
    {
        $task = $this->exec->findTask();
        if ($task !== null && Exec::active() === $this->exec) {
            $this->invokePortCallback($task, $port, $entry);

            return;
        }

        // A message sent between scheduler runs has no calling task.
        $worker = new Task('68k port callback', 127);
        $record = $this->ports->resolve($port);
        $blocks = array_unique(array_filter([
            $this->memory->blockContaining($port, GuestPorts::PORT_SIZE),
            $this->memory->blockContaining($entry, 2),
        ], static fn(?int $block): bool => $block !== null));
        $memory = $this->memory;
        foreach ($blocks as $block) {
            $memory->pin($block);
        }
        $discard = static function () use ($blocks, $memory): void {
            foreach ($blocks as $block) {
                $memory->unpin($block);
            }
        };
        $this->addMachineTask($worker, function () use ($worker, $port, $entry, $record, $discard): void {
            try {
                if ($record !== null && $this->ports->resolve($port) === $record) {
                    $this->invokePortCallback($worker, $port, $entry);
                }
            } finally {
                $discard();
            }
        }, $discard);
    }

    private function invokePortCallback(Task $task, int $port, int $entry): void
    {
        $memory = $this->memory;
        $stack = $memory->reserve(self::CALLBACK_STACK_SIZE);
        $mask = $task->guestSoftwareInterruptsMasked;
        $waitMask = $task->sigWait;
        $cpu = isset($this->runningGuests[$task]) ? $this->interpreter : null;
        $previousRegisters = $cpu?->snapshot() ?? [];
        try {
            $address = $this->tasks->addressOf($task);
            if ($address === 0) {
                throw new \OverflowException('68k guest RAM is full');
            }
            $bridge = ($this->guestBridges[$task] ?? null)?->get() ?? $this->makeNativeBridge($task);
            $top = $stack + self::CALLBACK_STACK_SIZE;
            $bounds = $memory->read($address + 58, 8);
            $this->tasks->setStackBounds($address, $stack, $top);
            try {
                try {
                    $bridge->invokePortCallback(
                        $this->initialRegisters(GuestExec::RETURN_PC, $top),
                        $port,
                        $entry,
                        fn(array $registers): int => $this->run($bridge, $address, $registers, null),
                    );
                } finally {
                    $memory->write($address + 58, $bounds);
                }
            } catch (GuestReboot $reboot) {
                if ($cpu !== null || isset($this->guestTasks[$task])) {
                    throw $reboot;
                }
                $task->setGuestSoftwareInterruptMask($mask);
                try {
                    try {
                        $this->releaseNativeBridge($task);
                    } finally {
                        $this->restart($task, $reboot);
                    }
                } finally {
                    // The guest restart path's Forbid belongs to the discarded guest context.
                    $this->exec->permit();
                }
            } catch (GuestReset $reset) {
                if ($cpu !== null || $reset->memory !== $memory) {
                    throw $reset;
                }
                $task->setWaitMask($waitMask);
                $task->setGuestSoftwareInterruptMask($mask);
                $this->releaseNativeBridge($task);
            }
        } catch (\Throwable $error) {
            $task->setGuestSoftwareInterruptMask($mask);

            throw $error;
        } finally {
            $memory->release($stack);
            if ($cpu !== null) {
                $task->setGuestSoftwareInterruptMask($mask);
                $cpu->restore($previousRegisters);
            }
        }
    }

    private function discoverGuestPort(int $address): ?MsgPort
    {
        foreach ($this->guestBridges as $task => $reference) {
            if ($task->state === TaskState::Removed) {
                continue;
            }
            $port = $reference->get()?->discoverRawPort($address);
            if ($port !== null) {
                return $port;
            }
        }

        return null;
    }

    /**
     * @param array{task: int, a0: int, a1: int, d0: int, canonical: bool}|null $ready
     * @param array<string, int>|null $idleContext
     * @return \Closure(): void Restores a prior dispatch handoff if the switch is cancelled.
     */
    private function latchLaunchEntry(int $entry, ?int $base = null, ?array $ready = null, ?array $idleContext = null): \Closure
    {
        $machine = \WeakReference::create($this);
        $memory = \WeakReference::create($this->memory);
        $wasIdle = $this->idle;
        $previousIdleContext = $this->idleDispatchContext;
        $this->idleDispatchContext = $idleContext;
        if ($idleContext !== null) {
            $this->idle = true;
        }
        $previous = $this->exec->bindGuestDispatch(static function (Task $task) use ($machine, $memory, $entry, $base, $ready, $idleContext): bool {
            $owner = $machine->get();
            if ($owner === null || $owner->memory !== $memory->get()) {
                return true;
            }
            if ($task === $owner->interruptWorker) {
                return false;
            }
            if ($idleContext !== null) {
                $owner->idle = false;
                $owner->idleDispatchContext = null;
            }
            $live = null;
            if ($ready !== null && $owner->tasks->mappedTask($ready['task']) === $task) {
                if ($ready['canonical']) {
                    $owner->tasks->acknowledgeReadyUnlink($ready['task']);
                }
                $live = ['a0' => $ready['a0'], 'a1' => $ready['a1'], 'd0' => $ready['d0']];
            }
            if (isset($owner->guestTasks[$task])) {
                $owner->dispatchLaunchEntries[$task] = ['entry' => $entry, 'base' => $base, 'ready' => $live];
            }

            return true;
        });

        return function () use ($previous, $wasIdle, $previousIdleContext): void {
            $this->idle = $wasIdle;
            $this->idleDispatchContext = $previousIdleContext;
            $this->exec->bindGuestDispatch($previous);
        };
    }

    /**
     * A null entry resumes a call whose return address is already on the stack.
     * @param array<string, int> $registers
     * @return array<string, int>
     */
    private function runSubroutine(GuestExec $bridge, ?int $entry, array $registers, bool $stopAtSwitchReturn = false): array
    {
        $cpu = $this->interpreter ?? throw new \LogicException('A 68k subroutine requires an active interpreter');
        $address = $this->tasks->addressOf($this->exec->running());
        if ($entry !== null) {
            $registers['a7'] = ($registers['a7'] ?? 0) - 4;
            $this->memory->writeLong($registers['a7'], GuestExec::RETURN_PC);
            $registers['pc'] = $entry;
        }
        $this->runContext($cpu, $bridge, $address, $registers, stopAtSwitchReturn: $stopAtSwitchReturn);

        return $registers;
    }

    /** @param list<int> $inheritedImage */
    private function addGuestTask(int $address, int $extension, array $inheritedImage): Task
    {
        $record = $this->requireBlock($address, GuestTasks::RECORD_SIZE);
        $lower = $this->memory->readLong($address + 58);
        $upper = $this->memory->readLong($address + 62);
        $sp = $this->memory->readLong($address + 54);
        $finalSlot = $sp + GuestTasks::SAVED_FRAME_SIZE;
        if ($sp < $lower || $finalSlot + 4 > $upper) {
            throw new \DomainException('AddTask needs the initial frame within the supplied stack bounds');
        }
        $stack = $this->requireBlock($lower, $upper - $lower);
        $boot = $this->bootTask;
        if ($boot !== null && $this->tasks->isBootRegistration($address)) {
            $this->queueBootTask($boot, $address, $extension);

            return $boot;
        }
        $entry = $this->memory->readLong($sp);
        $final = $this->memory->readLong($finalSlot);
        $image = $inheritedImage;
        if (!$this->memory->isRomRange($entry, 2)) {
            $image[] = $this->requireBlock($entry, 2);
        }
        if ($final !== 0 && $final !== GuestExec::DEFAULT_TASK_EXIT_PC && !$this->memory->isRomRange($final, 2)) {
            $image[] = $this->requireBlock($final, 2);
        }
        $name = $this->memory->readLong($address + 10);
        $storage = [...$image, $record, $stack];
        if ($name !== 0 && !$this->memory->isRomRange($name, 1)) {
            $storage[] = $this->requireBlock($name, 1);
        }
        $stockExtension = false;
        if ($extension !== 0) {
            $block = $this->requireBlock($extension, GuestTasks::EXTENSION_SIZE);
            $storage[] = $block;
            $stockExtension = $block === $extension - 4
                && $this->allocations->accessibleSize($this->exec->running(), $block) === GuestTasks::EXTENSION_SIZE + 4;
        }
        $blocks = array_values(array_unique($storage, SORT_NUMERIC));
        $priority = $this->memory->readByte($address + 9);
        $task = new Task(
            $name === 0 ? null : $this->memory->readString($name),
            $priority < 128 ? $priority : $priority - 256,
            $this->memory->readLong($address + 18),
        );
        $entries = $this->tasks->memoryEntries($address);
        $releaseExtension = $stockExtension ? fn() => $this->allocations->release($extension - 4) : null;
        $this->tasks->attach($task, $address, $extension, $releaseExtension);
        try {
            $this->allocations->adopt($task, $entries);
        } catch (\Throwable $error) {
            $this->tasks->forget($task);

            throw $error;
        }
        foreach ($blocks as $block) {
            $this->memory->pin($block);
        }
        if ($stockExtension) {
            $this->allocations->share($extension - 4);
        }
        $discard = function () use ($task, $address, $blocks): void {
            try {
                $this->allocations->releaseEntries($this->tasks->takeMemoryEntries($address));
            } finally {
                $this->tasks->forget($task);
                $this->allocations->endTask($task, reclaimUnlisted: false);
                foreach ($blocks as $block) {
                    $this->memory->unpin($block);
                }
                $this->semaphores->collectRetired();
            }
        };
        $registers = ['pc' => $entry, 'a7' => $finalSlot];
        $this->addMachineTask($task, function () use ($task, $address, $registers, $image, $blocks, $discard): void {
            $bridge = $this->makeBridge($task, $image, $blocks);
            try {
                $this->exits[$task] = $this->run($bridge, $address, $registers, true);
            } finally {
                try {
                    $bridge->release();
                } finally {
                    $discard();
                }
            }
        }, $discard);

        return $task;
    }

    private function queueBootTask(Task $boot, int $address, int $extension): void
    {
        $releaseExtension = null;
        if ($extension !== 0) {
            $block = $this->requireBlock($extension, GuestTasks::EXTENSION_SIZE);
            if ($block === $extension - 4 && $this->allocations->accessibleSize($boot, $block) === GuestTasks::EXTENSION_SIZE + 4) {
                $this->allocations->share($block);
                $releaseExtension = fn() => $this->allocations->release($block);
            }
        }
        $boot->restoreGuestSignalState($this->memory->readLong($address + 18), 0, 0, 0, false);
        $this->tasks->attach($boot, $address, $extension, $releaseExtension);
        $this->tasks->queueBootTask($boot, $address);
    }

    private function requireBlock(int $address, int $length): int
    {
        return $this->memory->blockContaining($address, $length)
            ?? throw new \DomainException(sprintf('AddTask refers to unallocated guest storage at $%08X', $address));
    }

    /** @return array<string, int> */
    private function initialRegisters(int $entry, int $sp, ?int $final = null): array
    {
        $sp -= 4;
        $this->memory->writeLong($sp, $final ?? GuestExec::RETURN_PC);

        return ['pc' => $entry, 'a7' => $sp];
    }

    /** @param array<string, int> $registers */
    private function run(GuestExec $bridge, int $taskAddress, array $registers, ?bool $frame, bool $countInitialDispatch = true): int
    {
        $task = $this->exec->running();
        if ($this->interpreter === null) {
            // Handler closures retain their interpreter. Reclaim discarded engines before compiling another table.
            gc_collect_cycles();
            $this->interpreter = new Interpreter($this->memory, privilegedStatusReads: $this->quickInterrupts);
        }
        $alreadyRunning = isset($this->runningGuests[$task]);
        $this->runningGuests[$task] = true;
        try {
            return $this->runContext($this->interpreter, $bridge, $taskAddress, $registers, $frame, countInitialDispatch: $countInitialDispatch);
        } catch (GuestColdCapture $capture) {
            $registers = $this->initialRegisters($capture->entry, GuestInterrupts::STACK_TOP, GuestExec::COLD_CAPTURE_RETURN_PC);
            $registers['d0'] = $registers['a0'] = $capture->entry;
            $registers['a5'] = GuestExec::COLD_CAPTURE_RETURN_PC;
            $registers['a6'] = $capture->execBase;
            $registers['sr'] = GuestSupervisor::SUPERVISOR | 7;

            return $this->executeLoop($this->interpreter, $bridge, $taskAddress, $registers);
        } finally {
            if (!$alreadyRunning) {
                unset($this->runningGuests[$task]);
            }
        }
    }

    /** @param array<string, int> $registers */
    private function runContext(
        Interpreter $cpu,
        GuestExec $bridge,
        int $taskAddress,
        array &$registers,
        ?bool $initialFrame = null,
        bool $stopAtSwitchReturn = false,
        bool $countInitialDispatch = true,
    ): int {
        $task = $this->exec->running();
        $frame = $initialFrame ?? false;
        $launchContext = null;
        $previous = $task->bindGuestException(function (bool $launch) use ($cpu, $bridge, $task, $taskAddress, &$registers, &$frame, &$launchContext): bool {
            return $this->runGuestException($cpu, $bridge, $task, $taskAddress, $registers, $launch && $frame, $launchContext);
        });
        $countDispatch = $countInitialDispatch;
        $previousSwitch = $task->bindGuestSwitch(function (bool $launch, bool $switchVectorEntered) use ($cpu, $bridge, $task, $taskAddress, &$registers, &$frame, &$countDispatch, &$launchContext): ?\Closure {
            if (!$launch) {
                return $this->switchOutGuest($cpu, $bridge, $task, $taskAddress, $registers, $frame, $switchVectorEntered);
            }
            foreach ($this->launchReturnSlots[$task] ?? [] as $slot => $return) {
                $this->memory->writeLong($slot, $return);
            }
            $launch = $this->dispatchLaunchEntries[$task] ?? [
                'entry' => $this->memory->readLong(GuestExec::LAUNCH_POINT), 'base' => null, 'ready' => null,
            ];
            unset($this->dispatchLaunchEntries[$task]);
            if ($countDispatch && $taskAddress !== self::IDLE_TASK) {
                $bridge->restoreTaskNesting($taskAddress);
                if ($launch['base'] !== GuestExec::SYS_BASE) {
                    $bridge->recordDispatch();
                }
                if ($launch['base'] !== null) {
                    $selected = $registers;
                    $bridge->enterDispatchBookkeeping($selected, $taskAddress, $launch['base']);
                    $this->executeLoop($cpu, $bridge, $taskAddress, $selected);
                }
            }
            $countDispatch = true;
            $launchContext = null;
            return $this->launchGuest(
                $cpu, $bridge, $task, $taskAddress, $registers, $frame, $launch['entry'],
                $launch['base'] ?? GuestExec::SYS_BASE, $launchContext, $launch['ready'],
            );
        });
        try {
            if ($initialFrame !== null) {
                $task->launchGuest();
            }

            return $this->executeLoop($cpu, $bridge, $taskAddress, $registers, stopAtSwitchReturn: $stopAtSwitchReturn);
        } finally {
            $task->bindGuestSwitch($previousSwitch);
            $task->bindGuestException($previous);
        }
    }

    /**
     * @param array<string, int> $registers
     * @return \Closure(): void Restores the outgoing context if the switch is cancelled.
     */
    private function switchOutGuest(
        Interpreter $cpu,
        GuestExec $bridge,
        Task $task,
        int $address,
        array &$registers,
        bool &$frame,
        bool $switchVectorEntered,
    ): \Closure {
        $supervisor = (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0;
        if (!$switchVectorEntered) {
            $bridge->runPatchedSwitch($registers, function (array $patched) use ($cpu, $bridge, $address): array {
                $this->executeLoop($cpu, $bridge, $address, $patched, stopAtSwitchReturn: true);

                return $patched;
            });
        }
        $prepared = $supervisor ? null : $bridge->takePreparedSwitchFrame();
        $cancel = $bridge->beginTaskSwitch($address, guestPublishesState: $prepared !== null);
        try {
            if ($prepared !== null) {
                $publication = $registers;
                $bridge->enterPreparedSwitchPublication($publication, $prepared);
                $this->executeLoop($cpu, $bridge, $address, $publication);
                $frame = true;
                $launchEntry = $publication['a4'] ?? GuestExec::LAUNCH_PC;
            } else {
                $launchEntry = $this->memory->readLong(GuestExec::LAUNCH_POINT);
                if (!$supervisor) {
                    $frame = $this->tasks->saveSchedulerFrame($address, $registers);
                    $hook = $this->invokeTaskHook($cpu, $bridge, $address, $registers, $frame);
                    $launchEntry = $hook['a4'] ?? $launchEntry;
                }
            }
            if ($task->state === TaskState::Waiting) {
                $this->scheduleInterruptWorker();
                if ($task === $this->bootTask) {
                    Exec::atomic(fn() => $this->exec->wakeForEvent($task));
                }
            }
            if (isset($this->launchReturnSlots[$task])) {
                $slots = $this->launchReturnSlots[$task];
                foreach ($slots as $slot => $_) {
                    $slots[$slot] = $this->memory->readLong($slot);
                }
                $this->launchReturnSlots[$task] = $slots;
            }
            $cancelLaunch = $this->latchLaunchEntry($launchEntry);
        } catch (\Throwable $error) {
            $cancel();

            throw $error;
        }

        return static function () use ($cancel, $cancelLaunch): void {
            $cancelLaunch();
            $cancel();
        };
    }

    /**
     * @param array<string, int> $registers
     * @param array{a0: int, a1: int, d0: int}|null $ready
     * @return array<string, int>|null
     */
    private function invokeTaskHook(
        Interpreter $cpu,
        GuestExec $bridge,
        int $task,
        array $registers,
        bool $frame,
        ?int $launchFlags = null,
        ?int $launchEntry = null,
        int $dispatchBase = GuestExec::SYS_BASE,
        ?array $ready = null,
    ): ?array {
        $hook = $this->tasks->schedulerHook($task, $launchFlags !== null);
        if ($hook === 0) {
            return null;
        }
        if (!$frame) {
            throw new \DomainException('The task stack has no room for the saved frame required by its hook');
        }
        $callback = $registers;
        $bridge->enterTaskHook($callback, $hook, $task, $launchFlags, $dispatchBase, $ready);
        if ($launchEntry !== null) {
            $callback['a4'] = $launchEntry;
        }
        if ($launchFlags === null) {
            $callback['a7'] = ($callback['a7'] ?? 0) - 4;
            $this->memory->writeLong($callback['a7'], GuestExec::RETURN_PC);
        } else {
            $callback['a7'] = ($callback['a7'] ?? 0) - 8;
            $this->memory->write($callback['a7'], pack('NN', GuestExec::TASK_LAUNCH_HOOK_RETURN_PC, GuestExec::TASK_LAUNCH_OPTIONS_RETURN_PC));
        }
        $this->executeLoop($cpu, $bridge, $task, $callback);

        return $callback;
    }

    /**
     * @param array<string, int> $registers
     * @param array<string, int>|null $launchContext Live supervisor registers from the launch hook or task exception.
     * @param array{a0: int, a1: int, d0: int}|null $ready
     * @return (\Closure(): void)|null
     */
    private function launchGuest(
        Interpreter $cpu,
        GuestExec $bridge,
        Task $task,
        int $address,
        array &$registers,
        bool $frame,
        int $entry,
        int $dispatchBase,
        ?array &$launchContext,
        ?array $ready,
    ): ?\Closure {
        if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0) {
            return null;
        }
        $flags = $this->memory->readByte($address + GuestTasks::FLAGS) & GuestTasks::LAUNCH_HOOK;
        if ($task->exceptionPending) {
            $flags |= GuestTasks::EXCEPTION_PENDING;
        }
        $launchContext = $this->invokeTaskHook($cpu, $bridge, $address, $registers, $frame, $flags, $entry, $dispatchBase, $ready);
        if (!$frame) {
            return null;
        }
        $options = ($launchContext['d0'] ?? $flags) & 0xFF;
        $deliverException = ($options & GuestTasks::EXCEPTION_PENDING) !== 0;
        $hasLaunchOptions = $flags !== 0;
        if ($launchContext === null && ($entry !== GuestExec::LAUNCH_PC || $hasLaunchOptions)) {
            $launchContext = $registers;
            $bridge->enterTaskLaunch($launchContext, $entry, $address, $flags, $dispatchBase, $ready);
            if ($hasLaunchOptions) {
                $launchContext['a7'] = ($launchContext['a7'] ?? 0) - 4;
                $this->memory->writeLong($launchContext['a7'], GuestExec::TASK_LAUNCH_OPTIONS_RETURN_PC);
            }
        }
        $this->tasks->restoreSchedulerFrame($address, $this->tasks->stackPointer($address), $registers);
        return function () use ($cpu, $bridge, $task, $address, &$registers, &$launchContext, $deliverException, $hasLaunchOptions): void {
            if ($deliverException) {
                $task->runException(forceGuest: true, guestLaunch: true);
            } elseif ($task->exceptionPending) {
                $task->deferGuestException();
            }
            $target = $launchContext['a4'] ?? GuestExec::LAUNCH_PC;
            if ($launchContext === null || (!$hasLaunchOptions && $target === GuestExec::LAUNCH_PC)) {
                return;
            }
            $callback = $launchContext;
            if ($hasLaunchOptions) {
                $stack = $callback['a7'] ?? 0;
                $callback['pc'] = $this->memory->readLong($stack);
                $callback['a7'] = $stack + 4;
            } else {
                $callback['a5'] = $this->tasks->stackPointer($address);
                $callback['pc'] = $target;
            }
            Exec::atomic(function () use ($cpu, $bridge, $address, &$callback): void {
                $this->executeLoop($cpu, $bridge, $address, $callback, launchPatch: true);
            });
            $registers = $callback;
        };
    }

    /**
     * @param array<string, int> $registers
     * @param array<string, int>|null $launchContext
     */
    private function runGuestException(
        Interpreter $cpu,
        GuestExec $bridge,
        Task $task,
        int $address,
        array &$registers,
        bool $savedFrame,
        ?array &$launchContext,
    ): bool {
        $handled = true;
        while ($task->exceptionPending) {
            $fromLaunch = $savedFrame && $launchContext !== null;
            $callback = ($savedFrame ? $launchContext : null) ?? $registers;
            $userStack = (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0
                ? ($registers['usp'] ?? 0)
                : ($registers['a7'] ?? 0);
            $bridge->selectTaskException($callback, $address, $fromLaunch);
            $this->executeLoop($cpu, $bridge, $address, $callback);
            if (($callback['d1'] ?? 0) === 0) {
                if ($savedFrame && $launchContext !== null) {
                    $launchContext = $callback;
                }
                $handled = false;

                break;
            }
            if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0) {
                $savedFrame = false;
            }
            $bridge->enterTaskException(
                $callback,
                $savedFrame || (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) !== 0,
                $userStack,
            );
            $slot = $savedFrame ? ($launchContext['a7'] ?? null) : null;
            if ($slot !== null) {
                $slots = $this->launchReturnSlots[$task] ?? [];
                $slots[$slot] = $this->memory->readLong($slot);
                $this->launchReturnSlots[$task] = $slots;
            }
            try {
                $this->runContext($cpu, $bridge, $address, $callback);
            } finally {
                if ($slot !== null) {
                    $slots = $this->launchReturnSlots[$task];
                    unset($slots[$slot]);
                    if ($slots === []) {
                        unset($this->launchReturnSlots[$task]);
                    } else {
                        $this->launchReturnSlots[$task] = $slots;
                    }
                }
            }
            if ($savedFrame) {
                $registers['ssp'] = $callback['a7'] ?? ($registers['ssp'] ?? 0);
                $this->tasks->restoreSchedulerFrame($address, $this->tasks->stackPointer($address), $registers);
                $launchContext = $callback;
            }
        }
        $this->tasks->activate($address);

        return $handled;
    }

    /** @param array<string, int> $registers */
    private function executeLoop(
        Interpreter $cpu,
        GuestExec $bridge,
        int $taskAddress,
        array &$registers,
        bool $stopAtSwitchReturn = false,
        bool $launchPatch = false,
    ): int {
        while (true) {
            $bridge->interruptBoundary($registers);
            $cpu->restore($registers);
            $this->tasks->activate($taskAddress, publishCurrentTask: $taskAddress !== self::IDLE_TASK);
            $this->ports->refreshPublicList($this->exec->ports);
            $this->ports->refreshNativeQueues();
            $this->semaphores->refresh();
            $entry = $bridge->takeExceptionEntry();
            $traced = $cpu->runBatch(
                $entry === null ? $this->instructionsPerBatch : 1,
                $bridge->signalRescheduleReturnCheck(),
            );
            $this->tasks->readSignalMasks();
            $bridge->readSemaphoreRecords();
            $bridge->readTaskNesting();
            $returnedFrame = $cpu->exceptionReturnFrame();
            // Exec calls and checkpoints may switch Fibers and let a peer use the interpreter.
            $registers = $cpu->snapshot();
            if ($returnedFrame !== null) {
                $bridge->completeGuestExceptionReturn($returnedFrame, $registers);
            }
            $bridge->completeSignalRescheduleReturns($registers);
            if ($stopAtSwitchReturn && $returnedFrame !== null && $bridge->isSwitchPatchFrame($returnedFrame)) {
                return 0;
            }
            if ($launchPatch && $returnedFrame !== null && (($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0) {
                return 0;
            }
            $exception = $cpu->exceptionVector();
            if ($entry !== null && $cpu->failedOpcodeFetch()) {
                $bridge->handleExceptionFetchFault($registers, $entry);
            } elseif ($exception !== null) {
                $bridge->enterCpuException($registers, $exception, $cpu->busFaultPrefix(), traceAfter: $traced);
            }
            $pc = $registers['pc'] ?? 0;
            if (!$traced && $returnedFrame === null && ($pc === GuestExec::RETURN_PC || $pc === GuestExec::DEFAULT_TASK_EXIT_PC)) {
                if ($stopAtSwitchReturn || $launchPatch) {
                    throw new \DomainException('The scheduler patch must return through the saved task frame');
                }
                $d0 = $cpu->getRegister('d0');
                $value = $d0 < 0x80000000 ? $d0 : $d0 - 0x100000000;
                if ($pc === GuestExec::RETURN_PC) {
                    return $value;
                }

                $this->exits[$this->exec->running()] = $value;
            }
            if (!$traced && $pc !== GuestExec::RETURN_PC && $this->memory->isHostCallPc($pc)) {
                $bridgeOffset = $this->memory->bridgeCallOffset($pc);
                if ($bridgeOffset === null) {
                    $bridge->call($pc - GuestExec::RETURN_PC, $registers);
                } else {
                    $bridge->callBridgeCode($bridgeOffset, $registers);
                }
                if ($launchPatch && $pc === GuestExec::LAUNCH_PC) {
                    return 0;
                }
                $cpu->restore($registers);
                $this->tasks->activate($taskAddress, publishCurrentTask: $taskAddress !== self::IDLE_TASK);
                $this->semaphores->refresh();
                $exception = null;
                $stubReturnFrame = null;
                if ($cpu->getPC() === $pc) {
                    $traced = $cpu->step();
                    $this->tasks->readSignalMasks();
                    $bridge->readTaskNesting();
                    $exception = $cpu->exceptionVector();
                    $stubReturnFrame = $cpu->exceptionReturnFrame();
                }
                $registers = $cpu->snapshot();
                if ($stubReturnFrame !== null) {
                    $bridge->completeGuestExceptionReturn($stubReturnFrame, $registers);
                }
                $bridge->completeSignalRescheduleReturns($registers);
                if ($exception !== null) {
                    $bridge->enterCpuException($registers, $exception, $cpu->busFaultPrefix(), traceAfter: $traced);
                }
            }
            // Supervisor's bridge return only unwinds the host's extra return
            // slot. Trace the first guest instruction after that continuation.
            if ($traced && $exception === null && $pc !== GuestExec::SUPERVISOR_RETURN_PC) {
                $bridge->trace($registers);
            }
            $bridge->interruptBoundary($registers);
            if ((($registers['sr'] ?? 0) & GuestSupervisor::SUPERVISOR) === 0
                && !$bridge->isSchedulingThroughSupervisor($registers['pc'] ?? 0)
                && $this->guestInterrupts->masterEnabled()
            ) {
                Exec::checkpoint();
            }
        }
    }
}
