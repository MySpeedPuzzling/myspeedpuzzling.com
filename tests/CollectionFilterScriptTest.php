<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/collections/home-collection/README.md "Owner tools" - the collection page's filters and sorts
 * (assets/controllers/collection_filter_controller.js, with collection_selection_controller.js on the same element,
 * real Stimulus) in jsdom (tests/collection-filter-harness.mjs). Which cards carry which attributes for whom is
 * CollectionToolsPageTest's.
 */
final class CollectionFilterScriptTest extends TestCase
{
    public function testTheSolvedAndLentChipsNeverHideACardWithoutTheirAttribute(): void
    {
        ['chips' => $facts] = $this->scenarios(['chips']);

        self::assertSame(['p1', 'p4', 'p5'], $facts['solved']);
        self::assertSame(['p2', 'p3', 'p5'], $facts['notSolved']);
        self::assertSame(['p2', 'p5'], $facts['notSolvedLent']);
        self::assertSame('2', $facts['count']);
        self::assertSame(['p1', 'p3', 'p5'], $facts['atHome']);
        self::assertSame(['p1', 'p2', 'p3', 'p4', 'p5'], $facts['afterReset']);
        self::assertSame(['solved=', 'lent='], $facts['chipsAfterReset']);
    }

    public function testTheOwnersSolvesFilterAndALinkChecksOnlyTheOwnersGroup(): void
    {
        ['ownerSolved' => $facts] = $this->scenarios(['ownerSolved']);

        $all = ['p1', 'p2', 'p3', 'p4', 'p5'];
        self::assertSame($all, $facts['none']);
        // p5 (re-rendered by a stream, no attribute) is never hidden by it
        self::assertSame(['p1', 'p2', 'p5'], $facts['solvedByOwner']);
        self::assertSame(['p3', 'p4', 'p5'], $facts['notSolvedByOwner']);
        // Not solved by the owner and not by me: p1 / p4 are mine
        self::assertSame(['p3', 'p5'], $facts['neither']);
        self::assertSame(['shown' => $all, 'chips' => ['solved=', 'ownerSolved=', 'lent=']], $facts['afterReset']);

        self::assertSame(['shown' => ['p1', 'p2', 'p5'], 'chips' => ['solved=', 'ownerSolved=1', 'lent='], 'count' => '3'], $facts['linkSolved']);
        self::assertSame(['shown' => ['p3', 'p4', 'p5'], 'chips' => ['solved=', 'ownerSolved=0', 'lent=']], $facts['linkNotSolved']);
        // The owner's own link on their own page: their own Solved
        self::assertSame(['shown' => ['p1', 'p4', 'p5'], 'chips' => ['solved=1', 'lent=']], $facts['ownerPage']);
        // Nobody else has the group: unfiltered, "Solved by me" untouched
        self::assertSame(['shown' => $all, 'chips' => ['solved=', 'lent=']], $facts['stranger']);
        self::assertSame(['shown' => $all, 'chips' => ['solved=', 'ownerSolved=', 'lent=']], $facts['junk']);
    }

    public function testEverySortPutsCardsWithoutTheValueLast(): void
    {
        ['sorts' => $facts, 'difficultyTies' => $ties] = $this->scenarios(['sorts', 'difficultyTies']);

        self::assertSame([
            'oldest' => ['p5', 'p4', 'p3', 'p2', 'p1'],
            'latest' => ['p5', 'p4', 'p3', 'p2', 'p1'],
            'name' => ['p2', 'p4', 'p3', 'p1', 'p5'],
            // Equal piece counts by name
            'pieces_asc' => ['p4', 'p2', 'p5', 'p3', 'p1'],
            'pieces_desc' => ['p3', 'p1', 'p5', 'p2', 'p4'],
            // No brand last; one brand by name - a card without its name (p5, re-rendered by a stream) after the named ones
            'brand' => ['p4', 'p1', 'p2', 'p3', 'p5'],
            // A short code is a small number
            'ean' => ['p4', 'p1', 'p3', 'p2', 'p5'],
            'easiest' => ['p4', 'p1', 'p3', 'p2', 'p5'],
            'hardest' => ['p3', 'p1', 'p4', 'p2', 'p5'],
            'recent' => ['p1', 'p2', 'p3', 'p4', 'p5'],
        ], $facts);

        // Easiest / Hardest: equal scores and the puzzles not rated yet (last either way) by name, not by when added
        self::assertSame([
            'easiest' => ['t5', 't2', 't1', 't4', 't3'],
            'hardest' => ['t2', 't1', 't5', 't4', 't3'],
        ], $ties);
    }

    public function testTheSortIsRememberedPerCollectionAndFailsQuietly(): void
    {
        ['remembered' => $facts] = $this->scenarios(['remembered']);

        self::assertSame('name', $facts['stored']);
        // The button says it, one tick stands in its list
        self::assertSame(['value' => 'name', 'words' => 'name', 'ticks' => 1, 'order' => ['p2', 'p4', 'p3', 'p1', 'p5']], $facts['restored']);
        self::assertSame('', $facts['otherCollection']);
        // A remembered sort the page does not offer (a lapsed member's "Easiest") is not applied
        self::assertSame(['value' => '', 'order' => ['p1', 'p2', 'p3', 'p4', 'p5']], $facts['unknownOption']);
        // The order is no filter: "Clear all" leaves it
        self::assertSame(['stored' => 'hardest', 'order' => ['p3', 'p1', 'p4', 'p2', 'p5']], $facts['afterClear']);
        // A storage that throws: the sort still works
        self::assertSame(['p4', 'p2', 'p5', 'p3', 'p1'], $facts['failing']);
    }

    /**
     * A big collection (300 cards, 5 chunks of the DOM catching up - the behaviour; jsdom cannot tell how fast a browser
     * is, and the 1,754 cards it had before only made it ~40 s slower in CI, 2026-12-12)
     */
    public function testSortingABigCollectionPaintsAtOnceAndTheDomFollows(): void
    {
        ['big' => $facts] = $this->scenarios(['big']);

        self::assertSame(300, $facts['cards']);
        // At once: the CSS order shows the sort, no card is moved yet
        self::assertSame(0, $facts['movesAtOnce']);
        self::assertSame(['p0', 'p179', 'p58'], $facts['sortedRight']);
        self::assertSame(['p0', 'p1', 'p2'], $facts['domAtOnce']);
        // Then the DOM (focus, screen readers) is the order that is seen, and no CSS order is left
        self::assertTrue($facts['domMatches']);
        self::assertSame(0, $facts['left']);
        self::assertSame(1, $facts['stillSelected']);
        // Moving the cards changes no selection: the selection controller recounts nothing (it did once per chunk)
        self::assertSame(0, $facts['recountsWhileMoving']);
        self::assertSame(0, $facts['movesSameOrder']);
        self::assertTrue($facts['secondSortWins']);
        self::assertTrue($facts['backToPage']);
        self::assertSame(150, $facts['visibleSolved']);
        // A Turbo Stream removing the selected card: one recount - the selection is empty, "Total found" one less
        self::assertSame(['recounts' => 1, 'selected' => 0, 'barHidden' => true, 'visibleCount' => '299'], $facts['afterRemoval']);
    }

    /**
     * docs/features/multi-box/README.md "As built: part 4"
     */
    public function testAFullBoxIsOneCardUntilSomebodyAsksForItsPuzzles(): void
    {
        ['box' => $facts] = $this->scenarios(['box']);

        self::assertSame(['p1', 'happy days', 'p3', 'p5'], $facts['page']);
        // The puzzles are counted, not the cards
        self::assertSame('5', $facts['count']);

        // One by one: right behind the box in its order, also in the DOM
        self::assertSame(['p1', 'happy days', 'p4', 'p2', 'p3', 'p5'], $facts['opened']);
        self::assertSame('true', $facts['expanded']);
        self::assertSame($facts['opened'], $facts['openedInTheDom']);
        self::assertSame($facts['page'], $facts['closed']);

        self::assertSame([
            // Where its last added puzzle is
            'oldest' => ['p5', 'happy days', 'p3', 'p1'],
            // By the name of the box
            'name' => ['happy days', 'p3', 'p1', 'p5'],
            'pieces_asc' => ['happy days', 'p5', 'p3', 'p1'],
            'pieces_desc' => ['p3', 'p1', 'p5', 'happy days'],
            // A box has no difficulty: its puzzles one by one
            'hardest' => ['p3', 'p1', 'p4', 'p2', 'p5'],
            'recent' => ['p1', 'happy days', 'p3', 'p5'],
        ], $facts['sorts']);

        // A filter asks about single puzzles
        self::assertSame(['p1', 'p4', 'p5'], $facts['filtered']);
        self::assertSame($facts['page'], $facts['unfiltered']);
        self::assertSame('5', $facts['countAfter']);

        self::assertSame(['p2', 'p4'], $facts['ticked']);
        self::assertSame(['picked' => ['p2'], 'checked' => false, 'indeterminate' => true], $facts['oneLeftOut']);
        self::assertSame(['p2', 'p4'], $facts['tapped']);
        self::assertSame([], $facts['cleared']);

        self::assertSame([false, '2'], $facts['lent']);
        self::assertSame([true, '0'], $facts['returned']);

        self::assertSame($facts['page'], $facts['redrawn']);
        self::assertSame(['p1', 'p2', 'p3', 'p5'], $facts['takenApart']);
    }

    /**
     * After a loan the page loads itself again: a box somebody opened stays open (assets/stay_in_place.js hands it over).
     */
    public function testAnOpenedBoxIsOpenAgainOnThePageThatLoadsItselfAgain(): void
    {
        ['boxStaysOpen' => $facts] = $this->scenarios(['boxStaysOpen']);

        $closed = ['seen' => ['p1', 'happy days', 'p3', 'p5'], 'dom' => ['p1', 'p2', 'p3', 'p4', 'p5'], 'said' => 'false', 'kept' => ''];
        $opened = ['seen' => ['p1', 'happy days', 'p4', 'p2', 'p3', 'p5'], 'dom' => ['p1', 'p4', 'p2', 'p3', 'p5'], 'said' => 'true', 'kept' => 'b1'];
        self::assertSame([
            'closed' => $closed,
            'opened' => $opened,
            // Same rows in the same order, also in the DOM
            'again' => $opened,
            'closedAgain' => array_replace($closed, ['dom' => $opened['dom']]),
            // The box somebody opened is not on this list any more
            'gone' => array_replace($closed, ['kept' => 'another-box']),
        ], $facts);
    }

    /**
     * Lent from a row of an open box: its card says "1 lent" and can be a line higher, the row stays (assets/held_row.js).
     */
    public function testTheRowStaysWhenTheCardOfItsBoxGrows(): void
    {
        ['boxGrowsAboveARow' => $facts] = $this->scenarios(['boxGrowsAboveARow']);

        self::assertSame(['lent' => [21], 'again' => [], 'returned' => [-21]], $facts);
    }

    public function testAFilteredBoxStaysOneCardWhileAllOfItsPuzzlesPass(): void
    {
        ['boxFilters' => $facts] = $this->scenarios(['boxFilters']);
        // "Total found" counts puzzles, "Select all" takes the ones that pass: both ask the puzzles' cards
        $list = static fn (array $seen, array $puzzles): array => ['seen' => $seen, 'count' => (string) count($puzzles), 'all' => $puzzles, 'nothing' => $puzzles === []];

        $page = $list(['p1', 'happy days', 'p3', 'p5'], ['p1', 'p2', 'p3', 'p4', 'p5']);
        $box = $list(['happy days'], ['p2', 'p4']);
        // A card drawn again by a stream carries no lent and no solved state, no filter hides it
        $boxAndRedrawn = $list(['happy days', 'p5'], ['p2', 'p4', 'p5']);
        self::assertSame([
            'page' => $page,
            'brandOfAll' => $box,
            'brandOfNone' => $list(['p1'], ['p1']),
            'lentAll' => $boxAndRedrawn,
            'lentAndSolvedSome' => $list(['p4', 'p5'], ['p4', 'p5']),
            'solvedSome' => $list(['p1', 'p4', 'p5'], ['p1', 'p4', 'p5']),
            'offersAll' => $box,
            'difficultySome' => $list(['p2'], ['p2']),
            'piecesAll' => $box,
            'typedOne' => $list(['p2'], ['p2']),
            // The name of a box finds its puzzles, and the other filters still ask each of them
            'typedBox' => $box,
            'typedBoxOpened' => $list(['happy days', 'p4', 'p2'], ['p2', 'p4']),
            'typedBoxSolvedSome' => $list(['p2'], ['p2']),
            'typedBoxByDifficulty' => $list(['p4', 'p2'], ['p2', 'p4']),
            'typedNothing' => $list([], []),
            'again' => $page,
        ], $facts);
    }

    public function testARangeAndAllTakeTheBoxesOneSeesAndTheDialogFollowsTheCollection(): void
    {
        ['boxRange' => $range, 'boxChoice' => $choice] = $this->scenarios(['boxRange', 'boxChoice']);

        self::assertSame(['p3', 'p5'], $range['besideTheBox']);
        self::assertSame(['p1', 'p2', 'p3', 'p4'], $range['overTheBox']);
        self::assertSame(['p1', 'p2', 'p3', 'p4', 'p5'], $range['all']);
        // A puzzle on both tabs of lend/borrow: ticked once, both rows show it, and either one unticks it
        self::assertSame([[['p5'], 2], [[], 0]], $range['twoRows']);
        // "Select all" on one tab: counted and sent once, ticked on both
        self::assertSame([true, true, true, true], $range['allOnOneTab']);
        self::assertSame([['p5'], 1], $range['oneRowLeft']);

        // Where this puzzle is already the rest of the box is meant, elsewhere this puzzle alone
        self::assertSame(['box-1', '', 'box-1', ''], $choice['answers']);
        self::assertSame('box-1', $choice['chosen']);
        self::assertSame('box-1', $choice['sentBack']);
    }

    /**
     * rows_in_steps.js: every row is in the page, 50 show. The search, the filters, the sorts and "Select all" know all of them.
     */
    public function testALongListShowsFiftyRowsAndTheRestOnATap(): void
    {
        ['steps' => $facts] = $this->scenarios(['steps']);
        $list = static fn (int $rows, string $first, string $last, null|string $button, null|string $count, bool $all, string $found): array
            => ['rows' => $rows, 'first' => $first, 'last' => $last, 'button' => $button, 'count' => $count, 'all' => $all, 'found' => $found];
        $page = $list(50, 'n1', 'n50', 'Show 50 more', '50 of 120', true, '120');

        self::assertSame($page, $facts['page']);
        self::assertTrue($facts['handedOver']);
        self::assertSame([...$list(100, 'n1', 'n100', 'Show 20 more', '100 of 120', false, '120'), 'focus' => 'n51'], $facts['more']);
        self::assertSame('100 of 120', $facts['said']);

        // The same choice again keeps the rows, another one is another list
        self::assertSame(100, $facts['sameAgain']);
        self::assertSame($list(50, 'n1', 'n99', 'Show 10 more', '50 of 60', false, '60'), $facts['filtered']);
        self::assertSame(60, $facts['pickedOfFiltered']);
        self::assertSame($page, $facts['unfiltered']);
        self::assertSame($list(50, 'n120', 'n71', 'Show 50 more', '50 of 120', true, '120'), $facts['sorted']);
        self::assertSame([...$list(120, 'n120', 'n1', null, null, false, '120'), 'focus' => 'n70'], $facts['everything']);
        self::assertSame(120, $facts['stillEverything']);
        self::assertSame($page, $facts['pageOrder']);

        // Two rows left, the next two came up
        self::assertSame($list(50, 'n3', 'n52', 'Show 50 more', '50 of 118', true, '118'), $facts['removed']);

        // A box of four is one row; opened it stays one, a filter takes it apart
        self::assertSame($list(50, 'happy days', 'n52', 'Show 50 more', '53 of 120', true, '120'), $facts['box']);
        self::assertSame($list(54, 'happy days', 'n52', 'Show 50 more', '53 of 120', true, '120'), $facts['boxOpened']);
        self::assertSame($list(50, 'n2', 'n100', 'Show 10 more', '50 of 60', false, '60'), $facts['boxApart']);

        self::assertSame($list(50, 'n1', 'n50', 'Show 1 more', '50 of 51', false, '51'), $facts['fiftyOne']);
        self::assertSame($list(50, 'n1', 'n51', null, null, false, '50'), $facts['fifty']);

        self::assertSame(100, $facts['back']);
        self::assertSame(100, $facts['backAfterAFilter']);
        self::assertIsArray($facts['backToTheFilteredRows']);
        self::assertSame([60, '60'], [$facts['backToTheFilteredRows']['rows'], $facts['backToTheFilteredRows']['found']]);
    }

    public function testTheTickedPuzzlesAndTheFiltersKeepOutOfEachOthersWay(): void
    {
        // Escape closes the open filters first, the next one unticks
        self::assertSame(['escape' => ['ticked' => 1, 'is-panel-open' => 1, 'show' => 1, 'closed' => 0, 'count' => '4 puzzles', 'cameBack' => ['3 puzzles', ''], 'undone' => '4 puzzles']], $this->scenarios(['escape']));
    }

    public function testThePillsShowWhatTheFieldsHoldAndTheAddressKeepsIt(): void
    {
        ['pills' => $facts] = $this->scenarios(['pills']);

        $all = ['p1', 'p2', 'p3', 'p4', 'p5'];
        $rest = ['Solved or not', 'At home or lent out'];

        // Nothing chosen: every filter once, the address as it came
        $nothing = ['row' => ['Filters00 active', 'Pieces', 'Difficulty', ...$rest, 'On the marketplace'], 'shown' => $all, 'address' => '?return=x', 'button' => 'Show 5 puzzles', 'clear' => false];
        self::assertSame($nothing, $facts['start']);

        // The chosen ones first, one pill for each level
        self::assertSame([
            'row' => ['Filters33 active', '1000 pieces', 'Very easy', 'Unknown', ...$rest, 'On the marketplace'],
            'shown' => ['p1', 'p3'],
            'address' => '?return=x&pieces=990-1010&difficulty=1%2C0',
            'button' => 'Show 2 puzzles',
            'clear' => true,
        ], $facts['chosen']);
        self::assertSame('Remove filter 1000 pieces', $facts['label']);

        self::assertIsArray($facts['pressed']);
        self::assertSame(['Filters33 active', '1000 pieces', 'Unknown', '+On the marketplace', ...$rest], $facts['pressed']['row']);
        self::assertSame(['p1'], $facts['pressed']['shown']);
        self::assertSame('Show 1 puzzle', $facts['pressed']['button']);
        self::assertSame('On the marketplace', $facts['pressed']['focus'], 'the pill just pressed keeps the focus');

        self::assertIsArray($facts['ownRange']);
        self::assertSame(['Filters22 active', '400+ pieces', 'Unknown', ...$rest, 'On the marketplace'], $facts['ownRange']['row']);

        // The list answers at once, the address when the typing stops
        self::assertSame(['atOnce' => ['p3'], 'address' => '?return=x&pieces=400-&difficulty=0&q=garden'], $facts['typed']);

        // Back, and the copy of a page: the same filters, no pill twice
        self::assertIsArray($facts['back']);
        self::assertSame($facts['ownRange']['row'], $facts['back']['row']);
        self::assertSame([['p3'], 'garden', '400'], [$facts['back']['shown'], $facts['back']['typed'], $facts['back']['from']]);
        self::assertSame($facts['ownRange']['row'], $facts['copy']);

        // "Clear all" is about the filters: what is typed stays
        self::assertSame([...$nothing, 'shown' => ['p3'], 'address' => '?return=x&q=garden', 'button' => 'Show 1 puzzle', 'typed' => 'garden'], $facts['cleared']);

        self::assertIsArray($facts['junk']);
        self::assertSame([$nothing['row'], $all], [$facts['junk']['row'], $facts['junk']['shown']]);

        // A filter that cannot change the list is not offered, until it can
        self::assertSame(['Filters00 active', 'Pieces', 'Difficulty', 'On the marketplace'], $facts['nothingLent']);
        self::assertSame(['Filters00 active', 'Pieces', 'Difficulty', 'At home or lent out', 'On the marketplace'], $facts['oneLent']);
    }

    /** docs/design-system/filters.md "Remember my filters" */
    public function testTheListOpensWithTheFiltersFromLastTime(): void
    {
        $facts = $this->scenarios(['rememberMine'])['rememberMine'];
        $of = static function (string $moment, string ...$names) use ($facts): array {
            self::assertIsArray($facts[$moment]);

            return array_map(static fn (string $name): mixed => $facts[$moment][$name] ?? null, $names);
        };

        // Nothing is kept before the switch is on, and what was typed never is
        self::assertSame([false, 0, '3 of 5 puzzles'], $of('offAtFirst', 'isOn', 'entries', 'count'));
        self::assertSame('solved=1&lent=1', $facts['written']);
        self::assertSame(['searched' => null, 'laidOut' => 36, 'changed' => null, 'laidOutAgain' => 78, 'byLink' => 83], $facts['rooms'], 'The height of the pills that are kept, of no others');

        // The next visit, and the rows are let in
        self::assertSame([['p4', 'p5'], '2 of 5 puzzles', ['filter-solved-1', 'filter-lent-1'], true, true, '?solved=1&lent=1', false], $of('next', 'shown', 'count', 'pills', 'note', 'isOn', 'address', 'waits'));
        self::assertSame(['note' => false, 'kept' => 'solved=1'], $facts['touched'], 'Changed = not from last time any more');
        self::assertSame(['', true, '5', false], $of('cleared', 'kept', 'isOn', 'count', 'note'));
        self::assertSame([
            'opened' => true,
            'byLink' => false,
            'back' => true,
            'backAgain' => true,
            'backToTheLink' => false,
            'refreshed' => true,
            'changed' => false,
            'backToTheChanged' => false,
        ], $facts['line'], 'Back brings the page as it was left, or its rows would move up by the height of the line');
        self::assertSame([['p1'], ['filter-pieces-on', 'filter-solved-1'], '?pieces=1000&solved=1', false], $of('pulled', 'shown', 'pills', 'address', 'note'), 'A pull to refresh in the apps is no opening');
        self::assertSame([['p1', 'p2', 'p3', 'p4', 'p5'], [], true, false], $of('afterClear', 'shown', 'pills', 'isOn', 'note'));

        // They hide everything: that is said instead of the line
        self::assertSame(['Hidden by two, they are on', false, '0 of 5 puzzles'], $of('allHidden', 'nothing', 'note', 'count'));
        self::assertSame('Two and typed', $facts['allHiddenAndTyped']);

        // Nothing here has them any more
        self::assertSame([['p1', 'p2', 'p3', 'p4', 'p5'], [], false, ''], $of('gone', 'shown', 'pills', 'note', 'address'));
        self::assertSame([['p2', 'p3', 'p5'], false, '?solved=0'], $of('byLink', 'shown', 'note', 'address'), 'A link with a filter wins');
        self::assertSame('?pieces=1000', $facts['afterRedirect']);
        self::assertSame([0], $of('off', 'entries'));
        self::assertSame(['shown' => ['p1', 'p2', 'p3', 'p4', 'p5'], 'address' => '', 'count' => '5'], $facts['somebodyElses']);
    }

    /**
     * The filters from last time bring the same rows as the ones chosen by hand, with an offer of a whole box among them
     */
    public function testTheFiltersFromLastTimeFindABox(): void
    {
        $facts = $this->scenarios(['rememberedWithABox'])['rememberedWithABox'];

        self::assertSame(['byHand' => ['p1', 'p3', 'box'], 'remembered' => ['p1', 'p3', 'box'], 'note' => true], $facts);
    }

    public function testAListThatIsNoFlexRowMovesTheCardsAtOnce(): void
    {
        ['block' => $facts] = $this->scenarios(['block']);

        self::assertSame(['p2', 'p4', 'p3', 'p1', 'p5'], $facts['dom']);
        self::assertSame(0, $facts['ordersLeft']);
    }

    /**
     * organization_loan_controller.js on the same page (organization-collections.md O24): the filters, the count and the
     * focus follow a loan or a return, and what happened is said once.
     */
    public function testALoanKeepsTheFiltersTheCountAndTheFocus(): void
    {
        ['loan' => $facts] = $this->scenarios(['loan']);

        self::assertSame(['shown' => ['p1', 'p2', 'p3', 'p4'], 'count' => '4', 'focus' => 'body', 'said' => '', 'grey' => 0, 'inTheBox' => null], $facts['onLoad']);
        self::assertSame(['shown' => ['p1', 'p2', 'p3', 'p4'], 'count' => '4', 'focus' => 'body', 'said' => '', 'grey' => 1, 'inTheBox' => '1'], $facts['windowOpen']);
        self::assertSame(['shown' => ['p1', 'p2', 'p3', 'p4'], 'count' => '4', 'focus' => 'p1', 'said' => 'Lent.', 'grey' => 1, 'inTheBox' => '1'], $facts['lent']);
        self::assertFalse($facts['saidAgain']);
        // "Lent out" is chosen: the returned one leaves the list, the next card has the focus
        self::assertSame(['shown' => ['p1', 'p4'], 'count' => '2', 'focus' => 'p4', 'said' => 'Back.', 'grey' => 1, 'inTheBox' => '1'], $facts['returnedUnderLentOut']);
        // Nothing left to stand on: the chosen filter's pill
        self::assertSame(['shown' => [], 'count' => '0', 'focus' => 'Lent out', 'said' => 'All back.', 'grey' => 0, 'inTheBox' => null], $facts['noneLeft']);
    }

    public function testTheFrameOfTheFocusAfterUndoIsForTheKeyboard(): void
    {
        ['undoRing' => $facts] = $this->scenarios(['undoRing']);

        self::assertSame([['p3', false, true], ['p2', false, true]], $facts['finger'], 'No black frame on the next name for a finger.');
        self::assertSame([['p3', 'the browser decides', true], ['p2', 'the browser decides', true]], $facts['keys']);
    }

    /**
     * assets/taken_off.js (docs/features/undo.md): the card that left at one tap comes back as it was, where it belongs
     * under the filter and the sort of the moment, and nothing else on the list moves.
     */
    public function testACardTakenOffComesBackWhereItBelongs(): void
    {
        ['undo' => $facts] = $this->scenarios(['undo']);

        $all = ['p1', 'p2', 'p3', 'p4', 'p5'];
        // The focus never falls to the top of the page: on the next card's menu, then on the card that is back
        self::assertSame(['seen' => ['p1', 'p3', 'p4', 'p5'], 'count' => '4', 'focus' => 'p3'], $facts['off']);
        self::assertTrue($facts['answer']);
        self::assertSame(['seen' => $all, 'dom' => $all, 'count' => '5', 'focus' => 'p2', 'same' => true, 'ticked' => false, 'look' => false], $facts['back']);

        // A ticked box whose puzzle goes is off the page, the rest stays ticked; back, it is half ticked and can be ticked whole
        self::assertSame([[['p2', 'p4'], true], [['p2'], 'no box'], [['p2'], 'half'], [['p2', 'p4'], true]], $facts['boxTicks']);

        // Twice, or never taken off: nothing
        self::assertSame([true, $all], $facts['again']);
        self::assertFalse($facts['unknown']);

        self::assertSame(['p1', 'p2', 'p4', 'p5'], $facts['firstOfTwo']);
        self::assertSame($all, $facts['bothOfTwo']);

        self::assertSame(['p2', 'p4', 'p3', 'p1', 'p5'], $facts['sorted']);
        self::assertSame($facts['sorted'], $facts['sortedBack']);
        self::assertSame(['p3', 'p1', 'p5', 'p2', 'p4'], $facts['otherSort']);
        self::assertSame($facts['otherSort'], $facts['otherSortInTheDom']);
        self::assertSame(['p2', 'p3', 'p5'], $facts['hiddenNow']);
        self::assertSame($all, $facts['shownAgain']);

        self::assertSame(['inside' => ['nothing'], 'focus' => 'container'], $facts['empty']);
        self::assertSame(['inside' => ['list'], 'seen' => ['p1'], 'count' => '1', 'focus' => 'p1'], $facts['filled']);

        self::assertSame(['p1', 'happy days', 'p3', 'p5'], $facts['box']);
        self::assertSame(['p1', 'p2', 'p3', 'p5'], $facts['boxApart']);
        self::assertSame([$facts['box'], ['p1', 'happy days', 'p2', 'p3', 'p4', 'p5']], $facts['boxAgain']);

        // "Show 50 more" was tapped once: it stays so
        self::assertSame(['without' => [100, 'n101'], 'back' => [100, 'n100', 'n70']], $facts['steps']);
        self::assertTrue($facts['samePage'], 'Only the address was corrected: the page is still there, and so is its Undo.');
        self::assertFalse($facts['otherPage'], 'Nothing is kept for another page.');
    }

    /**
     * A very long list lets rows go while they are out of sight: ticks, boxes, counts and "Select all" still know them.
     */
    public function testARowThatIsNotInThePageIsStillInTheList(): void
    {
        ['letGo' => $facts] = $this->scenarios(['letGo']);

        self::assertSame(['posted' => 'n1 n2 n3 n4 n5 n10 n11', 'count' => '60', 'box' => 'ticked'], $facts['away']);
        self::assertSame(['posted' => 'n1 n2 n3 n4 n5 n10 n11', 'count' => '60', 'box' => 'ticked', 'ticked' => true, 'look' => true], $facts['back']);
        self::assertSame(['posted' => 'n1 n2 n3 n4 n5 n11', 'count' => '59', 'box' => 'ticked'], $facts['removed']);

        // n2 and n4 of the box are not solved: it comes apart, what is ticked stays ticked
        self::assertSame(['posted' => 'n1 n2 n3 n4 n5 n11', 'count' => '30', 'box' => 'apart'], $facts['solved']);
        self::assertSame(['posted' => '', 'count' => '30', 'box' => 'apart'], $facts['cleared']);
        self::assertSame(implode(' ', array_map(static fn (int $n): string => 'n' . $n, range(1, 59, 2))), is_array($facts['allSolved']) ? $facts['allSolved']['posted'] ?? null : null);
        self::assertSame(['posted' => 59, 'count' => '59', 'box' => 'ticked', 'away' => true], $facts['all']);
    }

    /**
     * "trefl lake" finds the lake of Trefl; whatever a row holds as it was typed ("land cats") finds that and nothing more
     */
    public function testABrandAndANameTypedTogetherFindThePuzzle(): void
    {
        self::assertSame([
            'trefl lake' => 'lake',
            'Lake tref' => 'lake',
            'hills trefl' => 'lake',
            'land lake' => 'sea',
            'land cats' => 'land',
            'refl lake' => '',
            'schmidt lake' => '',
            'lake sea' => '',
        ], $this->scenarios(['brandAndName'])['brandAndName']);
    }

    public function testTheOwnersSearchFindsTheCommentsAndThePeopleOfTheRows(): void
    {
        ['ownWords' => $facts] = $this->scenarios(['ownWords']);

        self::assertSame(['Top shelf' => 'lake', 'Nová' => 'cats', 'trefl shelf' => 'lake', 'cellar' => '', 'laketop' => ''], $facts['before']);
        // A saved comment is found at once - on a row that says none to this person it does not begin to be
        self::assertSame(['shelf' => '', 'cellar' => 'lake'], $facts['after']);
    }

    /** On a phone the sentence lay under the keyboard. The keyboard has no say: nothing moves when it comes or goes */
    public function testWhatIsAboutTheRowsStepsBackWhileASearchFindsNothing(): void
    {
        ['aboveRows' => $facts] = $this->scenarios(['aboveRows']);

        self::assertSame([
            'la: 2 found, there',
            'lag: 1 found, there',
            'lagx: 0 found, back',
            'lagxy: 0 found, back',
            'lag: 1 found, there',
            'x: 0 found, back',
            ': 3 found, there',
        ], $facts['typed']);
        self::assertSame(': 0 found, there', $facts['byFilter'], 'Filters alone: no keyboard is open');
        self::assertSame('la: 0 found, back', $facts['both']);
        self::assertSame(['d-flex d-none', 'd-flex', 'd-flex d-none', 'd-flex', 'd-flex d-none'], $facts['changes'], 'Letter by letter, never something in between');
        self::assertTrue($facts['focus']);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/collection-filter-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(120);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
