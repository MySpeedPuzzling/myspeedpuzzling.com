<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ComputePlayerYearRecap;
use SpeedPuzzling\Web\Message\ComputeYearRecapCommunity;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourChip;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourTile;
use SpeedPuzzling\Web\Results\Puzzled\RecapEvent;
use SpeedPuzzling\Web\Results\Puzzled\RecapPuzzle;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The owner's "Puzzled" story (docs/features/puzzled-2026.md): blocked people never show, a private
 * co-puzzler is masked and leaves no trace of who they are, only publicly visible events, secret puzzles and the
 * owner's opt-outs are honoured at read time.
 */
final class GetYearRecapTest extends KernelTestCase
{
    private const int YEAR = 2023;
    private const string OWNER = PlayerFixture::PLAYER_REGULAR;

    private Connection $database;
    private string $friendId;
    private string $secretFriendId;
    private string $blockedId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);

        $this->friendId = YearRecapSeeding::player($this->database, 'recapfriend', name: 'Friendly Fern');
        $this->secretFriendId = YearRecapSeeding::player($this->database, 'recapsecretfriend', private: true, name: 'Quiet Quentin');
        $this->blockedId = YearRecapSeeding::player($this->database, 'recapblocked', name: 'Blocked Bob');

        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::OWNER, 'blocked' => $this->blockedId],
        );

        $owner = self::OWNER;
        // Solves with people: 3 with the blocked one, 2 with the private one, 1 with the friend
        foreach (['2023-02-01', '2023-02-02', '2023-02-03'] as $day) {
            YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_1000_01, $day . ' 10:00:00', team: [$this->blockedId]);
        }

        foreach (['2023-03-01', '2023-03-02'] as $day) {
            YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_1000_02, $day . ' 10:00:00', team: [$this->secretFriendId]);
        }

        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_1000_03, '2023-04-01 10:00:00', team: [$this->friendId]);

        // Events: a public one, an unapproved one, a draft
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_01, '2023-05-01 10:00:00', seconds: 2400, competitionId: CompetitionFixture::COMPETITION_WJPC_2024);
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_02, '2023-05-02 10:00:00', seconds: 2300, competitionId: CompetitionFixture::COMPETITION_UNAPPROVED);
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_03, '2023-05-03 10:00:00', seconds: 2200, competitionId: CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024);
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024]);

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ComputeYearRecapCommunity(self::YEAR));
        $bus->dispatch(new ComputePlayerYearRecap(self::OWNER, self::YEAR));

        TestingViewer::signIn(self::getContainer(), self::OWNER);
    }

    public function testNothingStoredIsNull(): void
    {
        self::assertNull(self::getContainer()->get(GetYearRecap::class)->forOwner(self::OWNER, 2019));
    }

    public function testTheOwnersYear(): void
    {
        $recap = $this->recap();

        self::assertSame(PuzzledTier::Full, $recap->tier);
        self::assertSame(9, $recap->solves);
        self::assertNotNull($recap->personality);
        self::assertNotNull($recap->personalityOneIn);
        self::assertNotNull($recap->community);
        self::assertSame(2200, $recap->speed?->seconds);
        self::assertSame(PuzzleFixture::PUZZLE_500_03, $recap->speed->puzzle->puzzleId);
        self::assertSame(PuzzleFixture::PUZZLE_1000_01, $recap->covers[0]->puzzleId);
        // The owner has more solves than each of the three people they puzzled with
        self::assertSame(75, $recap->percentile);
        self::assertSame(3, $recap->streak?->days);
        self::assertSame('2023-05-01', $recap->streak->from->format('Y-m-d'));
    }

    /**
     * The personality slide says why, in the owner's own numbers: the stored count of the habit that won - never
     * "0 of your 9 puzzles" (a pick the tie order made for a habit the owner does not have shows no reason)
     */
    public function testThePersonalityReasonIsTheWinningHabitsOwnCount(): void
    {
        $recap = $this->recap();
        $personality = $recap->personality;
        self::assertNotNull($personality);

        /** @var string $payload */
        $payload = $this->database->fetchOne('SELECT payload FROM player_year_recap WHERE player_id = :owner AND year = :year', ['owner' => self::OWNER, 'year' => self::YEAR]);
        $stored = YearRecapSeeding::at(json_decode($payload, true), 'habitCounts', $personality->value);
        self::assertIsArray($stored);

        self::assertNotNull($recap->personalityReason);
        self::assertSame($stored['count'], $recap->personalityReason->count);
        self::assertSame($stored['of'], $recap->personalityReason->of);
        self::assertGreaterThan(0, $recap->personalityReason->count);

        $this->database->executeStatement(
            "UPDATE player_year_recap SET payload = jsonb_set(payload, ARRAY['habitCounts', CAST(:habit AS TEXT), 'count'], '0') WHERE player_id = :owner AND year = :year",
            ['habit' => $personality->value, 'owner' => self::OWNER, 'year' => self::YEAR],
        );

        $recap = $this->recap();
        self::assertSame($personality, $recap->personality);
        self::assertNull($recap->personalityReason);
    }

    /**
     * The Polisher (`perfectionist`) was dropped on 2026-12-09: a payload and a snapshot stored before still carry its
     * habit, its count and how many it picked - read until they are recomputed (a card GET never computes, the
     * community snapshot is used while its successor computes). Nothing of it counts: the same pick, reason and
     * "1 in N" as without it, never a crash.
     */
    public function testAnOlderPayloadWithTheDroppedPolisherReadsSafely(): void
    {
        $before = $this->recap();
        self::assertNotNull($before->personality);
        self::assertNotNull($before->personalityOneIn);

        $this->database->executeStatement(
            "UPDATE player_year_recap SET payload = jsonb_set(jsonb_set(payload, '{habits,perfectionist}', '1'), '{habitCounts,perfectionist}', '{\"count\": 9, \"of\": 9}') WHERE player_id = :owner AND year = :year",
            ['owner' => self::OWNER, 'year' => self::YEAR],
        );
        $this->database->executeStatement(
            "UPDATE year_recap_community SET payload = jsonb_set(jsonb_set(payload, '{habits,perfectionist}', payload -> 'habits' -> 'weekender'), '{personalities,perfectionist}', '1000') WHERE year = :year",
            ['year' => self::YEAR],
        );

        $after = $this->recap();
        self::assertSame($before->personality, $after->personality);
        self::assertEquals($before->personalityReason, $after->personalityReason);
        self::assertSame($before->personalityOneIn, $after->personalityOneIn, 'The dropped personality\'s count is no part of "1 in N"');
    }

    public function testABlockedCoPuzzlerIsAbsentAndAPrivateOneMasked(): void
    {
        $recap = $this->recap();

        self::assertCount(2, $recap->coPuzzlers);

        [$masked, $friend] = $recap->coPuzzlers;
        self::assertTrue($masked->isMasked);
        self::assertSame(2, $masked->solves);
        self::assertNull($masked->playerId);
        self::assertNull($masked->code);
        self::assertNull($masked->name);

        self::assertFalse($friend->isMasked);
        self::assertSame($this->friendId, $friend->playerId);
        self::assertSame('recapfriend', $friend->code);
        self::assertSame(1, $friend->solves);

        $everything = serialize($recap) . var_export($recap, true);

        foreach ([$this->secretFriendId, 'recapsecretfriend', 'Quiet Quentin', $this->blockedId, 'recapblocked', 'Blocked Bob'] as $trace) {
            self::assertStringNotContainsStringIgnoringCase($trace, $everything);
        }
    }

    public function testOnlyPubliclyVisibleEvents(): void
    {
        self::assertSame(
            [CompetitionFixture::COMPETITION_WJPC_2024],
            array_map(static fn (RecapEvent $event): string => $event->competitionId, $this->recap()->events),
        );
    }

    public function testASecretPuzzleIsLeftOutAtReadTime(): void
    {
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_1000_01]);

        $recap = $this->recap();

        self::assertNotContains(PuzzleFixture::PUZZLE_1000_01, array_map(static fn (RecapPuzzle $puzzle): string => $puzzle->puzzleId, $recap->covers));
        self::assertNotSame([], $recap->covers);
    }

    public function testThePercentileShowsFromFiftyOn(): void
    {
        // Two people with more solves than the owner: 3 of 6 have fewer - exactly 50
        $this->addBusyPuzzlers(2);
        self::assertSame(50, $this->recap()->percentile);

        // A third one: 3 of 7 (42) - not said at all
        $this->addBusyPuzzlers(1);
        self::assertNull($this->recap()->percentile);
    }

    public function testARecapNewerThanTheSnapshotIsNeverPastEverybody(): void
    {
        // The snapshot: the owner (9 solves, 1 in 9 on a weekend, 3 of 9 at an event), one busy puzzler (12 solves,
        // 4 of 12 on a weekend, no event) and the three co-puzzlers
        $this->addBusyPuzzlers(1);

        // Then somebody puzzles 25 times at an event, 5 of them on a weekend - a recap newer than the snapshot
        $newcomer = YearRecapSeeding::player($this->database, 'recapnewcomer');
        $weekdays = [2, 3, 4, 5, 6, 9, 10, 11, 12, 13, 16, 17, 18, 19, 20, 23, 24, 25, 26, 27];
        $weekends = [7, 8, 14, 15, 21];

        foreach ([...$weekdays, ...$weekends] as $day) {
            YearRecapSeeding::result($this->database, $newcomer, PuzzleFixture::PUZZLE_500_01, sprintf('2023-01-%02d 10:00:00', $day), competitionId: CompetitionFixture::COMPETITION_WJPC_2024);
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ComputePlayerYearRecap($newcomer, self::YEAR));
        $recap = self::getContainer()->get(GetYearRecap::class)->forOwner($newcomer, self::YEAR);

        self::assertNotNull($recap);
        self::assertSame(25, $recap->solves);
        // More solves than all 5 people stored: "more than 99 %", never 100
        self::assertSame(99, $recap->percentile);
        // Weekends (0.2): above the owner, below the busy one - 1 of 1, rank 1.0. Events (1.0): above both stored -
        // also 1.0, never 2 / 1; the tie goes to the earlier personality
        self::assertSame(PuzzledPersonality::Weekender, $recap->personality);
    }

    public function testDatesKeepTheirPrecision(): void
    {
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET finished_at_precision = 'month', finished_at = '2023-05-01 00:00:00' WHERE player_id = :owner AND competition_id = :competition AND finished_at < '2024-01-01'",
            ['owner' => self::OWNER, 'competition' => CompetitionFixture::COMPETITION_WJPC_2024],
        );
        $this->database->executeStatement('UPDATE player_year_recap SET facts_version = 0 WHERE player_id = :owner', ['owner' => self::OWNER]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ComputePlayerYearRecap(self::OWNER, self::YEAR));

        $recap = $this->recap();

        self::assertSame(DatePrecision::Month, $recap->events[0]->datePrecision);
        self::assertSame(DatePrecision::Day, $recap->speed?->datePrecision);
    }

    public function testTheOwnersOptOutsApplyAtReadTime(): void
    {
        $this->database->executeStatement('UPDATE player SET streak_opted_out = true, ranking_opted_out = true WHERE id = :id', ['id' => self::OWNER]);

        $recap = $this->recap();

        self::assertNull($recap->streak);
        self::assertNull($recap->percentile);
    }

    /**
     * The colour mosaic's tiles are resolved when read: a puzzle whose picture or whole puzzle went secret after the
     * recap was computed leaves the mosaic entirely - not even its colour stays
     */
    public function testTheColourMosaicLeavesOutWhatWentSecretSinceTheRecap(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapmosaic');

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03] as $k => $puzzleId) {
            YearRecapSeeding::result($this->database, $playerId, $puzzleId, sprintf('2023-06-0%d 10:00:00', $k + 1));
            YearRecapSeeding::colours($this->database, $puzzleId, [['hex' => '#3366cc', 'share' => 0.7, 'family' => 'blue']], ['blue' => 0.7]);
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ComputePlayerYearRecap($playerId, self::YEAR));
        $before = self::getContainer()->get(GetYearRecap::class)->forOwner($playerId, self::YEAR)?->colours;
        self::assertNotNull($before);
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03], array_map(static fn (RecapColourTile $tile): string => $tile->puzzleId, $before->tiles));
        self::assertSame('blue', $before->chips[0]->family ?? null);
        self::assertSame(RecapColourChip::SWATCHES['blue'], $before->chips[0]->swatch());

        // Not recomputed: the stored payload still names both
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_03]);

        $after = self::getContainer()->get(GetYearRecap::class)->forOwner($playerId, self::YEAR)?->colours;
        self::assertNotNull($after);
        self::assertSame([PuzzleFixture::PUZZLE_500_01], array_map(static fn (RecapColourTile $tile): string => $tile->puzzleId, $after->tiles));
    }

    /**
     * People with 12 solves each, then the community snapshot again (an outdated version is recomputed at once)
     */
    private function addBusyPuzzlers(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $playerId = YearRecapSeeding::player($this->database, 'recapbusy' . substr(Uuid::uuid7()->getHex()->toString(), -8));

            for ($day = 1; $day <= 12; $day++) {
                YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, sprintf('2023-06-%02d 10:00:00', $day));
            }
        }

        $this->database->executeStatement('UPDATE year_recap_community SET facts_version = 0 WHERE year = :year', ['year' => self::YEAR]);
        self::getContainer()->get('doctrine')->getManager()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ComputeYearRecapCommunity(self::YEAR));
    }

    private function recap(): YearRecap
    {
        $recap = self::getContainer()->get(GetYearRecap::class)->forOwner(self::OWNER, self::YEAR);
        self::assertNotNull($recap);

        return $recap;
    }
}
