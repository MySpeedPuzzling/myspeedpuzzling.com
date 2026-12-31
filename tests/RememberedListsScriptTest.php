<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Remember my filters" on the lists the server filters (docs/design-system/filters.md): what the browser says of them, to whom and when, and what it
 * writes (assets/remembered_lists.js, remembered_list_controller.js in tests/remembered-lists-harness.mjs). The server's part
 * is Component\RememberedResultsTest's and Component\RememberedListsTest's.
 *
 * @phpstan-type Look array{waits: bool, sent: list<mixed>, search: string, on: bool, kept?: array{chosen: string, private: mixed, rows: int}}
 */
final class RememberedListsScriptTest extends TestCase
{
    private const array OF_THE_OWNER = ['collection' => 'none', 'own' => []];
    private const array SEEN = ['newest' => '2026-12-20T10:00:00', 'rows' => 40];

    /**
     * @var array{
     *     request: mixed, opened: mixed, off: mixed, address: string, left: int, failed: bool, noAnswer: bool, path: bool, quiet: mixed, showMore: mixed, lateAnswer: mixed,
     *     everybodys: mixed, database: mixed, boards: array<string, mixed>, cleared: mixed, gone: mixed, switchedOn: mixed, switchedOff: mixed, fullLoad: mixed,
     *     room: mixed, height: mixed, noRows: mixed, inVain: mixed, pulled: mixed, pulledWithTheAddress: mixed, linkAfterAPull: mixed, fromAnotherPage: mixed, afterAPausePrivate: Look, afterAPauseWithTheAddress: mixed, changed: Look, fullLoadAnswered: Look, reloaded: mixed, reloadedElse: Look, back: Look, linkWithAFilter: Look, added: Look,
     * }
     */
    private static array $facts;

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/remembered-lists-harness.mjs']);
        $process->mustRun();

        // @phpstan-ignore assign.propertyType
        self::$facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testOnlyAFreshVisitOfTheOwnResultsTellsTheServer(): void
    {
        self::assertSame([
            'link' => [['of' => 'results', 'opens' => ['chosen' => 'brand=Quillfish', 'private' => self::OF_THE_OWNER, 'seen' => self::SEEN]]],
            'withReturn' => true,
            'withAFilter' => null,
            'back' => null,
            'refreshInPlace' => null,
            'afterAPause' => [['of' => 'results', 'opens' => ['chosen' => 'brand=Quillfish', 'private' => self::OF_THE_OWNER, 'seen' => self::SEEN, 'again' => true]]],
            'frame' => null,
            'somebodyElse' => null,
            'anotherPage' => null,
            'inAnotherLanguage' => null,
            'cleared' => null,
            'off' => null,
        ], self::$facts['request']);
        self::assertTrue(self::$facts['path'], 'The first visit in another language keeps its path for the next one');
    }

    /**
     * The same filters, and `again` tells the server to say nothing of last time
     */
    public function testAPullToRefreshInTheAppsAndTheirOwnRefreshAreNoOpening(): void
    {
        $asked = static fn (bool $again, string $search = ''): array => ['waits' => true, 'sent' => [['toOpen', ['chosen' => 'brand=Quillfish', 'private' => self::OF_THE_OWNER, 'seen' => self::SEEN, 'again' => $again]]], 'search' => $search, 'on' => true];

        self::assertSame($asked(true), self::$facts['pulled'], 'Android loads the address the page was opened with');
        self::assertSame($asked(true, '?brand=Quillfish'), self::$facts['pulledWithTheAddress'], 'The iPhone loads the page\'s own, which does not say the private one');
        self::assertSame($asked(false), self::$facts['fromAnotherPage'], 'A full load after another page is an opening');
        self::assertSame([['of' => 'results', 'opens' => ['chosen' => 'brand=Quillfish', 'private' => self::OF_THE_OWNER, 'seen' => self::SEEN]]], self::$facts['linkAfterAPull'], 'So is a link to the page after a pull');
        self::assertSame([], self::$facts['afterAPausePrivate']['sent'], 'Its request brought them: not asked twice');
        self::assertSame(['waits' => false] + $asked(true, '?brand=Quillfish'), self::$facts['afterAPauseWithTheAddress']);
    }

    /**
     * The marketplace and the puzzle database are everybody's, what is kept is one player's
     */
    public function testAListOfEverybodyIsToldWhoseTheFiltersAre(): void
    {
        $opens = static fn (string $list, string $chosen): array => [['of' => $list, 'opens' => ['chosen' => $chosen, 'private' => null, 'seen' => ['newest' => '', 'rows' => 0], 'player' => '018d0000-0000-0000-0000-00000000ada1']]];

        self::assertSame([
            'guest' => null,
            'anotherPlayer' => null,
            'marketplace' => $opens('marketplace', 'condition=new'),
            'puzzles' => $opens('puzzles', 'period=month'),
            'event' => null,
            'search' => null,
            'onePuzzle' => null,
        ], self::$facts['everybodys']);
    }

    public function testThePuzzleDatabaseWritesAWindowThatWasPickedAndNotOneThatASearchTookAway(): void
    {
        self::assertSame([
            'windowPicked' => 'period=month',
            'appsRefresh' => 'period=month',
            'searched' => 'period=month',
            'filterWhileSearched' => 'pieces=500',
            'lateList' => ['kept' => 'brand=Quillfish', 'sent' => [], 'on' => true],
            'lateAsks' => ['kept' => 'brand=Quillfish', 'sent' => [['toOpen', ['chosen' => 'brand=Quillfish', 'private' => null, 'seen' => ['newest' => '', 'rows' => 0], 'player' => '018d0000-0000-0000-0000-00000000ada1', 'again' => false]]]],
        ], self::$facts['database']);
    }

    /**
     * A puzzle's times, the MSP Rating and Insights: filtered they look like the whole
     */
    public function testABoardIsToldOfLastTimeAfterAReloadToo(): void
    {
        $opens = static fn (string $list, string $chosen): array => [['of' => $list, 'opens' => ['chosen' => $chosen, 'private' => null, 'seen' => ['newest' => '', 'rows' => 0], 'player' => '018d0000-0000-0000-0000-00000000ada1']]];
        $times = $opens('times', 'first_try=1&country=cz');
        $address = '?first_try=1&country=cz';
        $asked = static fn (string $search): array => ['waits' => true, 'again' => [false], 'search' => $search];
        $asItIs = static fn (string $search): array => ['waits' => false, 'again' => [], 'search' => $search];

        self::assertSame([
            'anyPuzzle' => [$times, $times],
            'allPuzzles' => null,
            'withAFilter' => null,
            'linkWithTheSame' => null,
            'pause' => $times,
            'pauseWithTheAddress' => $times,
            'pauseWithAnother' => null,
            'rating' => $opens('rating', 'country=cz'),
            'ratingSearched' => null,
            'insights' => $opens('insights', 'period=all&brands%5B0%5D=a'),
            'reloaded' => $asked($address),
            'reloadedAnswered' => ['waits' => false, 'again' => [false], 'search' => $address],
            'pulled' => $asked(''),
            'pulledWithTheAddress' => $asked($address),
            'linkWithTheSameLoaded' => $asItIs($address),
            'reloadedElse' => $asItIs('?unboxed=1'),
            'visited' => $asItIs($address),
            'aFewTimes' => $asItIs(''),
            'otherTab' => $asItIs('') + ['chosen' => 'first_try=1&country=cz', 'path' => '/en/puzzle/*'],
            'changed' => ['chosen' => 'unboxed=1', 'path' => '/en/puzzle/*'],
            'room' => [
                'filters' => 'opens-later opens-told',
                'reloadWithTheAddress' => 'opens-later opens-told',
                'pulled' => 'opens-later opens-told',
                'linkWithTheSame' => '',
                'linkWithAnother' => '',
            ],
        ], self::$facts['boards']);
    }

    public function testTheAddressSaysThePublicOnesAlone(): void
    {
        self::assertSame(['waits' => false, 'sent' => [], 'search' => '?return=%2Fen%2Fhome&brand=Quillfish', 'on' => true, 'history' => 'null'], self::$facts['opened'], 'No collection and no own field, neither in the address nor in its history entry');
        self::assertStringEndsWith('?return=%2Fen%2Fhome&pieces=1000&difficulty%5B0%5D=2', self::$facts['address']);
    }

    public function testOnlyAChangeByThePersonIsWritten(): void
    {
        $before = ['chosen' => 'brand=Quillfish', 'private' => self::OF_THE_OWNER, 'rows' => 40];

        self::assertSame($before, self::$facts['showMore']);
        self::assertSame($before, self::$facts['quiet'], 'The apps refresh the list behind the scenes');
        self::assertSame(['chosen' => 'pieces=500', 'private' => null, 'rows' => 40], self::$facts['changed']['kept'] ?? null);
        self::assertTrue(self::$facts['changed']['on'], 'The answer of the server brings the switch off');
        self::assertSame(['on' => true, 'kept' => ['chosen' => '', 'private' => null, 'rows' => 40]], self::$facts['cleared'], '"Clear all" leaves the switch on');
        self::assertSame(['search' => '?sort=fastest', 'kept' => ['chosen' => 'brand=Gone&sort=fastest', 'private' => null, 'rows' => 40]], self::$facts['gone']);
        self::assertSame($before, self::$facts['fullLoadAnswered']['kept'] ?? null);
        self::assertSame($before, self::$facts['lateAnswer']);
        self::assertSame($before, self::$facts['linkWithAFilter']['kept'] ?? null);
        self::assertSame(['on' => false, 'kept' => null], self::$facts['off']);
        self::assertSame(['on' => true, 'kept' => ['chosen' => 'pieces=1000', 'private' => null, 'rows' => 40]], self::$facts['switchedOn']);
        self::assertSame(['on' => false, 'kept' => null], self::$facts['switchedOff']);
        self::assertSame(0, self::$facts['left'], 'The page went: nothing listens any more');
    }

    public function testAPageTheBrowserLoadedAsksOnceMoreAndWaits(): void
    {
        $asked = static fn (bool $again): array => [['toOpen', ['chosen' => 'brand=Quillfish', 'private' => self::OF_THE_OWNER, 'seen' => self::SEEN, 'again' => $again]]];

        self::assertSame(['waits' => true, 'sent' => $asked(false), 'search' => '', 'on' => true, 'waitsFor' => 5000], self::$facts['fullLoad']);
        self::assertFalse(self::$facts['fullLoadAnswered']['waits']);
        self::assertFalse(self::$facts['failed'], 'A failed answer: the whole list');
        self::assertFalse(self::$facts['noAnswer'], 'No answer: the whole list');
        self::assertSame(['waits' => true, 'sent' => $asked(true), 'search' => '?brand=Quillfish', 'on' => true], self::$facts['reloaded'], 'The address does not say the private one');

        foreach (['reloadedElse', 'back', 'linkWithAFilter', 'added'] as $asItIs) {
            self::assertSame([false, []], [self::$facts[$asItIs]['waits'], self::$facts[$asItIs]['sent']], $asItIs);
        }

        self::assertSame([
            'filters' => 'opens-later opens-told',
            'reload' => 'opens-later',
            'pulled' => 'opens-later',
            'address' => 'opens-later',
            'added' => 'opens-later',
            'private' => 'opens-later opens-told',
            'order' => 'opens-later',
            'database' => 'opens-later',
            'cleared' => '',
            'off' => '',
        ], self::$facts['room'], 'Room for the line about last time only where it will come');
        self::assertSame([
            'newVisit' => '82.5px',
            'pulled' => '82.5px',
            'reload' => '82.5px',
            'reloadedWhole' => '',
            'linkWithAFilter' => '',
            'added' => '',
            'turned' => '',
            'anotherLanguage' => '',
            'largerLetters' => '',
            'notSaid' => '',
        ], self::$facts['height'], 'The room of the pills, never a wrong one');
        self::assertSame(['waited' => true, 'after' => 3000, 'waits' => false, 'withRows' => 0], self::$facts['noRows'], 'A page without rows does not wait for ever');
        self::assertSame([
            'browser' => ['after' => [3000], 'waits' => false],
            'asked' => ['after' => [3000], 'waits' => true],
            'nothingKept' => ['after' => [], 'waits' => false],
        ], self::$facts['inVain'], 'The scripts never came');
        self::assertSame(41, self::$facts['added']['kept']['rows'] ?? null, 'A result was added: whole once, filtered the next time');
    }
}
