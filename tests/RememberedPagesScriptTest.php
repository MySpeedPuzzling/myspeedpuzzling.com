<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Remember my filters" on the pages whose address is their filters (docs/design-system/filters.md): what the browser hands over, when it asks for
 * a page once more, and what it writes (assets/remembered_lists.js, remembered_page_controller.js in tests/remembered-pages-harness.mjs).
 * The server's part: Controller\RememberedPagesTest.
 */
final class RememberedPagesScriptTest extends TestCase
{
    private const string BOARD = '/en/ladder/solo/500-pieces';
    private const string KEPT = 'country=cz&first_try=1';

    /** @var array<string, mixed> */
    private static array $facts;

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/remembered-pages-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$facts = $facts;
    }

    public function testAVisitWithoutAFilterHandsOverWhatWasKept(): void
    {
        self::assertSame([
            'board' => self::KEPT,
            'pairs' => self::KEPT,
            'otherPieces' => self::KEPT,
            'withAFilter' => null,
            'countryInThePath' => null,
            'back' => null,
            'anotherPage' => null,
        ], self::$facts['told']);
        self::assertSame($this->page(self::BOARD . '/country/cz?first_try=1', line: true), self::$facts['arrives'], 'The address says it then, as a link would');
        self::assertSame(self::$facts['arrives'], self::$facts['afterAPause'], 'Brought up to date by the apps');
        self::assertSame($this->page(self::BOARD . '/country/cz?first_try=1'), self::$facts['sameAddressFromATab'], 'The filters of the board before');
    }

    public function testOnlyTheirOwnTapChangesWhatIsKept(): void
    {
        self::assertSame($this->page(self::BOARD . '?unboxed=1'), self::$facts['fromALink']);
        self::assertSame($this->entry(self::KEPT), self::$facts['keptByALink'], 'A link somebody sent');

        self::assertSame(['told' => null, 'page' => $this->page(self::BOARD), 'kept' => $this->entry('')], self::$facts['cleared']);
        self::assertNull(self::$facts['nextVisit'], 'Cleared: the next board opens whole');

        self::assertSame(['page' => $this->page(self::BOARD . '?unboxed=1'), 'kept' => $this->entry('unboxed=1')], self::$facts['sent']);
        self::assertSame($this->entry('unboxed=1'), self::$facts['copyFirst'], 'Turbo\'s copy of the page says nothing');
        self::assertSame($this->entry('period=this-year'), self::$facts['thenThePage']);

        self::assertSame(self::KEPT, self::$facts['moreRows'], 'More rows of the board, a puzzler and a jump to one\'s own row are no choice of a filter');
    }

    public function testTheLineGoesAlongToAnotherTypeWithTheSameFilters(): void
    {
        $pairs = '/en/ladder/pairs/500-pieces/country/cz?first_try=1';

        self::assertSame(['page' => $this->page($pairs, line: true), 'kept' => $this->entry(self::KEPT)], self::$facts['pairs']);
        self::assertSame($this->page($pairs), self::$facts['pairsByHand'], 'Chosen now: nothing is from last time');
    }

    public function testAPageTheBrowserLoadedItselfIsAskedForOnceMore(): void
    {
        $asked = ['waits' => true, 'line' => false, 'asked' => ['replace ' . self::BOARD], 'address' => self::BOARD];

        self::assertSame($asked, self::$facts['loaded']);
        self::assertSame(self::KEPT, self::$facts['loadedTold']);
        self::assertSame($this->page(self::BOARD . '/country/cz?first_try=1', line: true), self::$facts['loadedAnswer']);
        self::assertSame($this->page(self::BOARD), self::$facts['dropped'], 'The server took none of them (a membership that ended): not asked again');
        self::assertSame(['waits' => false] + $asked, self::$facts['noAnswer']);
        self::assertSame($asked, self::$facts['pulled']);

        self::assertSame($this->page(self::BOARD . '?' . self::KEPT, line: true), self::$facts['reloaded'], 'The address has them already, only the line is missing');
        self::assertSame($this->page(self::BOARD . '?' . self::KEPT), self::$facts['loadedLink'], 'The same filters, but from a link');
        self::assertSame($this->page(self::BOARD . '/country/de'), self::$facts['loadedCountry'], 'A country in the path is a filter of the address');
    }

    public function testBackHasTheLineWhereItStood(): void
    {
        self::assertSame($this->page(self::BOARD, line: true), self::$facts['back']);
        self::assertSame($this->page(self::BOARD . '?unboxed=1'), self::$facts['backToALink']);
    }

    public function testTwoPlayersOnOneBrowserKeepTheirOwn(): void
    {
        self::assertSame([
            'told' => null,
            'page' => $this->page('/en/ladder/solo/500-pieces'),
            'theirs' => 'unboxed=1',
            'toldTheirs' => 'unboxed=1',
            'first' => $this->entry(self::KEPT),
            'back' => self::KEPT,
        ], self::$facts['somebodyElse']);
    }

    public function testATabToAnotherBoardCarriesOnlyWhatWasChosenNow(): void
    {
        self::assertSame([
            'fromLastTime' => '/en/ladder/level',
            'chosenNow' => '/en/ladder/level?country=cz',
            'ratingFromLastTime' => '/en/ladder/level',
            'ratingChosenNow' => '/en/ladder/level?country=de',
        ], self::$facts['tabs']);
    }

    public function testNothingIsKeptUntilTheySwitchItOn(): void
    {
        self::assertSame(['told' => null, 'page' => $this->page(self::BOARD), 'on' => false], self::$facts['off']);
        self::assertSame($this->entry('unboxed=1'), self::$facts['switchedOn']);
        self::assertNull(self::$facts['switchedOff']);
    }

    /**
     * @return array{waits: bool, line: bool, asked: list<string>, address: string}
     */
    private function page(string $address, bool $line = false): array
    {
        return ['waits' => false, 'line' => $line, 'asked' => [], 'address' => $address];
    }

    /**
     * @return array{chosen: string, isEverywhere: bool}
     */
    private function entry(string $chosen): array
    {
        return ['chosen' => $chosen, 'isEverywhere' => true];
    }
}
