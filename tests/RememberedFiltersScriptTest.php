<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Remember my filters" (docs/design-system/filters.md): what the browser keeps of a list and when a visit opens with it
 * (assets/remembered_filters.js in tests/remembered-filters-harness.mjs). What the list does with it is
 * CollectionFilterScriptTest's and FarRowsScriptTest's.
 */
final class RememberedFiltersScriptTest extends TestCase
{
    private const string KEPT = 'brand=Quillfish&pieces=1000';

    /** @var array<string, mixed> */
    private static array $facts = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/remembered-filters-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testItIsOffUntilSwitchedOnAndKeepsTheLastState(): void
    {
        self::assertSame(['isOn' => false, 'opens' => null, 'kept' => 0], self::$facts['offAtFirst']);
        self::assertSame(['opens' => self::KEPT . '&sort=name', 'writes' => 0, 'entry' => false], self::$facts['kept'], 'Opening writes nothing, and what was typed is not kept');
        self::assertSame(0, self::$facts['typedOnly']);
        self::assertSame(['opens' => null, 'isOn' => true], self::$facts['cleared'], '"Clear all" leaves the switch on');
        self::assertSame(['isOn' => false, 'kept' => 0], self::$facts['switchedOff']);
    }

    public function testAnAddressWithFiltersAndBackAreNotTouched(): void
    {
        self::assertSame([
            'filter' => null,
            'typed' => null,
            'somethingElse' => self::KEPT,
            'asLeft' => null,
            'writes' => 0,
        ], self::$facts['address']);
        self::assertSame(['back' => true, 'link' => false, 'refreshInPlace' => true, 'reload' => true, 'browserBack' => true, 'typed' => false], self::$facts['leftHere']);
    }

    /** How high the pills of these filters are: other pills have another height, so it never outlives them */
    public function testTheRoomOfThePillsIsKeptWithTheirFilters(): void
    {
        $room = ['height' => 83, 'width' => 1280, 'language' => 'en', 'letters' => '16px'];

        self::assertSame(['kept' => $room, 'writes' => 1, 'opens' => self::KEPT, 'ofOthers' => $room, 'typed' => $room, 'changed' => null, 'off' => 0], self::$facts['room']);
    }

    public function testNobodyElseOnTheSameDeviceGetsThem(): void
    {
        self::assertSame([
            'anotherPlayer' => null,
            'nobody' => null,
            'anotherList' => null,
            'nobodyTurnsOn' => false,
            'firstPlayerAgain' => self::KEPT,
        ], self::$facts['others']);
    }

    public function testAfterAddingTheListOpensWholeOnce(): void
    {
        self::assertSame(['first' => null, 'isOn' => true, 'writes' => 1, 'next' => self::KEPT], self::$facts['added']);
        self::assertSame(['first' => null, 'next' => self::KEPT], self::$facts['movedHereWithItsOldDay'], 'From another collection it keeps its day: the number of rows tells');
        self::assertSame(['first' => null, 'next' => self::KEPT], self::$facts['addedByLink']);
    }

    public function testRemovingUndoAndEditingAreNoAdding(): void
    {
        self::assertSame(['without' => self::KEPT, 'undone' => self::KEPT, 'writes' => 0], self::$facts['newestRemoved']);
        self::assertSame('pieces=500', self::$facts['filterChangedBeforeUndo']);
        self::assertSame(['opens' => self::KEPT, 'writes' => 0], self::$facts['edited']);
    }

    /** The page of a big list may begin with an older row (docs/design-system/long-lists.md): that is not a list before something was added */
    public function testAFilterChangedFarDownABigListIsKept(): void
    {
        self::assertSame('pieces=500', self::$facts['changedFarDown']);
    }

    public function testTheLastOfTwoTabsWinsAndOffStaysOff(): void
    {
        self::assertSame('pieces=500', self::$facts['twoTabs']);
        self::assertFalse(self::$facts['offInAnotherTab']);
    }

    public function testAnUnknownEntryIsIgnored(): void
    {
        self::assertSame(['later' => null, 'broken' => null, 'half' => null, 'nothing' => null], self::$facts['unknown']);
        self::assertSame('brand=Quillfish', self::$facts['unknownThenOn']);
    }

    public function testFiftyListsAreKeptTheOldestGo(): void
    {
        // One of the 51 keys is another script's
        self::assertSame(['kept' => 51, 'oldest' => null, 'third' => null, 'fourth' => 'pieces=500', 'others' => true], self::$facts['many']);
    }

    public function testWithoutStorageTheListIsAsWithoutTheSwitch(): void
    {
        self::assertSame(['opens' => null, 'turned' => false, 'off' => false], self::$facts['blocked']);
        self::assertSame(['opens' => self::KEPT, 'turned' => false], self::$facts['full']);
    }
}
