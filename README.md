<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# PHPExec

The AmigaOS 3.1 kernel, `exec.library`, reimplemented in PHP 8.5.

Tasks, signals, message ports, semaphores, software interrupts, libraries, devices and I/O requests work
the way exec defines them, but as ordinary PHP objects instead of structures at fixed addresses. Tasks are
PHP fibers under a preemptive, priority-based scheduler with time slicing. Even a task stuck in a tight loop
has to share the CPU, as long as its code is loaded through the preemptive loader (see Preemption).

It is a hobby project: a faithful model of exec's behaviour, not an emulator and not a way to run Amiga software.

## Requirements

- PHP 8.5, 64-bit
- Composer

## Installation

The package isn't on Packagist. Clone the repository and install its dependencies:

```sh
git clone https://github.com/IntuitionAmiga/PHPExec.git
cd PHPExec
composer install
```

To use it from another project, add the clone as a Composer `path` repository and run
`composer require intuitionamiga/phpexec:@dev`.

## A first program

```php
require 'vendor/autoload.php';

use PHPExec\Exec;
use PHPExec\Task;

$exec = new Exec();
$bit = -1;

$waiter = $exec->addTask(new Task('waiter'), function () use ($exec, &$bit): void {
    $bit = $exec->allocSignal();           // a free signal bit of its own
    $exec->wait(1 << $bit);                // sleeps until that bit is signalled
    echo "woken by signal {$bit}\n";
});

$exec->addTask(new Task('waker', -1), function () use ($exec, $waiter, &$bit): void {
    $exec->signal($waiter, 1 << $bit);     // the waiter outranks us, so it runs at once
    echo "back in the waker\n";
});

$exec->run();       // dispatches tasks until none is ready
$exec->shutdown();  // removes anything left
```

`examples/ports.php` is a fuller example: a server task publishes a message port by name and a client
finds it, sends jobs and waits for the replies. Run it with `php examples/ports.php`.

## The API

Most of it hangs off one `Exec` object. Function names follow exec's, in camel case; `run`, `shutdown` and
`addResident` are additions with no exec function behind them.

| Where | What |
|---|---|
| `$exec` | `addTask`, `remTask`, `findTask`, `setTaskPri`, `wait`, `signal`, `allocSignal`, `freeSignal`, `setSignal`, `setExcept`, `forbid`, `permit`, `run`, `shutdown` |
| `Exec` | `checkpoint`, a preemption point (static) |
| `$exec->ports` | `putMsg`, `getMsg`, `replyMsg`, `waitPort`, `addPort`, `remPort`, `findPort`, `createMsgPort`, `deleteMsgPort` |
| `$exec->semaphores` | `obtainSemaphore`, `obtainSemaphoreShared`, `obtainSemaphoreList`, `releaseSemaphore`, `releaseSemaphoreList`, `attemptSemaphore`, `attemptSemaphoreShared`, `addSemaphore`, `remSemaphore`, `findSemaphore`, `procure`, `vacate` |
| `$exec->interrupts` | `cause` |
| `$exec->libraries` | `addLibrary`, `remLibrary`, `openLibrary`, `oldOpenLibrary`, `closeLibrary` |
| `$exec->devices` | `addDevice`, `remDevice`, `openDevice`, `closeDevice`, `doIO`, `sendIO`, `checkIO`, `waitIO`, `abortIO`, `createIORequest` |
| `$exec->resources` | `addResource`, `remResource`, `openResource` |
| `$exec->residents` | `addResident`, `findResident`, `initResident`, `initCode` |
| `NodeList` | `insert`, `addHead`, `addTail`, `remove`, `remHead`, `remTail`, `enqueue`, `findName`: exec's lists |
| `RawDoFmt` | `format`, exec's formatter (static) |
| `PreemptiveLoader` | `register`, see Preemption (static) |

`new SignalSemaphore()` is InitSemaphore().

Messages carry data by extending `Message` (or `IORequest`). Libraries and devices are classes extending
`Library` or `Device`, whose open, close and expunge methods follow exec's protocol unless you override them.

[`docs/PORTING.md`](docs/PORTING.md) lists every exec 3.1 function: what it maps to, or why it was left out.

## Preemption

PHP can't switch fibers from a signal handler or a timer, so tasks are preempted at preemption points. These
are the calls that wait, and the calls that reschedule:

- `addTask`, `remTask`, `setTaskPri` and `cause`
- `signal`, and anything that signals a task: `putMsg` and `replyMsg` to a signalling port, semaphore releases,
  `procure` and `vacate`
- the last `permit`, including the one that ends each of `openLibrary`, `closeLibrary`, `remLibrary`,
  `openDevice`, `closeDevice` and `remDevice`
- `Exec::checkpoint()`

Calls such as `forbid`, `getMsg`, `allocSignal` or `attemptSemaphore` never switch. To make loops in your own
code preemptible too, keep task code in classes under a namespace of your choice, autoloaded by Composer, and
register the loader straight after Composer's autoloader:

```php
require 'vendor/autoload.php';

PHPExec\PreemptiveLoader::register(['App\\Tasks\\']);

$exec = new PHPExec\Exec(quantum: 20_000_000);   // 20 ms time slices (the default is 80 ms)
$exec->addTask(new PHPExec\Task('cruncher'), new App\Tasks\Cruncher()->run(...));
```

The loader inserts a call to `Exec::checkpoint()` at the top of every function body and every `for`,
`foreach`, `while` and `do` body in those classes, and caches the result in a directory that belongs to you and
that no one else can write to. Line numbers don't change, so the line in an error message is right, but the
file it names is the cached copy; `__DIR__` and `__FILE__` still give the original path.

At a preemption point, a task gives way to a ready task of higher priority, or to the next ready task of its
own priority once its quantum is used up, much as exec does on a timer interrupt. Under `forbid()` nothing
switches until the last `permit()`, unless the task waits, which breaks the Forbid until it runs again.

Code that isn't loaded this way (PHP's own functions, vendor packages, closures in other files), the body of
an arrow function and a loop made with `goto` can't be interrupted part way through; the task is preempted at
its next preemption point after that code.

## Differences from exec

- There is no memory allocator. PHP manages memory, object references play the part of pointers, and tasks
  share objects through exec's public lists of ports, semaphores, libraries, devices and resources.
- Nothing is interrupted asynchronously, so `Disable()`/`Enable()` and the hardware and CPU calls are not
  ported. `forbid()` is what holds off preemption.
- Mistakes that would corrupt memory on an Amiga throw an exception instead: sending or replying a message
  that is still on a port, releasing someone else's lock, `permit()` without `forbid()`, and so on.
- When a task is removed before it ends, its `finally` blocks run at once, as that task. They can't wait:
  that throws.
- Call `shutdown()` before dropping an `Exec`. PHP frees an `Exec` through its cycle collector, at a time of
  its own choosing, so don't rely on that for tidying up.

## Roadmap

Exec is the first layer.

The long-term aim is the rest of AmigaOS 3.1 on top of it, written the same way: each library reimplemented from its documented behaviour as idiomatic PHP, for programs written in PHP.

Running Amiga binaries is not a goal; that needs a 68k emulator. (Though my good friend Karl wrote https://github.com/0xABADCAFE/68PHPhousand so you never know!)

1. `utility.library`: tag lists, hooks and date functions.
2. `timer.device`, on the existing device support and `Clock`.
3. `dos.library`: processes built on tasks, files and locks on a host directory, the CLI, environment variables
   and assigns.
4. `graphics.library`, drawing into a frame buffer that can be shown as an image, in a terminal or in a browser.
5. `layers.library`, then `intuition.library`: windows, screens, gadgets, and IDCMP messages through exec's ports.
6. `console.device` and a Shell.
7. Later: Workbench, `gadtools.library`, `asl.library` and `icon.library`.

## Development

```sh
vendor/bin/phpunit                  # the test suite
vendor/bin/phpstan analyse          # static analysis at the strictest level
vendor/bin/php-cs-fixer fix         # formatting (PER-CS)
```

The code is written test-first. The tests in `tests/` double as worked examples, one behaviour per test.

## Licence

GNU Affero General Public License v3.0 or later. See [`LICENSE.txt`](LICENSE.txt).

AmigaOS is a trademark of its respective owners. This project is not affiliated with or endorsed by them,
and contains no Amiga code.
