<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec\Tests;

use PHPExec\NodeList;
use PHPExec\Priority;
use PHPExec\Tests\Fixture\TestNode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(NodeList::class)]
#[CoversClass(Priority::class)]
final class NodeListTest extends TestCase
{
    public function testNewListIsEmpty(): void
    {
        $list = new NodeList();

        self::assertTrue($list->isEmpty());
        self::assertSame([], $list->toArray());
    }

    public function testAddTailAppendsAndAddHeadPrepends(): void
    {
        [$a, $b, $c] = [new TestNode('a'), new TestNode('b'), new TestNode('c')];
        $list = new NodeList();

        $list->addTail($b);
        $list->addTail($c);
        $list->addHead($a);

        self::assertFalse($list->isEmpty());
        self::assertSame([$a, $b, $c], $list->toArray());
    }

    public function testRemHeadAndRemTailTakeFromTheEnds(): void
    {
        [$a, $b, $c] = [new TestNode('a'), new TestNode('b'), new TestNode('c')];
        $list = self::listOf($a, $b, $c);

        self::assertSame($a, $list->remHead());
        self::assertSame($c, $list->remTail());
        self::assertSame([$b], $list->toArray());
    }

    public function testRemHeadAndRemTailReturnNullOnEmptyList(): void
    {
        $list = new NodeList();

        self::assertNull($list->remHead());
        self::assertNull($list->remTail());
    }

    public function testInsertPlacesNodeAfterTheGivenNode(): void
    {
        [$a, $b, $c] = [new TestNode('a'), new TestNode('b'), new TestNode('c')];
        $list = self::listOf($a, $c);

        $list->insert($b, $a);

        self::assertSame([$a, $b, $c], $list->toArray());
    }

    public function testInsertAfterNullPlacesNodeAtHead(): void
    {
        [$a, $b] = [new TestNode('a'), new TestNode('b')];
        $list = self::listOf($b);

        $list->insert($a, null);

        self::assertSame([$a, $b], $list->toArray());
    }

    public function testInsertAfterANodeNotOnTheListThrows(): void
    {
        $list = self::listOf(new TestNode('a'));

        $this->expectException(\LogicException::class);
        $list->insert(new TestNode('b'), new TestNode('stranger'));
    }

    public function testRemoveUnlinksTheNode(): void
    {
        [$a, $b, $c] = [new TestNode('a'), new TestNode('b'), new TestNode('c')];
        $list = self::listOf($a, $b, $c);

        $list->remove($b);

        self::assertSame([$a, $c], $list->toArray());
    }

    public function testRemovingANodeNotOnTheListThrows(): void
    {
        $list = self::listOf(new TestNode('a'));

        $this->expectException(\LogicException::class);
        $list->remove(new TestNode('stranger'));
    }

    public function testEnqueueKeepsDescendingPriorityAndIsFifoAmongEquals(): void
    {
        $high = new TestNode('high', 10);
        $firstLow = new TestNode('low1', -5);
        $mid = new TestNode('mid', 0);
        $secondMid = new TestNode('mid2', 0);
        $secondLow = new TestNode('low2', -5);
        $list = new NodeList();

        foreach ([$firstLow, $mid, $high, $secondLow, $secondMid] as $node) {
            $list->enqueue($node);
        }

        self::assertSame([$high, $mid, $secondMid, $firstLow, $secondLow], $list->toArray());
    }

    public function testFindNameReturnsFirstMatchOrNull(): void
    {
        [$a, $b] = [new TestNode('a'), new TestNode('b')];
        $list = self::listOf(new TestNode(), $a, $b);

        self::assertSame($b, $list->findName('b'));
        self::assertNull($list->findName('missing'));
    }

    public function testFindNameAfterANodeSkipsThatNode(): void
    {
        [$first, $other, $second] = [new TestNode('dup'), new TestNode('x'), new TestNode('dup')];
        $list = self::listOf($first, $other, $second);

        self::assertSame($first, $list->findName('dup'));
        self::assertSame($second, $list->findName('dup', $first));
        self::assertNull($list->findName('dup', $second));
    }

    public function testHeadIsTheFirstNodeLeftInPlaceOrNull(): void
    {
        [$a, $b] = [new TestNode('a'), new TestNode('b')];
        $list = self::listOf($a, $b);

        self::assertSame($a, $list->head());
        self::assertSame([$a, $b], $list->toArray());
        self::assertNull(new NodeList()->head());
    }

    public function testContainsTellsWhetherTheNodeIsOnTheList(): void
    {
        $on = new TestNode('on');
        $list = self::listOf($on);

        self::assertTrue($list->contains($on));
        self::assertFalse($list->contains(new TestNode('off')));
    }

    /** @return iterable<string, array{\Closure(NodeList<TestNode>, TestNode): void}> */
    public static function addPaths(): iterable
    {
        yield 'addHead' => [static fn(NodeList $list, TestNode $node) => $list->addHead($node)];
        yield 'addTail' => [static fn(NodeList $list, TestNode $node) => $list->addTail($node)];
        yield 'insert' => [static fn(NodeList $list, TestNode $node) => $list->insert($node, null)];
        yield 'enqueue' => [static fn(NodeList $list, TestNode $node) => $list->enqueue($node)];
    }

    /** @param \Closure(NodeList<TestNode>, TestNode): void $add */
    #[DataProvider('addPaths')]
    public function testAddingANodeAlreadyOnTheListThrows(\Closure $add): void
    {
        $node = new TestNode('a');
        $list = self::listOf($node);

        $this->expectException(\LogicException::class);
        $add($list, $node);
    }

    #[TestWith([128])]
    #[TestWith([-129])]
    public function testEnqueueRejectsPriorityOutsideSignedByte(int $priority): void
    {
        $list = new NodeList();

        $this->expectException(\RangeException::class);
        $list->enqueue(new TestNode('a', $priority));
    }

    #[TestWith([127])]
    #[TestWith([-128])]
    public function testEnqueueAcceptsSignedByteLimits(int $priority): void
    {
        $node = new TestNode('a', $priority);
        $list = new NodeList();

        $list->enqueue($node);

        self::assertSame([$node], $list->toArray());
    }

    /** @return NodeList<TestNode> */
    private static function listOf(TestNode ...$nodes): NodeList
    {
        /** @var NodeList<TestNode> $list */
        $list = new NodeList();
        foreach ($nodes as $node) {
            $list->addTail($node);
        }

        return $list;
    }
}
