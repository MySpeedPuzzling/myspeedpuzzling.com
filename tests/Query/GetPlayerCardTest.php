<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Query\GetComparisonResults;
use SpeedPuzzling\Web\Query\GetPlayerCard;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Results\ComparisonTimeRow;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\ComparisonCriteria;
use SpeedPuzzling\Web\Value\ComparisonKind;
use SpeedPuzzling\Web\Value\ComparisonSubjectRef;
use SpeedPuzzling\Web\Value\SkillTier;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The player card's numbers (docs/features/players-page/README.md, stream S1). Fixtures: PLAYER_WITH_STRIPE has sell/swap
 * items, UserBlockFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE.
 */
final class GetPlayerCardTest extends KernelTestCase
{
    use ComparisonSeeding;

    private GetPlayerCard $query;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetPlayerCard::class);
        $this->database = self::getContainer()->get(Connection::class);
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());
    }

    public function testTheNumbersAreThePrecomputedRow(): void
    {
        $card = $this->query->byPlayerId(PlayerFixture::PLAYER_REGULAR, withActivity: true);

        $row = $this->database->fetchAssociative(
            'SELECT solved_total, pieces_total, best500_seconds, best1000_seconds, last_solved_at FROM community_player_stats WHERE player_id = :id',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertIsArray($row);
        /** @var array{solved_total: int|string, pieces_total: int|string, best500_seconds: null|int|string, best1000_seconds: null|int|string, last_solved_at: null|string} $row */
        self::assertGreaterThan(0, $card->solvedTotal);
        self::assertSame((int) $row['solved_total'], $card->solvedTotal);
        self::assertSame((int) $row['pieces_total'], $card->piecesTotal);
        self::assertSame($row['best500_seconds'] === null ? null : (int) $row['best500_seconds'], $card->best500Seconds);
        self::assertSame($row['best1000_seconds'] === null ? null : (int) $row['best1000_seconds'], $card->best1000Seconds);
        self::assertIsString($row['last_solved_at']);
        self::assertEquals(new DateTimeImmutable($row['last_solved_at']), $card->lastSolvedAt);

        self::assertNotNull($card->monthlySolves);
        self::assertCount(12, $card->monthlySolves);
        self::assertGreaterThanOrEqual(1, $card->busiestMonth());
    }

    public function testTheActivityStripIsLoadedOnlyWhenAsked(): void
    {
        self::assertNull($this->query->byPlayerId(PlayerFixture::PLAYER_REGULAR, withActivity: false)->monthlySolves);
    }

    public function testTheStripsMonthsEndWithTheCurrentOne(): void
    {
        $card = $this->query->byPlayerId(PlayerFixture::PLAYER_REGULAR, withActivity: true);
        $now = new DateTimeImmutable('2026-03-31 23:30:00');

        $bars = $card->activity($now);

        self::assertCount(12, $bars);
        self::assertSame('2025-04', $bars[0]['month']->format('Y-m'));
        self::assertSame('2026-03', $bars[11]['month']->format('Y-m'));
        self::assertSame($card->monthlySolves, array_column($bars, 'solved'));
    }

    /**
     * The number is what the comparison of the two lists - every case below is one a page behind it leaves out, too
     */
    public function testBothSolvedIsTheNumberOfPuzzlesTheirComparisonLists(): void
    {
        $me = $this->seedPlayer('Anna');
        $them = $this->seedPlayer('Ben');
        $day = TestClock::now()->modify('-20 days');
        $count = fn (): int => $this->query->byPlayerId($them, withActivity: false, viewerId: $me)->bothSolvedCount;
        $listed = fn (): int => count(array_unique(array_map(
            static fn (ComparisonTimeRow $row): string => $row->puzzleId,
            self::getContainer()->get(GetComparisonResults::class)->forSubjects(
                ComparisonKind::Solo,
                [ComparisonSubjectRef::player($me), ComparisonSubjectRef::player($them)],
                ComparisonCriteria::fromUserInput(subjectCount: 2, isMember: false),
            ),
        )));

        // Only one of the two
        $this->seedTime($me, $this->seedPuzzle(500), 2000, $day);
        $this->seedTime($them, $this->seedPuzzle(500), 2000, $day);
        self::assertSame(0, $count());

        // Three tries of a puzzle are one puzzle
        $shared = $this->seedPuzzle(500);
        $this->seedTime($me, $shared, 2000, $day);
        $this->seedTime($them, $shared, 2100, $day);
        $this->seedTime($them, $shared, 1900, $day->modify('+1 day'));
        // A secret puzzle that is out already
        $revealed = $this->seedPuzzle(500, hideUntil: TestClock::now()->modify('-1 hour'));
        $this->seedTime($me, $revealed, 2000, $day);
        $this->seedTime($them, $revealed, 2000, $day);
        self::assertSame(2, $count());

        // A time waiting for verification, on either side
        foreach ([true, false] as $mine) {
            $puzzle = $this->seedPuzzle(500);
            $this->seedTime($me, $puzzle, 200, $day, suspicious: $mine);
            $this->seedTime($them, $puzzle, 200, $day, suspicious: !$mine);
        }

        // Solved without a time
        $relax = $this->seedPuzzle(500);
        $this->seedTime($me, $relax, 2000, $day);
        $this->seedTime($them, $relax, null, $day);

        // Still a secret
        $secret = $this->seedPuzzle(500, hideUntil: TestClock::now()->modify('+2 days'));
        $this->seedTime($me, $secret, 2000, $day);
        $this->seedTime($them, $secret, 2000, $day);

        // Together, and the other one also alone
        $together = $this->seedPuzzle(500);
        $this->seedTime($me, $together, 1500, $day, teamId: $this->seedTeam([$me, $them]));
        $this->seedTime($them, $together, 2000, $day);

        self::assertSame(2, $count());
        self::assertSame(2, $listed());

        self::assertSame(0, $this->query->byPlayerId($them, withActivity: false)->bothSolvedCount, 'Nothing for a guest');
        self::assertSame(0, $this->query->byPlayerId($them, withActivity: false, viewerId: $them)->bothSolvedCount, 'Nothing on one\'s own card');
    }

    public function testForSaleIsEveryRowOfTheListAndNothingForABannedSeller(): void
    {
        self::assertSame(0, $this->query->byPlayerId(PlayerFixture::PLAYER_REGULAR, withActivity: false)->forSaleCount);

        $listed = count(self::getContainer()->get(GetSellSwapListItems::class)->byPlayerId(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertGreaterThan(0, $listed);
        self::assertGreaterThan(0, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE player_id = :id AND reserved', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]), 'control: a reserved one is among them');
        self::assertSame($listed, $this->query->byPlayerId(PlayerFixture::PLAYER_WITH_STRIPE, withActivity: false)->forSaleCount);

        $this->database->executeStatement('UPDATE player SET marketplace_banned = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertSame(0, $this->query->byPlayerId(PlayerFixture::PLAYER_WITH_STRIPE, withActivity: false)->forSaleCount);
    }

    public function testTheTierIsOnFiveHundredPiecesAndGoneForARankingOptOut(): void
    {
        $this->seedSkill(PlayerFixture::PLAYER_REGULAR, percentile: 90.0, tier: SkillTier::Expert->value);
        // The one on 1000 pieces is not the card's
        $this->seedSkill(PlayerFixture::PLAYER_REGULAR, percentile: 10.0, tier: SkillTier::Enthusiast->value, pieces: 1000);

        $card = $this->query->byPlayerId(PlayerFixture::PLAYER_REGULAR, withActivity: false);
        self::assertSame(SkillTier::Expert, $card->skillTier);
        self::assertFalse($card->rankingOptedOut);

        $this->database->executeStatement(
            'UPDATE player SET ranking_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );

        $card = $this->query->byPlayerId(PlayerFixture::PLAYER_REGULAR, withActivity: false);
        self::assertTrue($card->rankingOptedOut);
        self::assertNull($card->skillTier);
    }

    public function testAPlayerWithoutAStatsRowYetHasZeros(): void
    {
        $this->database->executeStatement(
            'DELETE FROM community_player_stats WHERE player_id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        $card = $this->query->byPlayerId(PlayerFixture::PLAYER_WITH_FAVORITES, withActivity: true);

        self::assertSame(0, $card->solvedTotal);
        self::assertSame(0, $card->piecesTotal);
        self::assertNull($card->lastSolvedAt);
        self::assertNull($card->monthlySolves);
        self::assertSame(1, $card->busiestMonth());
    }

    public function testABlockedPlayerHasNoCardForTheBlocker(): void
    {
        // Somebody else sees the card
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        $this->query->byPlayerId(PlayerFixture::PLAYER_PRIVATE, withActivity: false);

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $this->expectException(PlayerNotFound::class);
        $this->query->byPlayerId(PlayerFixture::PLAYER_PRIVATE, withActivity: false);
    }

    public function testAnUnknownPlayerIsNotFound(): void
    {
        $this->expectException(PlayerNotFound::class);
        $this->query->byPlayerId(Uuid::uuid7()->toString(), withActivity: false);
    }
}
