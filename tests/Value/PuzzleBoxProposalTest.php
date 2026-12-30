<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleBoxContent;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleBoxState;
use SpeedPuzzling\Web\Value\PuzzleBoxWentIn;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * What of a suggested change of a box is news to a box, and what a moderator put in (docs/features/multi-box/README.md
 * "part 8")
 */
final class PuzzleBoxProposalTest extends TestCase
{
    public function testWhatTheBoxHasDropsOut(): void
    {
        $proposal = self::proposal(name: 'Happy Days 6', puzzlesCount: 4, toAdd: ['c', 'd'], toRemove: ['a', 'x']);

        $left = $proposal->leftFor(self::box('Happy Days', 4, ['a', 'b', 'c']));
        self::assertSame('Happy Days 6', $left->name);
        self::assertNull($left->puzzlesCount);
        self::assertSame(['d'], self::ids($left->toAdd));
        self::assertSame(['a'], $left->toRemove);

        self::assertTrue($proposal->leftFor(self::box('Happy Days 6', 4, ['b', 'c', 'd']))->isEmpty());
    }

    public function testTheOtherNamesAreAChangeNotAReplacement(): void
    {
        $shown = new PuzzleBoxNames('Happy Days', null, self::names(['Glückliche Tage', 'de'], ['Veselé dny', 'cs']));
        $proposal = PuzzleBoxProposal::of('Happy Days', self::names(['Glückliche Tage', 'de'], ['Jours heureux', 'fr']), null, $shown, null, [], []);

        self::assertNull($proposal->name, 'the main name stayed');
        // Somebody added another one meanwhile, which is neither asked to go nor in the way
        self::assertFalse($proposal->leftFor(self::box('Happy Days', 2, [], self::names(['Veselé dny', 'cs'], ['Días felices', 'es'])))->isEmpty());
        self::assertTrue($proposal->leftFor(self::box('Happy Days', 2, [], self::names(['Días felices', 'es'], ['Jours heureux', 'fr'])))->isEmpty());
    }

    public function testTheOldMainNameMovesAmongTheOthers(): void
    {
        $proposal = PuzzleBoxProposal::of('Glückliche Tage', self::names(['Happy Days', 'en']), 'de', new PuzzleBoxNames('Happy Days'), null, [], []);

        $left = $proposal->leftFor(self::box('Happy Days', 2, []));
        self::assertSame('Glückliche Tage', $left->name);
        self::assertFalse($left->otherNames->isEmpty(), 'news once it is not the main name any more');
        self::assertTrue($left->changesLanguage);
        self::assertTrue($proposal->leftFor(self::box('Glückliche Tage', 2, [], self::names(['Happy Days', 'en']), 'de'))->isEmpty());
    }

    public function testOnlyWhatNobodySuggestedYetIsFiled(): void
    {
        $waiting = [self::proposal(name: 'Happy Days 6', puzzlesCount: 5, toAdd: ['c']), self::proposal(toRemove: ['a'])];

        $new = self::proposal(name: 'Happy Days 6', puzzlesCount: 4, toAdd: ['c', 'd'], toRemove: ['a'])->notAmong($waiting);
        self::assertNull($new->name);
        self::assertSame(4, $new->puzzlesCount, 'another number is another suggestion');
        self::assertSame(['d'], self::ids($new->toAdd));
        self::assertSame([], $new->toRemove);

        self::assertTrue(self::proposal(name: 'Happy Days 6', toAdd: ['c'])->notAmong($waiting)->isEmpty());
        self::assertSame('Happy Days 7', self::proposal(name: 'Happy Days 7')->notAmong($waiting)->name);
        $withLabel = PuzzleBoxProposal::of(null, null, null, new PuzzleBoxNames('Happy Days'), null, [new PuzzleBoxPlace('c', 'Day 7')], []);
        self::assertSame(['c'], self::ids($withLabel->notAmong($waiting)->toAdd), 'the first one did not say which day');
    }

    /**
     * A main name that waits already, next to another name nobody suggested: half of the names would say something else
     */
    public function testTheNamesAreOnePart(): void
    {
        $shown = new PuzzleBoxNames('Happy Days');
        $waiting = [PuzzleBoxProposal::of('Glückliche Tage', null, null, $shown, null, [], [])];

        $new = PuzzleBoxProposal::of('Glückliche Tage', self::names(['Happy Days', 'en']), null, $shown, null, [], [])->notAmong($waiting);
        self::assertSame('Glückliche Tage', $new->name);
        self::assertFalse($new->otherNames->isEmpty());
    }

    public function testMergedPuzzlesAreTheOnesThatStayed(): void
    {
        $proposal = self::proposal(toAdd: ['c', 'd', 'gone'], toRemove: ['a', 'b'])
            ->withCurrentPuzzles(['a' => 'c', 'b' => 'b', 'c' => 'c', 'd' => 'c', 'gone' => null]);

        self::assertSame(['c'], self::ids($proposal->toAdd));
        self::assertSame(['b'], $proposal->toRemove, 'what belongs in and what does not are one puzzle now');
    }

    public function testApprovedAsItWasSuggested(): void
    {
        $wentIn = self::proposal(name: 'Happy Days 6', puzzlesCount: 3, toAdd: ['c'], toRemove: ['a'])
            ->wentIn(self::box('Happy Days', 2, ['a', 'b']), self::box('Happy Days 6', 3, ['b', 'c']));

        self::assertFalse($wentIn->withChanges);
        self::assertSame('Happy Days 6', $wentIn->name);
        self::assertSame(3, $wentIn->puzzlesCount);
        self::assertSame(['c'], self::ids($wentIn->added));
        self::assertSame(['a'], $wentIn->removed);
        self::assertEquals($wentIn, PuzzleBoxWentIn::fromArray($wentIn->toArray()));
    }

    public function testApprovedWithChangesSaysWhatTheBoxGot(): void
    {
        $proposal = self::proposal(name: 'happy days no 6', puzzlesCount: 3, toAdd: ['c'], toRemove: ['a']);
        $wentIn = $proposal->wentIn(self::box('Happy Days', 2, ['a', 'b']), self::box('Happy Days No6', 2, ['a', 'b', 'c']));

        self::assertTrue($wentIn->withChanges);
        self::assertSame('Happy Days No6', $wentIn->name, 'the name the box has, not the one suggested');
        self::assertNull($wentIn->puzzlesCount);
        self::assertSame(['c'], self::ids($wentIn->added));
        self::assertSame([], $wentIn->removed);

        // Another label than suggested is a change too, a label nobody suggested is not
        $labelled = PuzzleBoxProposal::of(null, null, null, new PuzzleBoxNames('Happy Days'), null, [new PuzzleBoxPlace('c', 'Day 7')], []);
        self::assertTrue($labelled->wentIn(self::box('Happy Days', 2, []), self::box('Happy Days', 2, ['c']))->withChanges);
    }

    public function testNothingWentIn(): void
    {
        $proposal = self::proposal(name: 'Happy Days 6', toAdd: ['c'], toRemove: ['a']);

        // The moderator saved something else
        self::assertTrue($proposal->wentIn(self::box('Happy Days', 2, ['a', 'b']), self::box('Happy Days', 3, ['a', 'b']))->isNothing());
        // The box had the only part that is in it before
        self::assertTrue($proposal->wentIn(self::box('Happy Days', 2, ['a', 'c']), self::box('Happy Days', 2, ['a', 'c', 'd']))->isNothing());
    }

    /**
     * @param list<string> $toAdd
     * @param list<string> $toRemove
     */
    private static function proposal(null|string $name = null, null|int $puzzlesCount = null, array $toAdd = [], array $toRemove = []): PuzzleBoxProposal
    {
        return PuzzleBoxProposal::of($name, null, null, new PuzzleBoxNames('Happy Days'), $puzzlesCount, self::places($toAdd), $toRemove);
    }

    /**
     * @param list<string> $puzzleIds
     */
    private static function box(string $name, int $puzzlesCount, array $puzzleIds, PuzzleNames $others = new PuzzleNames(), null|string $language = null): PuzzleBoxState
    {
        $box = new PuzzleBox(Uuid::uuid7(), 'Any', null, 2, TestClock::now(), Uuid::uuid7());

        return PuzzleBoxState::of($box, [])->changedTo(new PuzzleBoxContent($name, self::places($puzzleIds), [], $puzzlesCount, EanList::fromStored(null), $others, $language));
    }

    /**
     * @param array{string, string} ...$names
     */
    private static function names(array ...$names): PuzzleNames
    {
        return new PuzzleNames(array_values(array_map(static fn (array $name): PuzzleName => new PuzzleName($name[0], $name[1]), $names)));
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<PuzzleBoxPlace>
     */
    private static function places(array $puzzleIds): array
    {
        return array_map(static fn (string $puzzleId): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId), $puzzleIds);
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     * @return list<string>
     */
    private static function ids(array $places): array
    {
        return array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $places);
    }
}
