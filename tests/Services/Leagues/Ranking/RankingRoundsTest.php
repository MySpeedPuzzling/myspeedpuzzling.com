<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Exceptions\RankingAccountTaken;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Message\AnswerRankingWho;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use SpeedPuzzling\Web\Message\EditRanking;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use SpeedPuzzling\Web\Message\SplitRankingPerson;
use SpeedPuzzling\Web\Results\League\Ranking\RankingHead;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingSettingsPreviewer;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * A ranking's lines follow the published results, and who is who holds over every change of them
 * (docs/features/leagues/ranking.md).
 */
final class RankingRoundsTest extends KernelTestCase
{
    use WithRankingData;

    private RankingData $data;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->data = $this->rankingData();
    }

    public function testPublishedIndividualResultsOfTheHomeMakePoints(): void
    {
        $spring = $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900, 'Zoe Field' => ['pieces' => 300], 'Dan Absent' => ['didNotStart' => true]]);
        // Not published, a pairs round, another organizer's event: nothing
        $this->data->results($spring['event'], $this->data->round($spring['event'], 'Semifinal', '2026-03-07 08:00:00', published: false), ['Robin Vale' => ['participant' => $spring['participants']['Robin Vale'], 'seconds' => 1700]]);
        $this->data->round($spring['event'], 'Pairs', '2026-03-07 14:00:00', category: 'duo');
        $this->data->event('Elsewhere', '2026-04-07 10:00:00', ['Robin Vale' => 1000], organizationId: null);

        $ranking = $this->data->ranking();

        self::assertSame(['2026-03-07 Kim Marsh -> P1: 2', '2026-03-07 Robin Vale -> P2: 3', '2026-03-07 Zoe Field -> P3: 1'], $this->data->lines($ranking));
        $line = $this->line($ranking, 'Zoe Field');
        self::assertSame([3, 3, true], [$line->place, $line->fieldSize, $line->unfinished]);
    }

    public function testLinesFollowEveryChangeOfTheResults(): void
    {
        $spring = $this->data->event('Spring', '2026-03-07 23:30:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $this->data->ranking();
        // In the event's own zone it was past midnight
        self::assertSame(['2026-03-08 Kim Marsh -> P1: 1', '2026-03-08 Robin Vale -> P2: 2'], $this->data->lines($ranking));
        $robin = $this->line($ranking, 'Robin Vale')->person?->id->toString();

        $this->data->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 1700 WHERE id = :id', ['id' => $spring['entries']['Kim Marsh']]);
        $this->countRound($ranking, $spring['round']);
        self::assertSame(['2026-03-08 Kim Marsh -> P1: 2', '2026-03-08 Robin Vale -> P2: 1'], $this->data->lines($ranking));
        self::assertSame($robin, $this->line($ranking, 'Robin Vale')->person?->id->toString());

        // Corrected to "did not start", then everything taken back
        $this->data->database->executeStatement('UPDATE competition_participant_round SET result_seconds = NULL, result_did_not_start = true WHERE id = :id', ['id' => $spring['entries']['Kim Marsh']]);
        $this->countRound($ranking, $spring['round']);
        self::assertSame(['2026-03-08 Robin Vale -> P1: 1'], $this->data->lines($ranking));

        $this->data->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => $spring['round']]);
        $this->countRound($ranking, $spring['round']);
        self::assertSame([], $this->data->lines($ranking));
        self::assertSame(0, $this->rowsOf('league_ranking_person', $ranking));
    }

    public function testTheNightlyCheckRepairsWhatNobodyAnnounced(): void
    {
        $spring = $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $ranking = $this->data->ranking();

        $this->data->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => $spring['event']]);
        $this->recalculate($ranking);
        self::assertSame([], $this->data->lines($ranking));

        $this->data->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => $spring['event']]);
        $this->recalculate($ranking);
        self::assertSame(['2026-03-07 Robin Vale -> P1: 1'], $this->data->lines($ranking));
    }

    public function testALeftOutRoundMakesNoPoints(): void
    {
        $spring = $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Autumn', '2026-09-07 10:00:00', ['Robin Vale' => 1800]);
        $ranking = $this->data->ranking();

        $this->data->bus->dispatch(new EditRanking($ranking, 'Riverbend Ranking', null, RankingData::rules(), [$spring['round']]));
        self::assertSame(['2026-09-07 Robin Vale -> P1: 1'], $this->data->lines($ranking));

        $this->data->bus->dispatch(new EditRanking($ranking, 'Riverbend Ranking', null, RankingData::rules(scoring: 'percent_of_best'), []));
        self::assertSame(['2026-03-07 Robin Vale -> P1: 100', '2026-09-07 Robin Vale -> P1: 100'], $this->data->lines($ranking));

        // "We give the points": the rounds make none
        $this->data->bus->dispatch(new EditRanking($ranking, 'Riverbend Ranking', null, RankingData::rules(scoring: 'points_given'), []));
        self::assertSame([], $this->data->lines($ranking));
    }

    public function testOneNameTwiceInOneRoundIsTwoPeople(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Robin Vale#2' => 1900]);
        $this->data->event('Autumn', '2026-09-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1850]);
        $ranking = $this->data->ranking();

        $lines = $this->data->lines($ranking);
        self::assertSame(['2026-03-07 Robin Vale -> P1: 1', '2026-03-07 Robin Vale -> P2: 2'], array_slice($lines, 0, 2));
        self::assertSame('2026-09-07 Robin Vale -> shared_name: 2', $lines[3]);
        self::assertSame(['robin vale'], array_keys($this->data->repository->sharedNames($this->data->league($ranking))));
    }

    public function testANameSharedOnlyAtTheThirdEventSplitsNothingByItself(): void
    {
        $this->data->event('Winter', '2026-01-07 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $ranking = $this->data->ranking();
        $third = $this->data->event('Autumn', '2026-09-07 10:00:00', ['Robin Vale' => 1800, 'Robin Vale#2' => 1900]);
        $this->countRound($ranking, $third['round']);

        self::assertSame([
            '2026-01-07 Robin Vale -> P1: 1',
            '2026-03-07 Robin Vale -> P1: 1',
            '2026-09-07 Robin Vale -> shared_name: 1',
            '2026-09-07 Robin Vale -> shared_name: 2',
        ], $this->data->lines($ranking));
        // What was joined by the name alone is there to be looked at
        self::assertSame(RankingMatch::Name, $this->line($ranking, 'Robin Vale', '2026-03-07')->matchedBy);

        // One is the known Robin, so the other is somebody new - the answer is enough for both
        $known = $this->line($ranking, 'Robin Vale', '2026-01-07')->person;
        self::assertInstanceOf(LeagueRankingPerson::class, $known);
        $waiting = array_values(array_filter($this->points($ranking), static fn (LeagueRankingPoint $line): bool => $line->waitsBecause === RankingWait::SharedName));
        $first = $waiting[0]->points === 200 ? $waiting[0] : $waiting[1];
        $this->data->bus->dispatch(new AnswerRankingWho($ranking, [$first->id->toString() => $known->id->toString()]));

        self::assertSame(['2026-01-07 Robin Vale -> P1: 1', '2026-03-07 Robin Vale -> P1: 1', '2026-09-07 Robin Vale -> P1: 2', '2026-09-07 Robin Vale -> P2: 1'], self::byPerson($this->data->lines($ranking)));
    }

    public function testTheAnswerHoldsWhenTheResultsChangeAndForTheNextEvents(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Anna' => 1800]);
        $autumn = $this->data->event('Autumn', '2026-09-07 10:00:00', ['Anna' => 1800]);
        $ranking = $this->data->ranking();
        self::assertSame(['2026-03-07 Anna -> P1: 1', '2026-09-07 Anna -> first_name_only: 1'], $this->data->lines($ranking));

        $waiting = $this->line($ranking, 'Anna', '2026-09-07');
        $this->data->bus->dispatch(new AnswerRankingWho($ranking, [$waiting->id->toString() => $waiting->likelyPerson?->id->toString()]));
        $this->data->event('October', '2026-10-01 10:00:00', ['Anna' => 1800]);

        // Taken back and published again: the line is a new one, the answer is not asked for again
        $this->data->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => $autumn['round']]);
        $this->countRound($ranking, $autumn['round']);
        $this->data->database->executeStatement("UPDATE competition_round SET results_published_at = '2026-10-02' WHERE id = :id", ['id' => $autumn['round']]);
        $this->recalculate($ranking);

        self::assertSame(['2026-03-07 Anna -> P1: 1', '2026-09-07 Anna -> P1: 1', '2026-10-01 Anna -> P1: 1'], $this->data->lines($ranking));
    }

    public function testOneAnswerIsEnoughForEveryWaitingLineOfAFirstName(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Anna' => 1800]);
        $this->data->event('Summer', '2026-06-07 10:00:00', ['Anna' => 1800]);
        $this->data->event('Autumn', '2026-09-07 10:00:00', ['Anna' => 1800]);
        $ranking = $this->data->ranking();
        $waiting = $this->line($ranking, 'Anna', '2026-06-07');
        $this->data->bus->dispatch(new AnswerRankingWho($ranking, [$waiting->id->toString() => $waiting->likelyPerson?->id->toString()]));

        // Not only once the table is counted the next time - the organiser would see a list that empties by itself
        $answered = ['2026-03-07 Anna -> P1: 1', '2026-06-07 Anna -> P1: 1', '2026-09-07 Anna -> P1: 1'];
        self::assertSame($answered, $this->data->lines($ranking));
        $this->recalculate($ranking);
        self::assertSame($answered, $this->data->lines($ranking));
    }

    public function testAnAccountLinkedLaterMovesTheLinesToItsPerson(): void
    {
        $spring = $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_REGULAR]]);
        $autumn = $this->data->event('Autumn', '2026-09-07 10:00:00', ['Bobby Vale' => 1800]);
        $ranking = $this->data->ranking();
        self::assertSame(2, $this->rowsOf('league_ranking_person', $ranking));

        $this->data->database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_REGULAR, 'id' => $autumn['participants']['Bobby Vale']]);
        $this->countRound($ranking, $autumn['round']);
        self::assertSame(['2026-03-07 Robin Vale -> P1: 1', '2026-09-07 Bobby Vale -> P1: 1'], $this->data->lines($ranking));
        self::assertSame(1, $this->rowsOf('league_ranking_person', $ranking));

        // Disconnected everywhere: no account stays behind on the person
        $this->data->database->executeStatement('UPDATE competition_participant SET player_id = NULL WHERE id IN (:a, :b)', ['a' => $autumn['participants']['Bobby Vale'], 'b' => $spring['participants']['Robin Vale']]);
        $this->recalculate($ranking);
        self::assertSame(0, $this->rowsOf('league_ranking_person', $ranking, 'AND player_id IS NOT NULL'));
        self::assertSame(['2026-03-07 Robin Vale -> P1: 1', '2026-09-07 Bobby Vale -> P2: 1'], $this->data->lines($ranking));
    }

    public function testAnAccountOnANameKnownAlreadyStaysThatPerson(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Autumn', '2026-09-07 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_REGULAR]]);
        $this->data->event('October', '2026-10-01 10:00:00', ['Robin Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_ADMIN]]);
        $ranking = $this->data->ranking();

        $lines = $this->data->lines($ranking);
        // The name alone could be either of the two accounts
        self::assertSame('2026-03-07 Robin Vale -> shared_name: 1', $lines[0]);
        self::assertSame(2, $this->rowsOf('league_ranking_person', $ranking, 'AND player_id IS NOT NULL'));
    }

    public function testMergedAndSplitPeopleStaySoAfterEveryRecalculation(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $autumn = $this->data->event('Autumn', '2026-09-07 10:00:00', ['Bobby Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $this->data->ranking();

        $this->data->bus->dispatch(new MergeRankingPeople($ranking, $this->personId($ranking, 'Robin Vale'), $this->personId($ranking, 'Bobby Vale')));
        $this->data->bus->dispatch(new SplitRankingPerson($ranking, $this->personId($ranking, 'Kim Marsh', '2026-03-07'), [$this->line($ranking, 'Kim Marsh', '2026-09-07')->id->toString()]));
        $expected = ['2026-03-07 Kim Marsh -> P1: 1', '2026-03-07 Robin Vale -> P2: 2', '2026-09-07 Bobby Vale -> P2: 2', '2026-09-07 Kim Marsh -> P3: 1'];
        self::assertSame($expected, $this->data->lines($ranking));

        $this->data->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => $autumn['round']]);
        $this->countRound($ranking, $autumn['round']);
        $this->data->database->executeStatement("UPDATE competition_round SET results_published_at = '2026-10-02' WHERE id = :id", ['id' => $autumn['round']]);
        $this->recalculate($ranking);
        self::assertSame($expected, $this->data->lines($ranking));

        // "Bobby" is Robin from now on, and Kim is a name of two people
        $next = $this->data->event('October', '2026-10-01 10:00:00', ['Bobby Vale' => 1800, 'Kim Marsh' => 1900]);
        $this->countRound($ranking, $next['round']);
        self::assertSame(['2026-10-01 Bobby Vale -> P2: 2', '2026-10-01 Kim Marsh -> shared_name: 1'], array_slice($this->data->lines($ranking), 4));

        // Merged again: the name says who it is again
        $this->data->bus->dispatch(new MergeRankingPeople($ranking, $this->personId($ranking, 'Kim Marsh', '2026-03-07'), $this->personId($ranking, 'Kim Marsh', '2026-09-07')));
        self::assertSame('2026-10-01 Kim Marsh -> P1: 1', $this->data->lines($ranking)[5]);
    }

    public function testTwoPeopleOfOneEventAreNeverMerged(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $this->data->ranking();

        $this->expectException(RankingPeopleNotOne::class);
        $this->data->bus->dispatch(new MergeRankingPeople($ranking, $this->personId($ranking, 'Robin Vale'), $this->personId($ranking, 'Kim Marsh')));
    }

    public function testAPersonConnectedToAnAccountKeepsIt(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Autumn', '2026-09-07 10:00:00', ['Bobby Vale' => ['seconds' => 1800, 'player' => PlayerFixture::PLAYER_REGULAR]]);
        $ranking = $this->data->ranking();
        $code = $this->data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($code);

        $robin = $this->personId($ranking, 'Robin Vale');
        $bobby = $this->personId($ranking, 'Bobby Vale');

        // The player is somebody here already: whose account it is is told, and the organiser says whether they are one
        try {
            $this->data->bus->dispatch(new ConnectRankingPerson($ranking, $robin, $code));
            self::fail('Two people of one account');
        } catch (RankingAccountTaken $taken) {
            self::assertSame($bobby, $taken->personId);
        }

        $this->data->bus->dispatch(new MergeRankingPeople($ranking, $bobby, $robin));
        $this->recalculate($ranking);
        self::assertSame(['2026-03-07 Robin Vale -> P1: 1', '2026-09-07 Bobby Vale -> P1: 1'], $this->data->lines($ranking));
        self::assertSame(1, $this->rowsOf('league_ranking_person', $ranking, 'AND player_id IS NOT NULL'));
    }

    public function testAFileImportedAgainReplacesOnlyItsOwnLines(): void
    {
        $this->data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $ranking = $this->data->ranking();
        $first = Uuid::uuid7()->toString();
        $second = Uuid::uuid7()->toString();
        $this->import($ranking, $first, [RankingData::imported('Robin Vale', 'Old Cup', '2025-03-01', 40), RankingData::imported('Kim Marsh', 'Old Cup', '2025-03-01', 30), RankingData::imported('Kim Marsh', 'Old Cup', '2025-03-01', 20, occurrence: 2)]);
        $this->import($ranking, $second, [RankingData::imported('Robin Vale', 'Older Cup', '2025-01-01', 10)]);

        $before = ['2025-01-01 Robin Vale -> P1: 10', '2025-03-01 Kim Marsh -> P2: 20', '2025-03-01 Kim Marsh -> P3: 30', '2025-03-01 Robin Vale -> P1: 40', '2026-03-07 Robin Vale -> P1: 1'];
        self::assertSame($before, self::byPerson($this->data->lines($ranking)));

        $this->import($ranking, $first, [RankingData::imported('Robin Vale', 'Old Cup', '2025-03-01', 45)], replaces: true);
        self::assertSame(['2025-01-01 Robin Vale -> P1: 10', '2025-03-01 Robin Vale -> P1: 45', '2026-03-07 Robin Vale -> P1: 1'], $this->data->lines($ranking));

        // Counting the rounds again leaves them alone, and they go with their import
        $this->recalculate($ranking);
        self::assertCount(3, $this->data->lines($ranking));
        $this->data->bus->dispatch(new RemoveRankingImport($ranking, $second));
        self::assertSame(['2025-03-01 Robin Vale -> P1: 45', '2026-03-07 Robin Vale -> P1: 1'], $this->data->lines($ranking));
    }

    public function testASeriesHasARankingOfItsOwn(): void
    {
        $this->data->event('Riverbend only', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $this->data->event('Lantern night', '2026-04-07 10:00:00', ['Kim Marsh' => 1800], organizationId: null, seriesId: OrganizationFixture::SERIES_LANTERN_NIGHTS);

        self::assertSame(['2026-04-07 Kim Marsh -> P1: 1'], $this->data->lines($this->data->ranking(name: 'Lantern Ranking', organizationId: null, seriesId: OrganizationFixture::SERIES_LANTERN_NIGHTS)));
        // The organization's ranking takes the events of its series too
        self::assertSame(['2026-03-07 Robin Vale -> P1: 1', '2026-04-07 Kim Marsh -> P2: 1'], $this->data->lines($this->data->ranking()));
    }

    public function testEverySoloRoundWithAPuzzleOfItsOwnIsACompetitionTowardTheMinimum(): void
    {
        // Jan 2026-12-20: two solo rounds of one event with other puzzles are two competitions; a qualifier and its final
        // with the same puzzles stay one
        $double = $this->data->event('Double day', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $this->data->puzzles($double['round'], PuzzleFixture::PUZZLE_500_01);
        $second = $this->data->round($double['event'], 'Afternoon', '2026-03-07 14:00:00');
        $this->data->puzzles($second, PuzzleFixture::PUZZLE_500_02);
        $this->data->results($double['event'], $second, ['Robin Vale' => ['participant' => $double['participants']['Robin Vale'], 'seconds' => 1700]]);

        $final = $this->data->event('Qualifier and final', '2026-04-07 10:00:00', ['Kim Marsh' => 1800, 'Zoe Field' => 1900]);
        $this->data->puzzles($final['round'], PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02);
        $qualifier = $this->data->round($final['event'], 'Qualifier', '2026-04-07 08:00:00');
        $this->data->puzzles($qualifier, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_01);
        $this->data->results($final['event'], $qualifier, ['Zoe Field' => ['participant' => $final['participants']['Zoe Field'], 'seconds' => 1500]]);

        // An event without any puzzle on record: its rounds are one competition
        $unknown = $this->data->event('Puzzle not on record', '2026-05-07 10:00:00', ['Dan Brook' => 1800]);
        $this->data->results($unknown['event'], $this->data->round($unknown['event'], 'Second', '2026-05-07 14:00:00'), ['Dan Brook' => ['participant' => $unknown['participants']['Dan Brook'], 'seconds' => 1700]]);

        // A round without a puzzle on record beside a round with one adds no competition (the coordinator, 2026-12-20)
        $mixed = $this->data->event('Puzzle missing in one round', '2026-05-14 10:00:00', ['Pat Lane' => 1800, 'Lee Moss' => 1900]);
        $recorded = $this->data->round($mixed['event'], 'Recorded', '2026-05-14 14:00:00');
        $this->data->puzzles($recorded, PuzzleFixture::PUZZLE_500_03);
        $this->data->results($mixed['event'], $recorded, ['Pat Lane' => ['participant' => $mixed['participants']['Pat Lane'], 'seconds' => 1700]]);

        // Puzzle sets {1, 2} and {1, 3} are two competitions
        $sets = $this->data->event('Overlapping sets', '2026-05-21 10:00:00', ['Sam Reed' => 3600]);
        $this->data->puzzles($sets['round'], PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02);
        $other = $this->data->round($sets['event'], 'Other set', '2026-05-21 14:00:00');
        $this->data->puzzles($other, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_01);
        $this->data->results($sets['event'], $other, ['Sam Reed' => ['participant' => $sets['participants']['Sam Reed'], 'seconds' => 3500]]);

        $rules = RankingData::rules(needed: 2);
        $ranking = $this->data->ranking($rules);
        $expected = [
            'Dan Brook' => [1, false],
            'Kim Marsh' => [2, true],
            'Lee Moss' => [1, false],
            'Pat Lane' => [1, false],
            'Robin Vale' => [2, true],
            'Sam Reed' => [2, true],
            'Zoe Field' => [1, false],
        ];

        $head = new RankingHead($this->data->league($ranking)->rankingRules(), null, '', '', 'Europe/Prague');
        $view = self::getContainer()->get(RankingReader::class)->view($ranking, $head, null, asOrganiser: true);
        $played = [];

        foreach ([...$view->ranked, ...$view->notRanked] as $person) {
            $played[$person->name] = [$person->row->played, $person->row->place !== null];
        }

        ksort($played);
        self::assertSame($expected, $played);

        // "See the table with these rules" counts the same way
        $preview = self::getContainer()->get(RankingSettingsPreviewer::class)->of($this->data->league($ranking), $rules, [], new DateTimeImmutable('2026-06-01'));
        $previewed = [];

        foreach ([...$preview->table->ranked, ...$preview->table->notRanked] as $row) {
            $previewed[$preview->names[$row->personId]] = [$row->played, $row->place !== null];
        }

        ksort($previewed);
        self::assertSame($expected, $previewed);
    }

    /**
     * @param list<\SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine> $lines
     */
    private function import(string $ranking, string $importId, array $lines, bool $replaces = false): void
    {
        $this->data->bus->dispatch(new ImportRankingPoints($ranking, $importId, $replaces, 'points.csv', $lines, true, PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    private function countRound(string $ranking, string $roundId): void
    {
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRankingRound($ranking, $roundId), [new TransportNamesStamp(['sync'])]);
    }

    private function recalculate(string $ranking): void
    {
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRanking($ranking), [new TransportNamesStamp(['sync'])]);
    }

    /**
     * @return list<LeagueRankingPoint>
     */
    private function points(string $ranking): array
    {
        return $this->data->repository->points($this->data->league($ranking));
    }

    private function line(string $ranking, string $name, null|string $day = null): LeagueRankingPoint
    {
        foreach ($this->points($ranking) as $line) {
            if ($line->name === $name && ($day === null || $line->day->format('Y-m-d') === $day)) {
                return $line;
            }
        }

        self::fail('No line of ' . $name);
    }

    private function personId(string $ranking, string $name, null|string $day = null): string
    {
        $person = $this->line($ranking, $name, $day)->person;
        self::assertInstanceOf(LeagueRankingPerson::class, $person);

        return $person->id->toString();
    }

    private function rowsOf(string $table, string $ranking, string $and = ''): int
    {
        $count = $this->data->database->fetchOne("SELECT COUNT(*) FROM {$table} WHERE league_id = :id {$and}", ['id' => $ranking]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function byPerson(array $lines): array
    {
        sort($lines);

        return $lines;
    }
}
