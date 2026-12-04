<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\M68k;

use PHPExec\Message;
use PHPExec\MessageState;
use PHPExec\MsgPort;
use PHPExec\PortAction;
use PHPExec\Ports;

/**
 * @internal Port and message addresses shared by all tasks on one guest machine.
 * @phpstan-import-type PortNotification from MsgPort
 */
final class GuestPorts
{
    public const int PORT_SIZE = 34;
    public const int PUBLIC_LIST = GuestExec::SYS_BASE + 0x188;
    public const int LIST_OFFSET = 20;
    public const int FLAGS_OFFSET = 14;
    public const int SIGNAL_BIT_OFFSET = 15;
    public const int SIGNAL_TARGET_OFFSET = 16;

    private readonly GuestLists $lists;
    /** @var \WeakMap<MsgPort, int> */
    private readonly \WeakMap $addresses;
    /** @var array<int, MsgPort> */
    private array $ports = [];
    /** @var array<int, array{references: int, name: string|null, nameBlock: int}> */
    private array $nativeViews = [];
    /** @var array<int, true> */
    private array $publicViews = [];
    /** @var array<int, MsgPort> In list order. */
    private array $publicNodes = [];
    /** @var array<int, list<int>> Native port addresses to their projected queue entries. */
    private array $nativeQueues = [];
    /** @var array<int, Message&GuestMessageRecord> */
    private array $messages = [];
    /** @var array<int, array{length: int, cancel: (\Closure(): void)|null}> */
    private array $storedMessages = [];
    /** @var \WeakMap<Message, int> */
    private readonly \WeakMap $nativeAddresses;
    /** @var array<int, \WeakReference<Message>> */
    private array $nativeMessages = [];
    /** @var array<int, array<int, true>> */
    private array $nativeReplyViews = [];
    /** @var array<int, int> */
    private array $nativeHolders = [];
    /** @var array<int, int> The last enqueue published for each native message. */
    private array $nativeRevisions = [];

    /** @param (\Closure(int): (?MsgPort))|null $discoverRawPort */
    public function __construct(
        private readonly Memory $memory,
        private readonly ?\Closure $discoverRawPort = null,
    ) {
        $this->lists = new GuestLists($memory);
        $this->addresses = new \WeakMap();
        $this->nativeAddresses = new \WeakMap();
        $this->lists->initialise(self::PUBLIC_LIST);
        $this->memory->writeByte(self::PUBLIC_LIST + 12, 4); // NT_MSGPORT
    }

    public function publishLinked(Ports $registry, int $address): void
    {
        $port = $this->resolveOrDiscover($address);
        if ($port === null || $registry->isPublic($port)) {
            return;
        }
        $previous = $this->memory->readLong($address + 4);
        $predecessor = $this->publicNodes[$previous] ?? null;
        if ($previous !== self::PUBLIC_LIST && $predecessor === null) {
            return;
        }
        $name = $this->memory->readLong($address + 10);
        try {
            $port->name = $name === 0 ? null : $this->memory->readString($name);
        } catch (BusFault|\DomainException) {
            $port->name = null;
        }
        $priority = $this->memory->readByte($address + 9);
        $port->priority = $priority < 128 ? $priority : $priority - 256;
        $registry->insertPublicPort($port, $predecessor);
        $this->refreshPublicList($registry, alreadyLinked: true);
    }

    public function refreshPublicList(Ports $registry, bool $alreadyLinked = false): void
    {
        foreach (array_keys($this->publicViews) as $address) {
            $port = $this->ports[$address] ?? throw new \LogicException('Public port view has no registered port');
            if (!$registry->isPublic($port)) {
                unset($this->publicViews[$address]);
                $this->releaseViews([$address => true]);
            }
        }
        $nodes = [];
        foreach ($registry->publicPorts() as $port) {
            $address = $this->addressOf($port, $this->publicViews);
            if ($address !== 0) {
                $nodes[$address] = $port;
            }
        }
        if ($nodes === $this->publicNodes) {
            return;
        }
        if (!$alreadyLinked) {
            $this->lists->initialise(self::PUBLIC_LIST);
            foreach (array_keys($nodes) as $address) {
                $this->lists->addTail(self::PUBLIC_LIST, $address);
            }
        }
        $this->publicNodes = $nodes;
    }

    public function resolve(int $address): ?MsgPort
    {
        return $this->ports[$address] ?? null;
    }

    public function resolveOrDiscover(int $address): ?MsgPort
    {
        return $address === 0 ? null : ($this->resolve($address) ?? ($this->discoverRawPort)?->__invoke($address));
    }

    public function refreshReplyPort(Message&GuestMessageRecord $message): void
    {
        $message->replyPort = $this->resolveOrDiscover($this->memory->readLong($message->guestAddress() + 14));
    }

    /** @param \Closure(int, Message): void $unlinked */
    public function clearProjectedQueue(MsgPort $port, \Closure $unlinked): void
    {
        while (($message = $port->first()) !== null) {
            $port->remove($message, project: false);
            $node = $this->nativeAddresses[$message] ?? 0;
            if ($message instanceof GuestMessageRecord && $this->message($message->guestAddress()) === $message) {
                $node = $message->guestAddress();
            }
            if ($node !== 0) {
                $unlinked($node, $message);
            }
        }
    }

    public function followStorage(Ports $registry, int $address, MsgPort $port): void
    {
        $this->memory->observeRelease($address, self::PORT_SIZE, function () use ($registry, $address, $port): void {
            if ($this->resolve($address) !== $port) {
                return;
            }
            $public = $registry->isPublic($port);
            if ($public) {
                $registry->remPort($port);
            }
            while (($message = $port->first()) !== null) {
                $port->remove($message, project: false);
                $this->reclaimAfterDrain($message);
            }
            $this->unregister($address);
            if ($public) {
                $this->refreshPublicList($registry);
            }
        });
    }

    public function guestAddressOf(MsgPort $port): int
    {
        $address = $this->addresses[$port] ?? 0;

        return isset($this->nativeViews[$address]) ? 0 : $address;
    }

    public function removePublicGuestRecords(Ports $registry): void
    {
        foreach ($registry->publicPorts() as $port) {
            if ($this->guestAddressOf($port) !== 0) {
                $registry->remPort($port);
            }
        }
    }

    public function refreshNativeQueues(): void
    {
        $pending = $this->nativeQueueRoots();
        $visited = [];
        $linked = [];
        while (($address = array_key_first($pending)) !== null) {
            unset($pending[$address]);
            $port = $this->ports[$address] ?? null;
            if ($port === null || !isset($this->nativeViews[$address]) || isset($visited[$address])) {
                continue;
            }
            $visited[$address] = true;
            foreach ($this->refreshNativeQueue($address, $port) as $node) {
                $linked[$node] = true;
                $pending += $this->nativeReplyViews[$node] ?? [];
            }
        }
        foreach (array_keys(array_diff_key($this->nativeQueues, $visited)) as $address) {
            $this->lists->initialise($address + self::LIST_OFFSET);
            unset($this->nativeQueues[$address]);
        }
        foreach (array_keys(array_diff_key($this->nativeMessages, $linked)) as $address) {
            $this->reclaimNative($address, preserveNativeQueue: false);
        }
    }

    /** @return array<int, true> Native views reachable without following a native queue. */
    private function nativeQueueRoots(): array
    {
        $replyReferences = [];
        $roots = [];
        foreach ($this->nativeReplyViews as $message => $views) {
            foreach (array_keys($views) as $address) {
                $replyReferences[$address] = ($replyReferences[$address] ?? 0) + 1;
            }
            $queue = $this->message($message)?->queuedOn;
            $port = $queue === null ? 0 : ($this->addresses[$queue] ?? 0);
            if (isset($this->nativeHolders[$message]) || ($port !== 0 && !isset($this->nativeViews[$port]))) {
                $roots += $views;
            }
        }
        foreach ($this->nativeViews as $address => $view) {
            if ($view['references'] > ($replyReferences[$address] ?? 0)) {
                $roots[$address] = true;
            }
        }

        return $roots;
    }

    /** @return list<int> */
    private function refreshNativeQueue(int $address, MsgPort $port): array
    {
        $nodes = [];
        foreach ($port->queuedMessages() as $message) {
            try {
                $nodes[] = $this->messageAddress($message);
            } catch (\OverflowException) {
                // Keep the representable prefix in order. The PHP queue remains intact.
                break;
            }
        }
        if (($this->ports[$address] ?? null) !== $port) {
            return [];
        }
        if ($nodes !== ($this->nativeQueues[$address] ?? [])) {
            $list = $address + self::LIST_OFFSET;
            $this->lists->initialise($list);
            foreach ($nodes as $node) {
                $this->lists->addTail($list, $node);
            }
            $this->nativeQueues[$address] = $nodes;
        }

        return $nodes;
    }

    public function hasInitialisedGuestList(int $address): bool
    {
        $list = $address + self::LIST_OFFSET;
        $head = $this->memory->readLong($list);
        $last = $this->memory->readLong($list + 8);

        return $head !== 0 && $last !== 0
            && $this->memory->readLong($list + 4) === 0
            && $this->memory->readLong($head + 4) === $list
            && $this->memory->readLong($last) === $list + 4;
    }

    /** @param array<int, true> $views Views already retained by the caller. */
    public function addressOf(MsgPort $port, array &$views): int
    {
        $address = $this->addresses[$port] ?? 0;
        if ($address === 0) {
            $name = $port->name;
            $address = $this->memory->allocate(self::PORT_SIZE + ($name === null ? 0 : strlen($name) + 1));
            if ($address === 0) {
                return 0;
            }
            $this->ports[$address] = $port;
            $this->addresses[$port] = $address;
            $this->nativeViews[$address] = ['references' => 0, 'name' => $name, 'nameBlock' => 0];
            $this->initialisePort($address, $port, 0);
            if ($name !== null) {
                $this->memory->writeLong($address + 10, $address + self::PORT_SIZE);
                $this->memory->write($address + self::PORT_SIZE, $name . "\0");
            }
        }
        if (isset($this->nativeViews[$address])) {
            if (!$this->refreshNativeView($address, $port)) {
                return 0;
            }
            if (!isset($views[$address])) {
                ++$this->nativeViews[$address]['references'];
                $views[$address] = true;
            }
        }

        return $address;
    }

    private function refreshNativeView(int $address, MsgPort $port): bool
    {
        $view = $this->nativeViews[$address] ?? throw new \LogicException('Unknown native port view');
        $name = $port->name;
        if ($view['name'] !== $name) {
            $nameBlock = 0;
            if ($name !== null) {
                $nameBlock = $this->memory->allocate(strlen($name) + 1);
                if ($nameBlock === 0) {
                    return false;
                }
                $this->memory->write($nameBlock, $name . "\0");
            }
            $this->memory->writeLong($address + 10, $nameBlock);
            $this->nativeViews[$address] = ['references' => $view['references'], 'name' => $name, 'nameBlock' => $nameBlock];
            if ($view['nameBlock'] !== 0) {
                $this->memory->release($view['nameBlock']);
            }
        }
        $this->memory->writeByte($address + 9, $port->priority);

        return true;
    }

    /** @param array<int, true> $views */
    public function releaseViews(array $views): void
    {
        foreach (array_keys($views) as $address) {
            $view = $this->nativeViews[$address] ?? throw new \LogicException('Unknown native port view');
            if (--$view['references'] > 0) {
                $this->nativeViews[$address] = $view;

                continue;
            }
            $messages = $this->nativeQueues[$address] ?? [];
            unset($this->nativeViews[$address], $this->nativeQueues[$address]);
            $this->forget($address);
            if ($view['nameBlock'] !== 0) {
                $this->memory->release($view['nameBlock']);
            }
            $this->memory->release($address);
            foreach ($messages as $message) {
                $this->reclaimNative($message);
            }
        }
    }

    /** @param (\Closure(): PortNotification)|null $readNotification */
    public function register(int $address, MsgPort $port, bool $initialise = true, ?\Closure $readNotification = null): void
    {
        if (isset($this->ports[$address]) || isset($this->addresses[$port])) {
            throw new \LogicException('68k message port is already registered');
        }
        $list = $address + self::LIST_OFFSET;
        if ($initialise) {
            $this->lists->initialise($list);
        }
        $port->projectQueue(
            function (Message $message, MessageState $state) use ($list): void {
                $this->lists->addTail($list, $this->messageAddress($message, $state));
            },
            function (Message $message): void {
                $this->lists->remove($this->messageAddress($message));
            },
            $readNotification,
        );
        $this->ports[$address] = $port;
        $this->addresses[$port] = $address;
    }

    public function unregister(int $address): void
    {
        $port = $this->ports[$address] ?? throw new \LogicException('68k message port is not registered');
        $port->projectQueue(null, null);
        foreach ($this->messages as $message) {
            if ($message->replyPort === $port) {
                $message->replyPort = null;
                $this->memory->writeLong($message->guestAddress() + 14, 0);
            }
        }
        foreach ($this->nativeMessages as $messageAddress => $reference) {
            $message = $reference->get();
            if ($message !== null && $message->replyPort === $port) {
                $message->replyPort = null;
                $this->memory->writeLong($messageAddress + 14, 0);
            }
        }
        $this->forget($address);
    }

    public function initialisePort(int $address, MsgPort $port, int $taskAddress): void
    {
        $this->memory->writeByte($address + 8, 4); // NT_MSGPORT
        $this->memory->writeByte($address + 9, $port->priority);
        $this->memory->writeByte($address + self::FLAGS_OFFSET, match ($port->action) {
            PortAction::Signal => 0,
            PortAction::SoftInt => 1,
            PortAction::Ignore => 2,
        });
        $this->memory->writeByte($address + self::SIGNAL_BIT_OFFSET, $port->sigBit);
        $this->memory->writeLong($address + self::SIGNAL_TARGET_OFFSET, $taskAddress);
        $this->lists->initialise($address + self::LIST_OFFSET);
    }

    public function rememberMessage(Message&GuestMessageRecord $message, ?int $storageLength = null): void
    {
        $address = $message->guestAddress();
        if ($this->message($address) !== null) {
            throw new \LogicException('68k message is already in flight');
        }
        if ($storageLength !== null) {
            $cancel = $this->memory->blockContaining($address, $storageLength) === null
                ? null
                : $this->memory->observeRelease($address, $storageLength, fn() => $this->retireStoredMessage($message));
            $this->storedMessages[$address] = ['length' => $storageLength, 'cancel' => $cancel];
        }
        $this->messages[$address] = $message;
    }

    public function tracksMessageStorage(int $address): bool
    {
        return isset($this->storedMessages[$address]);
    }

    public function isStaticMessage(int $address): bool
    {
        return isset($this->storedMessages[$address]) && $this->storedMessages[$address]['cancel'] === null;
    }

    public function retireStoredMessages(int $start, int $end): void
    {
        foreach ($this->storedMessages as $address => $record) {
            if ($address < $end && $address + $record['length'] > $start && isset($this->messages[$address])) {
                $this->retireStoredMessage($this->messages[$address]);
            }
        }
    }

    private function retireStoredMessage(Message&GuestMessageRecord $message): void
    {
        $message->queuedOn?->remove($message, project: false);
        $this->forgetMessage($message);
    }

    public function message(int $address): ?Message
    {
        return $this->messages[$address] ?? ($this->nativeMessages[$address] ?? null)?->get();
    }

    /** Retire the matching PHP queue entry after the guest has written both links. */
    public function finishGuestDequeue(int $address): ?Message
    {
        $message = $this->message($address);
        $port = $message?->queuedOn;
        if ($message === null || $port === null) {
            return null;
        }

        $port->remove($message, project: false);
        $portAddress = $this->addresses[$port] ?? 0;
        if (isset($this->nativeQueues[$portAddress])) {
            $this->nativeQueues[$portAddress] = array_values(array_filter(
                $this->nativeQueues[$portAddress],
                static fn(int $node): bool => $node !== $address,
            ));
        }

        return $message;
    }

    public function messageAddress(Message $message, ?MessageState $pending = null): int
    {
        if ($message instanceof GuestMessageRecord && ($this->messages[$message->guestAddress()] ?? null) === $message) {
            return $message->guestAddress();
        }

        $address = $this->nativeAddresses[$message] ?? 0;
        if ($address === 0) {
            $address = $this->projectNativeMessage($message);
        } elseif ($pending !== null || ($this->nativeRevisions[$address] ?? -1) !== $message->queueRevision) {
            $this->projectReplyPort($address, $message->replyPort);
        }
        $this->nativeRevisions[$address] = $message->queueRevision + ($pending === null ? 0 : 1);
        $this->memory->writeByte($address + 8, match ($pending ?? $message->state) {
            MessageState::Unused => 0,
            MessageState::Queued => 5,
            MessageState::Replied => 7,
            MessageState::Free => 6,
        });

        return $address;
    }

    public function retainNative(int $address): bool
    {
        if (!isset($this->nativeMessages[$address])) {
            return false;
        }
        $this->nativeHolders[$address] = ($this->nativeHolders[$address] ?? 0) + 1;

        return true;
    }

    public function releaseNative(int $address): void
    {
        $remaining = ($this->nativeHolders[$address] ?? 1) - 1;
        if ($remaining !== 0) {
            $this->nativeHolders[$address] = $remaining;

            return;
        }
        unset($this->nativeHolders[$address]);
        $this->reclaimNative($address);
    }

    public function reclaimAfterDrain(Message $message): void
    {
        $address = $this->nativeAddresses[$message] ?? 0;
        if ($address !== 0) {
            $this->reclaimNative($address);
        }
    }

    public function forgetMessage(Message&GuestMessageRecord $message): void
    {
        $address = $message->guestAddress();
        if (($this->messages[$address] ?? null) === $message) {
            unset($this->messages[$address]);
            if (isset($this->storedMessages[$address])) {
                $this->storedMessages[$address]['cancel']?->__invoke();
                unset($this->storedMessages[$address]);
            }
        }
        $message->detach();
    }

    public function hasRepliesTo(MsgPort $port): bool
    {
        foreach ($this->messages as $message) {
            if ($message->replyPort === $port) {
                return true;
            }
        }
        foreach ($this->nativeMessages as $reference) {
            if ($reference->get()?->replyPort === $port) {
                return true;
            }
        }

        return false;
    }

    private function projectNativeMessage(Message $message): int
    {
        foreach ($this->nativeMessages as $address => $reference) {
            if ($reference->get() === null) {
                $this->reclaimNative($address);
            }
        }
        $name = $message->name;
        $address = $this->memory->reserve(GuestMessage::HEADER_SIZE + ($name === null ? 0 : strlen($name) + 1));
        try {
            $this->projectReplyPort($address, $message->replyPort);
        } catch (\OverflowException $error) {
            $this->memory->release($address);

            throw $error;
        }
        $this->nativeAddresses[$message] = $address;
        $this->nativeMessages[$address] = \WeakReference::create($message);
        $this->memory->writeByte($address + 9, $message->priority);
        $this->memory->writeWord($address + 18, GuestMessage::HEADER_SIZE);
        if ($name !== null) {
            $pointer = $address + GuestMessage::HEADER_SIZE;
            $this->memory->writeLong($address + 10, $pointer);
            $this->memory->write($pointer, $name . "\0");
        }

        return $address;
    }

    private function projectReplyPort(int $message, ?MsgPort $replyPort): void
    {
        $views = [];
        $replyAddress = 0;
        if ($replyPort !== null) {
            $replyAddress = $this->addressOf($replyPort, $views);
            if ($replyAddress === 0) {
                throw new \OverflowException('68k RAM is full while projecting a native reply port');
            }
        }
        $this->memory->writeLong($message + 14, $replyAddress);
        $previousViews = $this->nativeReplyViews[$message] ?? [];
        $this->nativeReplyViews[$message] = $views;
        $this->releaseViews($previousViews);
    }

    private function reclaimNative(int $address, bool $preserveNativeQueue = true): void
    {
        if (!isset($this->nativeMessages[$address]) || isset($this->nativeHolders[$address])) {
            return;
        }
        $message = $this->nativeMessages[$address]->get();
        $queue = $message?->queuedOn;
        $port = $queue === null ? 0 : ($this->addresses[$queue] ?? 0);
        if ($port !== 0 && ($preserveNativeQueue || !isset($this->nativeViews[$port]))) {
            return;
        }
        if ($message !== null) {
            unset($this->nativeAddresses[$message]);
        }
        $replyViews = $this->nativeReplyViews[$address] ?? [];
        unset($this->nativeMessages[$address], $this->nativeReplyViews[$address], $this->nativeRevisions[$address]);
        $this->memory->release($address);
        $this->releaseViews($replyViews);
    }

    private function forget(int $address): void
    {
        $port = $this->ports[$address] ?? null;
        if ($port !== null) {
            unset($this->addresses[$port], $this->ports[$address]);
        }
    }
}
