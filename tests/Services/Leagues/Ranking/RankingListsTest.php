<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueRankingEventPair;
use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Exceptions\RankingAccountTaken;
use SpeedPuzzling\Web\Exceptions\RankingListsChanged;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Message\AnswerRankingEventPair;
use SpeedPuzzling\Web\Message\BringBackRankingPerson;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Message\KeepRankingPeopleApart;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use SpeedPuzzling\Web\Query\GetPlayerIdsOfCodes;
use SpeedPuzzling\Web\Results\League\Ranking\RankingHead;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportPreview;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportRow;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPairFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonView;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingImportPreviewer;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;
use SpeedPuzzling\Web\Value\League\Ranking\RankingReading;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The lists an organiser brings, beside each other and beside the published results (docs/features/leagues/ranking.md
 * "The same list again", "One event from two sources"): what the preview says is what happens, no event counts twice in
 * either order, and every list has its own answer about its names.
 */
final class RankingListsTest extends KernelTestCase
{
    use WithRankingData;

    private RankingData $data;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->data = $this->rankingData();
    }

    public function testAnEventCountsOnceWithTheBestRoundOrEveryRoundCounts(): void
    {
        $cup = $this->data->event('Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1900, 'Kim Marsh' => 1800, 'Zoe Field' => 2000]);
        $second = $this->data->round($cup['event'], 'Afternoon', '2026-03-07 15:00:00');
        $this->data->results($cup['event'], $second, ['Robin Vale' => ['participant' => $cup['participants']['Robin Vale'], 'seconds' => 1000], 'Kim Marsh' => ['participant' => $cup['participants']['Kim Marsh'], 'seconds' => 1100]]);
        $this->data->event('Open', '2026-05-07 10:00:00', ['Robin Vale' => 1800]);

        // The cup gives Kim 3 and 1, Robin 2 and 2
        self::assertSame(['Kim Marsh 3 (1)', 'Robin Vale 3 (2)', 'Zoe Field 1 (1)'], $this->totals($this->data->ranking()));
        self::assertSame(['Robin Vale 5 (3)', 'Kim Marsh 4 (2)', 'Zoe Field 1 (1)'], $this->totals($this->data->ranking(RankingData::rules(eventCounts: RankingEventCounts::EveryRound), 'Every round')));
        // Two rounds are one event for the minimum as well
        self::assertSame(['Robin Vale 3 (2)'], $this->totals($this->data->ranking(RankingData::rules(needed: 2), 'Two events')));
        self::assertSame(['Robin Vale 5 (3)', 'Kim Marsh 4 (2)'], $this->totals($this->data->ranking(RankingData::rules(needed: 2, eventCounts: RankingEventCounts::EveryRound), 'Two rounds')));
    }

    public function testAListFirstAndTheResultsLaterCountOnceAndTheOrganiserIsAsked(): void
    {
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30), RankingData::imported('Sam Reed', 'Spring Cup', '2026-03-07', 20)]);
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)', 'Sam Reed 20 (1)'], $this->totals($ranking));

        $cup = $this->data->event('Spring Cup 2026', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $this->countRound($ranking, $cup['round']);

        // The published results win for those who are in them; Sam is only in the list
        self::assertSame(['Sam Reed 20 (1)', 'Robin Vale 2 (1)', 'Kim Marsh 1 (1)'], $this->totals($ranking));
        self::assertSame(['Spring Cup / Spring Cup 2026 (2), open'], $this->pairs($ranking));

        // "My list counts", "both", and back - and it holds over the nightly check and the same list again
        $this->answer($ranking, RankingPairAnswer::Brought);
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)', 'Sam Reed 20 (1)'], $this->totals($ranking));
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRanking($ranking), [new TransportNamesStamp(['sync'])]);
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)', 'Sam Reed 20 (1)'], $this->totals($ranking));
        $this->answer($ranking, RankingPairAnswer::Both);
        self::assertSame(['Robin Vale 42 (2)', 'Kim Marsh 31 (2)', 'Sam Reed 20 (1)'], $this->totals($ranking));
        $this->answer($ranking, RankingPairAnswer::Same);
        self::assertSame(['Spring Cup / Spring Cup 2026 (2), same'], $this->pairs($ranking));

        // Taken back: the list counts by itself again
        $this->data->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => $cup['round']]);
        $this->countRound($ranking, $cup['round']);
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)', 'Sam Reed 20 (1)'], $this->totals($ranking));
    }

    public function testAListBesideAnEventOfTwoSoloRoundsWithOtherPuzzlesKeepsBothRounds(): void
    {
        // Each solo round with a puzzle of its own counts (2026-12-20), also when a list has the same event
        $cup = $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $this->data->puzzles($cup['round'], PuzzleFixture::PUZZLE_500_01);
        $afternoon = $this->data->round($cup['event'], 'Afternoon', '2026-03-07 15:00:00');
        $this->data->puzzles($afternoon, PuzzleFixture::PUZZLE_500_02);
        $this->data->results($cup['event'], $afternoon, ['Robin Vale' => ['participant' => $cup['participants']['Robin Vale'], 'seconds' => 1700]]);
        $ranking = $this->data->ranking(RankingData::rules(needed: 2));
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Sam Reed', 'Spring Cup', '2026-03-07', 20)]);

        // The published results win: both of Robin's rounds count and make the minimum; Sam is only in the list
        self::assertSame(['Robin Vale 3 (2)'], $this->totals($ranking));

        // "My list counts": the list's one line stands for the event
        $this->answer($ranking, RankingPairAnswer::Brought);
        self::assertSame([], $this->totals($ranking));
    }

    public function testResultsFirstAndTheListLaterIsTheSame(): void
    {
        $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $this->data->ranking();
        $list = [RankingData::imported('Robin Vale', 'Spring cup', '2026-03-07', 40), RankingData::imported('Robin Vale', 'Old Cup', '2025-03-08', 10)];

        self::assertSame([['Spring cup', 'Spring Cup', true]], array_map(static fn (RankingPairFound $pair): array => [$pair->brought['name'], $pair->other['name'], $pair->alike], $this->previewed($ranking, $list)->twice));
        $this->import($ranking, $list);
        self::assertSame(['Robin Vale 12 (2)', 'Kim Marsh 1 (1)'], $this->totals($ranking));
    }

    public function testTheSameListUnderAnotherNameNextToTheOldOneCountsOnce(): void
    {
        $ranking = $this->data->ranking();
        $list = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40), RankingData::imported('Robin Vale', 'Cup 2', '2026-02-10', 42), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)];
        $first = $this->import($ranking, $list);
        $before = $this->data->lines($ranking);

        // The preview sees it is the same one, whatever the file is called
        $preview = $this->previewed($ranking, $list, 'quite another name.csv');
        self::assertSame($first, $preview->replaces?->import->id->toString());
        self::assertSame([0, 3, 0, 0, []], [$preview->newPeople, $preview->unchanged(), $preview->corrected, $preview->newLines(), $preview->twice]);

        // "Add it next to it" all the same: nothing counts twice, and the newer one counts
        $next = $this->previewed($ranking, $list, replaces: '');
        self::assertNull($next->replaces);
        self::assertCount(2, $next->twice);
        self::assertSame(0, $next->newPeople);
        $this->import($ranking, [...$list, RankingData::imported('Robin Vale', 'Cup 3', '2026-03-10', 5)]);
        self::assertSame(['Robin Vale 87 (3)', 'Kim Marsh 30 (1)'], $this->totals($ranking));
        self::assertCount(2, $this->pairs($ranking));

        // In place of the old one: nothing at all changes
        $this->data->bus->dispatch(new ImportRankingPoints($ranking, $first, true, 'points.csv', $list, true, null));
        $this->data->bus->dispatch(new RemoveRankingImport($ranking, $this->imports($ranking)[0] === $first ? $this->imports($ranking)[1] : $this->imports($ranking)[0]));
        self::assertSame($before, $this->data->lines($ranking));
        self::assertSame([], $this->pairs($ranking));
    }

    public function testOneEventInThreeListsIsOnePairThatStaysAsItIsAtTheNextCount(): void
    {
        $ranking = $this->data->ranking();
        $list = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)];
        $lists = [$this->import($ranking, $list), $this->import($ranking, $list), $this->import($ranking, $list)];
        sort($lists);
        $stored = fn (): array => $this->data->database->fetchAllNumeric('SELECT brought, other, people FROM league_ranking_event_pair WHERE league_id = :league', ['league' => $ranking]);

        self::assertSame(['Cup 1 / Cup 1 (2), open'], $this->pairs($ranking));
        $pair = array_values($this->data->repository->eventPairs($this->data->league($ranking)))[0];
        self::assertSame([$lists[0], $lists[1]], [$pair->brought['list'] ?? null, $pair->other['list'] ?? null], 'the same two lists name it, whatever the order of the lines');
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)'], $this->totals($ranking));

        $before = $stored();
        $this->data->bus->dispatch(new RecalculateRanking($ranking), [new TransportNamesStamp(['sync'])]);
        self::assertSame($before, $stored());
    }

    public function testTheAnswerAboutAnEventIsForEverybodyOfItAlsoThoseOfOneSourceOnly(): void
    {
        // Mason did not start in the published rounds, Zoe is not in the list
        $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900, 'Zoe Hart' => 2000]);
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30), RankingData::imported('Mason Jackson', 'Spring Cup', '2026-03-07', 48)]);
        $before = $this->totals($ranking);

        $this->answer($ranking, RankingPairAnswer::Same);
        $results = $this->totals($ranking);
        self::assertSame([], array_values(array_filter($results, static fn (string $row): bool => str_starts_with($row, 'Mason'))), 'the list of this event counts for nobody: ' . implode(', ', $before));
        self::assertCount(3, $results);

        $this->answer($ranking, RankingPairAnswer::Brought);
        self::assertSame(['Mason Jackson 48 (1)', 'Robin Vale 40 (1)', 'Kim Marsh 30 (1)'], $this->totals($ranking), 'the published rounds count for nobody');
    }

    public function testTheAnswerHoldsInEveryListThatHasTheEvent(): void
    {
        $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30)]);
        // A second list has the event too - with Mason, who did not start in the published rounds
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Mason Jackson', 'Spring Cup', '2026-03-07', 48), RankingData::imported('Mason Jackson', 'Autumn Cup', '2026-09-05', 5)]);

        $withResults = array_values(array_filter($this->data->repository->eventPairs($this->data->league($ranking)), static fn (LeagueRankingEventPair $pair): bool => $pair->isResults));
        self::assertCount(1, $withResults, 'one event, whichever list');
        $this->data->bus->dispatch(new AnswerRankingEventPair($ranking, $withResults[0]->id->toString(), RankingPairAnswer::Same));
        self::assertContains('Mason Jackson 5 (1)', $this->totals($ranking), 'only his Autumn Cup counts');
    }

    public function testAnAnswerFollowsAnEventWhoseNameIsPutRightInTheList(): void
    {
        $ranking = $this->data->ranking();
        $import = $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 30)]);
        $cup = $this->data->event('Spring Cup', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $this->countRound($ranking, $cup['round']);
        $this->answer($ranking, RankingPairAnswer::Brought);
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)'], $this->totals($ranking));

        // The list again with the event's full name: the answer goes with it, the old row goes
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup Riverbend', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'Spring Cup Riverbend', '2026-03-07', 30)], again: $import);
        self::assertSame(['Spring Cup Riverbend / Spring Cup (2), brought'], $this->pairs($ranking));
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)'], $this->totals($ranking));
    }

    public function testAListBroughtAgainInPlaceOfItselfStaysTheOlderOne(): void
    {
        $ranking = $this->data->ranking();
        $first = $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 40)]);
        $this->later();
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 45)]);
        self::assertSame(['Robin Vale 45 (1)'], $this->totals($ranking));

        $this->later();
        $this->import($ranking, [RankingData::imported('Robin Vale', 'Spring Cup', '2026-03-07', 41)], again: $first);
        self::assertSame(['Robin Vale 45 (1)'], $this->totals($ranking), 'the list brought second is still the newer one');
    }

    public function testSomebodyOfTheSameNameFromAnotherCountryIsNotLeftOut(): void
    {
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Anna Kowal', 'Cup 1', '2026-01-10', 40, 'pl'), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)]);
        $this->data->bus->dispatch(new RemoveRankingImportedPoints($ranking, $this->person($ranking, 'Anna Kowal')));
        $next = [RankingData::imported('Anna Kowal', 'Cup 2', '2026-02-10', 20, 'cz'), RankingData::imported('Anna Kowal', 'Cup 3', '2026-03-10', 25, 'pl')];

        // Only the one of the country taken out is left out - and the preview names them, with a way back in
        $preview = $this->previewed($ranking, $next);
        self::assertSame([3 => 'Anna Kowal'], $preview->takenOut);
        self::assertSame(['Anna Kowal'], array_values($preview->takenOutPeople));
        $this->import($ranking, $next);
        self::assertSame(['Kim Marsh 30 (1)', 'Anna Kowal 20 (1)'], $this->totals($ranking));
    }

    public function testPuttingAListInPlaceTwiceDoesNothingTheSecondTime(): void
    {
        $ranking = $this->data->ranking();
        $list = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40)];
        $first = $this->import($ranking, $list);
        $longer = [...$list, RankingData::imported('Kim Marsh', 'Cup 2', '2026-02-10', 30)];
        $preview = $this->previewed($ranking, $longer);
        self::assertSame($first, $preview->replaces?->import->id->toString());
        $again = new ImportRankingPoints($ranking, $first, true, 'points.csv', $longer, true, null, $preview->seenLists);

        $this->later();
        $this->data->bus->dispatch($again);
        $lines = $this->data->lines($ranking);
        $this->later();
        $this->data->bus->dispatch($again);
        self::assertSame($lines, $this->data->lines($ranking));

        // A list that says something else after all is still refused: somebody changed it in between
        $this->expectException(RankingListsChanged::class);
        $this->data->bus->dispatch(new ImportRankingPoints($ranking, $first, true, 'points.csv', $list, true, null, $preview->seenLists));
    }

    public function testTheSamePeopleOnOneDayAtAnEventOfAnotherNameAreOnlyAskedAbout(): void
    {
        $this->data->event('Riverbend Evening', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900, 'Zoe Field' => 2000]);
        $this->data->event('Monthly 4', '2026-04-07 10:00:00', ['Robin Vale' => 1800]);
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Robin Vale', 'League night', '2026-03-07', 40), RankingData::imported('Kim Marsh', 'League night', '2026-03-07', 30), RankingData::imported('Robin Vale', 'Monthly 3', '2026-04-07', 5)]);

        // Both count until the organiser says; "Monthly 3" and "Monthly 4" are no one event
        self::assertSame(['Robin Vale 49 (4)', 'Kim Marsh 32 (2)', 'Zoe Field 1 (1)'], $this->totals($ranking));
        self::assertSame(['League night / Riverbend Evening (2), open'], $this->pairs($ranking));
        $this->answer($ranking, RankingPairAnswer::Same);
        self::assertSame(['Robin Vale 9 (3)', 'Kim Marsh 2 (1)', 'Zoe Field 1 (1)'], $this->totals($ranking));
    }

    public function testTwoOrganisersAddingOneListAtOneMomentAddItOnce(): void
    {
        $ranking = $this->data->ranking();
        $list = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40)];
        $seen = LeagueRankingImport::keyOf($this->data->repository->imports($this->data->league($ranking)));
        $by = fn (string $importId): ImportRankingPoints => new ImportRankingPoints($ranking, $importId, false, 'points.csv', $list, true, null, $seen);
        $this->data->bus->dispatch($by($first = Uuid::uuid7()->toString()));
        // The same button twice is no second list
        $this->data->bus->dispatch($by($first));

        try {
            $this->data->bus->dispatch($by(Uuid::uuid7()->toString()));
            self::fail('Added twice');
        } catch (RankingListsChanged) {
            self::assertSame(['2026-01-10 Robin Vale -> P1: 40'], $this->data->lines($ranking));
        }
    }

    public function testAListMayHaveMoreCodesThanAStatementHasParameters(): void
    {
        $code = $this->data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($code);
        $codes = array_map(static fn (int $n): string => 'NOBODY' . $n, range(1, 66000));

        self::assertSame([strtoupper($code) => PlayerFixture::PLAYER_REGULAR], self::getContainer()->get(GetPlayerIdsOfCodes::class)->of([...$codes, strtoupper($code)]));
    }

    public function testTheNameTheOtherWayRoundIsAskedAbout(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Peter Vale' => 1800]);
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Vale Peter', 'Old Cup', '2025-03-01', 40), RankingData::imported('Peter Vale', 'Older Cup', '2024-12-24', 4)]);

        self::assertSame(['2024-12-24 Peter Vale -> P1: 4', '2025-03-01 Vale Peter -> other_order: 40', '2026-03-07 Peter Vale -> P1: 1'], $this->data->lines($ranking));
    }

    public function testNamesAreShownAndHiddenListByList(): void
    {
        $ranking = $this->data->ranking();
        $one = $this->import($ranking, [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40)], names: false);
        $two = $this->import($ranking, [RankingData::imported('Kim Marsh', 'Cup 2', '2026-02-10', 30)], names: false);
        self::assertSame([], $this->totals($ranking, asOrganiser: false));
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)'], $this->totals($ranking));

        $this->data->bus->dispatch(new ShowRankingImportedNames($ranking, $two, true));
        self::assertSame(['Kim Marsh 30 (1)'], $this->totals($ranking, asOrganiser: false));
        $this->data->bus->dispatch(new ShowRankingImportedNames($ranking, $one, true));
        self::assertSame(['Robin Vale 40 (1)', 'Kim Marsh 30 (1)'], $this->totals($ranking, asOrganiser: false));
        $this->data->bus->dispatch(new ShowRankingImportedNames($ranking, $two, false));
        self::assertSame(['Robin Vale 40 (1)'], $this->totals($ranking, asOrganiser: false));
    }

    public function testSomebodyTakenOutStaysOutOfTheNextListUntilTheyAreBroughtBack(): void
    {
        $ranking = $this->data->ranking();
        $list = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)];
        $import = $this->import($ranking, $list);
        $this->data->bus->dispatch(new RemoveRankingImportedPoints($ranking, $this->person($ranking, 'Kim Marsh')));
        $longer = [...$list, RankingData::imported('Kim Marsh', 'Cup 2', '2026-02-10', 31)];

        self::assertSame(['Kim Marsh'], $this->previewed($ranking, $longer)->takenOutNames());
        $this->import($ranking, $longer, again: $import);
        self::assertSame(['Robin Vale 40 (1)'], $this->totals($ranking));

        $takenOut = $this->data->repository->takenOut($this->data->league($ranking));
        self::assertCount(1, $takenOut);
        $this->data->bus->dispatch(new BringBackRankingPerson($ranking, $takenOut[array_key_first($takenOut)]->id->toString()));
        $this->import($ranking, $longer, again: $import);
        self::assertSame(['Kim Marsh 61 (2)', 'Robin Vale 40 (1)'], $this->totals($ranking));
    }

    public function testAnAccountOfSomebodyElseIsRefusedWithWhoseItIsAndNothingChanges(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_REGULAR], 'Kim Marsh' => 1900]);
        $ranking = $this->data->ranking();
        $code = $this->data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($code);

        try {
            $this->data->bus->dispatch(new ConnectRankingPerson($ranking, $this->person($ranking, 'Kim Marsh'), $code));
            self::fail('Connected twice');
        } catch (RankingAccountTaken $taken) {
            self::assertSame($this->person($ranking, 'Robin Vale'), $taken->personId);
        }
    }

    /**
     * "The preview counts" - for every list in the same words as what happens afterwards.
     */
    public function testThePreviewPromisesWhatHappens(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Anna Kowal' => ['seconds' => 1850, 'country' => 'cz']]);
        $ranking = $this->data->ranking();
        $first = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 40), RankingData::imported('Anna Kowal', 'Cup 1', '2026-01-10', 12, country: 'pl'), RankingData::imported('Mia', 'Cup 1', '2026-01-10', 10)];
        $import = $this->import($ranking, $first);
        $second = [RankingData::imported('Robin Vale', 'Cup 1', '2026-01-10', 41), $first[1], $first[2], RankingData::imported('Mia', 'Cup 2', '2026-02-10', 7), RankingData::imported('Sam Reed', 'Cup 2', '2026-02-10', 8)];
        $preview = $this->previewed($ranking, $second);
        $people = count($this->data->repository->people($this->data->league($ranking)));

        self::assertSame([$import, 1, 2, 1, 2, 0], [$preview->replaces?->import->id->toString(), $preview->newPeople, $preview->unchanged(), $preview->corrected, $preview->newLines(), count($preview->diff->gone)]);
        self::assertSame(['Anna Kowal', 'Mia'], array_map(static fn (RankingImportRow $row): null|string => $row->line?->name, $preview->waiting()));
        $this->import($ranking, $second, again: $import);
        self::assertCount($people + 1, $this->data->repository->people($this->data->league($ranking)));
        self::assertSame(['2026-01-10 Anna Kowal -> other_country: 12', '2026-02-10 Mia -> first_name_only: 7'], array_values(array_filter($this->data->lines($ranking), static fn (string $line): bool => !str_contains($line, '-> P'))));
    }

    public function testTwoPeopleWhoMayBeOneStayTwoOnceSaidSo(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_REGULAR], 'Robin V.' => 1900]);
        $this->data->event('Autumn', '2026-09-07 10:00:00', ['Robin V.' => 1900]);
        $ranking = $this->data->ranking();
        $robin = $this->person($ranking, 'Robin Vale');
        $this->data->bus->dispatch(new KeepRankingPeopleApart($ranking, $robin, $this->person($ranking, 'Robin V.')));
        $this->expectException(RankingPeopleNotOne::class);
        $this->data->bus->dispatch(new MergeRankingPeople($ranking, $robin, $this->person($ranking, 'Robin V.')));
    }

    /**
     * @param list<RankingImportedLine> $lines
     *
     * @return string the list's id
     */
    private function import(string $ranking, array $lines, bool $names = true, null|string $again = null): string
    {
        $this->data->league($ranking);
        $id = $again ?? Uuid::uuid7()->toString();
        $this->data->bus->dispatch(new ImportRankingPoints($ranking, $id, $again !== null, 'points.csv', $lines, $names, PlayerFixture::PLAYER_WITH_FAVORITES));

        return $id;
    }

    /**
     * @param list<RankingImportedLine> $lines
     */
    private function previewed(string $ranking, array $lines, string $fileName = 'points.csv', null|string $replaces = null): RankingImportPreview
    {
        $rows = [];

        foreach ($lines as $index => $line) {
            $rows[$index + 2] = [$line->name, $line->eventName, $line->day, (string) intdiv($line->points, 100), (string) $line->country];
        }

        return self::getContainer()->get(RankingImportPreviewer::class)->preview($this->data->league($ranking), new ParticipantSheet(['Name', 'Event', 'Date', 'Points', 'Country'], $rows), $fileName, null, new RankingReading(), $replaces);
    }

    private function later(): void
    {
        self::getContainer()->get(ClockInterface::class)->sleep(3600); // a MockClock moves on at once
    }

    private function countRound(string $ranking, string $roundId): void
    {
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRankingRound($ranking, $roundId), [new TransportNamesStamp(['sync'])]);
    }

    private function answer(string $ranking, RankingPairAnswer $answer): void
    {
        $pairs = $this->data->repository->eventPairs($this->data->league($ranking));
        self::assertCount(1, $pairs);
        $this->data->bus->dispatch(new AnswerRankingEventPair($ranking, $pairs[array_key_first($pairs)]->id->toString(), $answer));
    }

    /**
     * @return list<string>
     */
    private function pairs(string $ranking): array
    {
        $pairs = [];

        foreach ($this->data->repository->eventPairs($this->data->league($ranking)) as $pair) {
            $pairs[] = sprintf('%s / %s (%d), %s', $pair->brought['name'], $pair->other['name'], $pair->people, $pair->answer->value ?? 'open');
        }

        sort($pairs);

        return $pairs;
    }

    /**
     * @return list<string> the ids of its lists
     */
    private function imports(string $ranking): array
    {
        return array_map(static fn (LeagueRankingImport $import): string => $import->id->toString(), $this->data->repository->imports($this->data->league($ranking)));
    }

    private function person(string $ranking, string $name): string
    {
        foreach ($this->data->repository->points($this->data->league($ranking)) as $line) {
            if ($line->name === $name && $line->person !== null) {
                return $line->person->id->toString();
            }
        }

        self::fail('Nobody is ' . $name);
    }

    /**
     * @return list<string> "<name> <points> (<events>)" of everybody with a place, the best first, then by name
     */
    private function totals(string $ranking, bool $asOrganiser = true): array
    {
        $head = new RankingHead($this->data->league($ranking)->rankingRules(), null, '', '', 'Europe/Prague');
        $view = self::getContainer()->get(RankingReader::class)->view($ranking, $head, null, asGuest: !$asOrganiser, asOrganiser: $asOrganiser);

        $ranked = $view->ranked;
        usort($ranked, static fn (RankingPersonView $a, RankingPersonView $b): int => [$b->row->total, $a->name] <=> [$a->row->total, $b->name]);

        return array_map(static fn (RankingPersonView $person): string => sprintf('%s %s (%d)', $person->name, $person->row->total / 100, $person->row->played), $ranked);
    }
}
