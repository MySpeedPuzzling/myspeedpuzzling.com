<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Results\OnlineTimingRound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimingRounds;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineRoundPhase;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Where each round of an online event stands on its "Online timing" page, and which one holds the solid button. The fixture's
 * round (60 min) starts in three weeks; a second round of the event is added here.
 */
final class OnlineTimingRoundsTest extends KernelTestCase
{
    private const string FIRST = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string SECOND = '018d0050-0000-0000-0000-0000000001e1';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->sql(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone)
             SELECT :id, competition_id, 'Second', 60, starts_at + INTERVAL '1 day', 'second', timezone FROM competition_round WHERE id = :first",
            ['id' => self::SECOND, 'first' => self::FIRST],
        );
    }

    public function testBeforeTheDay(): void
    {
        [$first, $second] = $this->rounds();

        self::assertSame([OnlineRoundPhase::ToCome, OnlineRoundPhase::NotUsed], [$first->phase, $second->phase]);
        // Nothing is asked today: no solid button
        self::assertSame([false, false], [$first->isMain, $second->isMain]);
        // Nora is going to the event and is not in the round - said of the next round only
        self::assertSame([1, 0], [$first->notEntered, $second->notEntered]);
    }

    public function testWithoutOnlineTimingTheNextRoundIsTheOneToSetUp(): void
    {
        [$first, $second] = $this->rounds([]);

        self::assertSame([OnlineRoundPhase::NotUsed, OnlineRoundPhase::NotUsed], [$first->phase, $second->phase]);
        self::assertSame([true, false], [$first->isMain, $second->isMain]);

        // A round online timing cannot be used for is never offered
        $this->sql('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => self::FIRST]);
        self::assertSame([false, true], array_map(static fn (OnlineTimingRound $round): bool => $round->isMain, $this->rounds([])));
        $this->sql('UPDATE competition_round SET minutes_limit = 60 WHERE id = :id', ['id' => self::FIRST]);

        // Running late: today's round counts though its planned time has passed, until somebody starts it; yesterday's does not
        $this->starts(self::FIRST, '-1 hour');
        self::assertSame([true, false], array_map(static fn (OnlineTimingRound $round): bool => $round->isMain, $this->rounds([])));
        $this->clockStartedAt(TestClock::SQL_NOW . " - INTERVAL '10 minutes'");
        self::assertSame([false, true], array_map(static fn (OnlineTimingRound $round): bool => $round->isMain, $this->rounds([])));
        $this->sql('UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id', ['id' => self::FIRST]);
        $this->starts(self::FIRST, '-1 day');
        self::assertSame([false, true], array_map(static fn (OnlineTimingRound $round): bool => $round->isMain, $this->rounds([])));
    }

    /**
     * Two rounds of one day: the later one is said to be empty too, but not that some people are missing in it
     */
    public function testEveryRoundOfTheDaySaysThatNobodyIsInIt(): void
    {
        $this->starts(self::FIRST, '1 hour');
        $this->starts(self::SECOND, '3 hours');
        $this->useOnlineTiming(self::SECOND);
        $both = [self::FIRST, self::SECOND];

        self::assertSame([[false, 1], [true, 3]], array_map(static fn (OnlineTimingRound $round): array => [$round->isEmpty, $round->notEntered], $this->rounds($both)));

        $this->sql(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_did_not_start) VALUES (:id, :participant, :round, false)',
            ['id' => '018d0050-0000-0000-0000-0000000001e3', 'participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => self::SECOND],
        );
        self::assertSame([[false, 1], [false, 0]], array_map(static fn (OnlineTimingRound $round): array => [$round->isEmpty, $round->notEntered], $this->rounds($both)));

        // Days ahead an empty round is no news
        $this->starts(self::SECOND, '3 days');
        $this->sql('DELETE FROM competition_participant_round WHERE round_id = :id', ['id' => self::SECOND]);
        self::assertFalse($this->rounds($both)[1]->isEmpty);
    }

    public function testARoundOfTodayWaitsForItsStartAndOneStartingWithItToo(): void
    {
        $this->starts(self::FIRST, '5 hours');
        $this->useOnlineTiming(self::SECOND);
        [$first, $second] = $this->rounds([self::FIRST, self::SECOND]);

        self::assertSame([OnlineRoundPhase::Due, OnlineRoundPhase::ToCome], [$first->phase, $second->phase]);
        self::assertSame([true, false], [$first->isMain, $second->isMain]);

        // Two rounds at the same moment: both buttons are solid
        $this->starts(self::SECOND, '5 hours');
        self::assertSame([true, true], array_map(static fn (OnlineTimingRound $round): bool => $round->isMain, $this->rounds([self::FIRST, self::SECOND])));

        // Its planned time has passed and nobody started it
        $this->starts(self::FIRST, '-2 days');
        self::assertSame(OnlineRoundPhase::Due, $this->rounds()[0]->phase);
    }

    public function testAClockThatCountsIsWatchedWheneverTheRoundWasPlanned(): void
    {
        $this->clockStartedAt(TestClock::SQL_NOW . " + INTERVAL '4 minutes'");
        self::assertSame([OnlineRoundPhase::CountingDown, true], [$this->rounds()[0]->phase, $this->rounds()[0]->isMain]);

        $this->clockStartedAt(TestClock::SQL_NOW . " - INTERVAL '20 minutes'");
        self::assertSame([OnlineRoundPhase::Running, true], [$this->rounds()[0]->phase, $this->rounds()[0]->isMain]);

        // Past its limit the round is over, though nobody pressed "End now"
        $this->clockStartedAt(TestClock::SQL_NOW . " - INTERVAL '61 minutes'");
        self::assertSame([OnlineRoundPhase::Finished, false], [$this->rounds()[0]->phase, $this->rounds()[0]->isMain]);
    }

    public function testWhatNobodyConfirmedWaitsForTheReview(): void
    {
        $this->clockStartedAt(TestClock::SQL_NOW . " - INTERVAL '2 hours'");
        self::assertSame([OnlineRoundPhase::Finished, 0], $this->waiting());

        // A tap of an earlier run (a test before the Reset) is not this run's finish
        $this->tap('018d0050-0000-7000-8000-0000000005e1', 'finish.button', "INTERVAL '3 hours'");
        self::assertSame([OnlineRoundPhase::Finished, 0], $this->waiting());

        $this->tap('018d0050-0000-7000-8000-0000000005e2', 'finish.button', "INTERVAL '80 minutes'");
        self::assertSame([OnlineRoundPhase::ToReview, 1], $this->waiting());
        self::assertTrue($this->rounds()[0]->isMain);

        // "I'm not finished": the tap is taken back
        $this->tap('018d0050-0000-7000-8000-0000000005e3', 'finish.button.undone', "INTERVAL '79 minutes'", ['eventId' => '018d0050-0000-7000-8000-0000000005e2']);
        self::assertSame([OnlineRoundPhase::Finished, 0], $this->waiting());

        // A raised hand is a finish only while detection is on
        $this->tap('018d0050-0000-7000-8000-0000000005e4', 'finish.candidate', "INTERVAL '70 minutes'");
        self::assertSame([OnlineRoundPhase::Finished, 0], $this->waiting());
        $this->sql("UPDATE online_round SET detection_mode = 'on' WHERE round_id = :id", ['id' => self::FIRST]);
        self::assertSame([OnlineRoundPhase::ToReview, 1], $this->waiting());
        $this->sql("UPDATE online_round SET detection_mode = 'off' WHERE round_id = :id", ['id' => self::FIRST]);

        // Pieces left reported after the end are confirmed like a time
        $this->sql('UPDATE online_entry SET reported_pieces = 120 WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        self::assertSame([OnlineRoundPhase::ToReview, 1], $this->waiting());

        // Results are out: the round never asks again
        $this->sql('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::FIRST]);
        self::assertSame(OnlineRoundPhase::Finished, $this->rounds()[0]->phase);
        $this->sql('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => self::FIRST]);

        $this->sql("UPDATE online_entry SET review_status = 'confirmed' WHERE id = :id", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        self::assertSame([OnlineRoundPhase::Finished, 0], $this->waiting());
    }

    /**
     * B4 "no silent gaps": who finished an earlier round of the day and has no entry in the next one - matched by person,
     * a pair's Finished counting for every member through its captain's row, said of the next round before its start only
     */
    public function testWhoFinishedAnEarlierRoundOfTheDayAndIsNotInTheNextOne(): void
    {
        // The fixture's clock is 14:00 in Prague: the solo round ran at noon, the pairs round starts at 16:00
        $this->starts(self::FIRST, '-2 hours');
        $this->clockStartedAt(TestClock::SQL_NOW . " - INTERVAL '2 hours'");
        $this->starts(self::SECOND, '2 hours');
        $this->sql("UPDATE competition_round SET category = 'duo' WHERE id = :id", ['id' => self::SECOND]);
        $this->useOnlineTiming(self::SECOND);
        $both = [self::FIRST, self::SECOND];
        $gapOf = fn (): null|array => ($gap = $this->rounds($both)[1]->gap) === null ? null : [$gap->count, $gap->fromRound];

        // Nobody finished yet
        self::assertNull($gapOf());

        // A tap of an earlier run (a test before the Reset) is no finish of this one
        $this->tap('018d0050-0000-7000-8000-0000000006e0', 'finish.button', "INTERVAL '3 hours'");
        self::assertNull($gapOf());

        // Olivia tapped Finished in the run, Arthur has an official time
        $this->tap('018d0050-0000-7000-8000-0000000006e1', 'finish.button', "INTERVAL '90 minutes'");
        $this->sql('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::assertSame([2, 'Online Round'], $gapOf());
        // Said of the next round only
        self::assertNull($this->rounds($both)[0]->gap);

        // Matched by person: Olivia is in the pairs round with Nora, so only Arthur is missing
        $this->sql("INSERT INTO competition_team (id, round_id) VALUES ('018d0050-0000-0000-0000-0000000006f1', :round)", ['round' => self::SECOND]);
        foreach (['018d0050-0000-0000-0000-0000000006f2' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, '018d0050-0000-0000-0000-0000000006f3' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN] as $id => $participant) {
            $this->sql(
                "INSERT INTO competition_participant_round (id, participant_id, round_id, team_id, result_did_not_start) VALUES (:id, :participant, :round, '018d0050-0000-0000-0000-0000000006f1', false)",
                ['id' => $id, 'participant' => $participant, 'round' => self::SECOND],
            );
        }
        self::assertSame([1, 'Online Round'], $gapOf());
        // "Not entered" counts the same one person: the page shows the gap line alone (OnlineLinksControllerTest)
        self::assertSame(1, $this->rounds($both)[1]->notEntered);

        // Did not start is no finish
        $this->sql('UPDATE competition_participant_round SET result_seconds = NULL, result_did_not_start = true WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::assertNull($gapOf());

        // The earlier round a pair's: Olivia's phone holds the pair's entry, and her Finished counts for Arthur too
        $this->sql('DELETE FROM competition_participant_round WHERE round_id = :id', ['id' => self::SECOND]);
        $this->sql("UPDATE competition_round SET category = 'duo' WHERE id = :id", ['id' => self::FIRST]);
        $this->sql("UPDATE competition_round SET category = 'solo' WHERE id = :id", ['id' => self::SECOND]);
        $this->sql("INSERT INTO competition_team (id, round_id, online_captain_round_id) VALUES ('018d0050-0000-0000-0000-0000000006f4', :round, :captain)", ['round' => self::FIRST, 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->sql("UPDATE competition_participant_round SET team_id = '018d0050-0000-0000-0000-0000000006f4', result_did_not_start = false WHERE round_id = :id", ['id' => self::FIRST]);
        self::assertSame([2, 'Online Round'], $gapOf());

        // Taken back, the tap is no finish; the pair's official time on its team is one again
        $this->tap('018d0050-0000-7000-8000-0000000006e2', 'finish.button.undone', "INTERVAL '89 minutes'", ['eventId' => '018d0050-0000-7000-8000-0000000006e1']);
        self::assertNull($gapOf());
        $this->sql("UPDATE competition_team SET result_seconds = 3100 WHERE id = '018d0050-0000-0000-0000-0000000006f4'");
        self::assertSame([2, 'Online Round'], $gapOf());

        // One statement for it - and none for a next round on another day
        $sameDay = $this->statementsOf(fn (): array => $this->rounds($both));
        $this->starts(self::SECOND, '1 day');
        self::assertNull($gapOf());
        self::assertSame($sameDay - 1, $this->statementsOf(fn (): array => $this->rounds($both)));

        // Once the next round has started, the line is gone
        $this->starts(self::SECOND, '2 hours');
        $this->sql("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::SECOND]);
        self::assertNull($gapOf());
    }

    /**
     * Two earlier rounds of the day: whoever finished both is one person, and the line names no single round
     */
    public function testFinishersOfSeveralEarlierRoundsAreCountedOnce(): void
    {
        $third = '018d0050-0000-0000-0000-0000000006f8';
        $this->starts(self::FIRST, '-3 hours');
        $this->clockStartedAt(TestClock::SQL_NOW . " - INTERVAL '3 hours'");
        $this->starts(self::SECOND, '-1 hour');
        $this->useOnlineTiming(self::SECOND);
        $this->sql("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '1 hour' WHERE id = :id", ['id' => self::SECOND]);
        $this->sql(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone)
             SELECT :id, competition_id, 'Third', 60, :at, 'third', timezone FROM competition_round WHERE id = :first",
            ['id' => $third, 'first' => self::FIRST, 'at' => TestClock::now()->modify('2 hours')->format('Y-m-d H:i:s')],
        );
        $this->sql(
            'INSERT INTO online_round SELECT (jsonb_populate_record(o, jsonb_build_object(\'id\', CAST(:new AS text), \'round_id\', CAST(:round AS text)))).* FROM online_round o WHERE o.round_id = :first',
            ['new' => '018d0050-0000-0000-0000-0000000006f9', 'round' => $third, 'first' => self::FIRST],
        );

        // Olivia and Arthur finished the first round, Olivia the second one too
        $this->sql('UPDATE competition_participant_round SET result_seconds = 3000 WHERE round_id = :id', ['id' => self::FIRST]);
        $this->sql(
            "INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start) VALUES ('018d0050-0000-0000-0000-0000000006f7', :participant, :round, 2900, false)",
            ['participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => self::SECOND],
        );

        $gap = $this->rounds([self::FIRST, self::SECOND, $third])[2]->gap;
        self::assertNotNull($gap);
        self::assertSame([2, null], [$gap->count, $gap->fromRound]);
    }

    /**
     * What waits in the rounds is one statement for the whole event, and a round more costs none
     */
    public function testARoundMoreCostsNoStatement(): void
    {
        $one = $this->statementsOf(fn (): array => $this->rounds());
        $this->useOnlineTiming(self::SECOND);

        self::assertSame($one, $this->statementsOf(fn (): array => $this->rounds([self::FIRST, self::SECOND])));
    }

    /**
     * @param list<string> $online
     *
     * @return list<OnlineTimingRound>
     */
    private function rounds(array $online = [self::FIRST]): array
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        $competition = $manager->find(Competition::class, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertNotNull($competition);

        return self::getContainer()->get(OnlineTimingRounds::class)->of($competition, $online);
    }

    /**
     * @return array{OnlineRoundPhase, int}
     */
    private function waiting(): array
    {
        $round = $this->rounds()[0];

        return [$round->phase, $round->toConfirm];
    }

    private function starts(string $roundId, string $in): void
    {
        $this->sql('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['id' => $roundId, 'at' => TestClock::now()->modify($in)->format('Y-m-d H:i:s')]);
    }

    private function clockStartedAt(string $startedAt): void
    {
        $this->sql("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = {$startedAt} WHERE id = :id", ['id' => self::FIRST]);
    }

    /**
     * @param array<string, string> $payload
     */
    private function tap(string $id, string $type, string $ago, array $payload = []): void
    {
        $this->sql(
            "INSERT INTO online_entry_event (id, online_entry_id, device_id, type, client_ms, perf_ms, offset_ms, rtt_ms, payload, received_at_ms)
             VALUES (:id, :entry, 'fixture', :type, EXTRACT(EPOCH FROM " . TestClock::SQL_NOW . " - {$ago}) * 1000, 1, 0, 1, CAST(:payload AS jsonb), 1)",
            ['id' => $id, 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'type' => $type, 'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR)],
        );
    }

    private function useOnlineTiming(string $roundId): void
    {
        $this->sql(
            'INSERT INTO online_round SELECT (jsonb_populate_record(o, jsonb_build_object(\'id\', CAST(:new AS text), \'round_id\', CAST(:round AS text)))).* FROM online_round o WHERE o.round_id = :first',
            ['new' => '018d0050-0000-0000-0000-0000000001e2', 'round' => $roundId, 'first' => self::FIRST],
        );
    }

    /**
     * @param array<string, string> $parameters
     */
    private function sql(string $statement, array $parameters = []): void
    {
        self::getContainer()->get(Connection::class)->executeStatement($statement, $parameters);
    }

    private function statementsOf(callable $read): int
    {
        /** @var DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $read();

        $statements = 0;

        foreach ($holder->getData() as $queries) {
            $statements += is_array($queries) ? count($queries) : 0;
        }

        return $statements;
    }
}
