<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetBeatYourTime;
use SpeedPuzzling\Web\Results\HomeFeed\BeatYourTime;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Someone was faster than you" (docs/features/home-feed/ranking.md): the statement driven from the 7-day window gives
 * exactly what the statement before it gave (LEGACY_SQL below, the one shipped with phase 2) - for every fixture player
 * as the viewer, with and without blocks, feed mutes and dismissed cards, over finishes that are faster, slower, relax,
 * unfinished, needing verification, of a pair, on a secret puzzle, by a private player, a player opted out of rankings
 * and a player who was faster before.
 */
final class GetBeatYourTimeTest extends KernelTestCase
{
    use HomeFeedSeeding;

    private const array PLAYERS = [
        PlayerFixture::PLAYER_REGULAR,
        PlayerFixture::PLAYER_PRIVATE,
        PlayerFixture::PLAYER_ADMIN,
        PlayerFixture::PLAYER_WITH_FAVORITES,
        PlayerFixture::PLAYER_WITH_STRIPE,
    ];

    // The statement before the rewrite (phase 2, 2026-12-09), with the same fragments
    private const string LEGACY_SQL = <<<'SQL'
WITH my_puzzles AS MATERIALIZED (
    SELECT DISTINCT t.puzzle_id
    FROM puzzle_solving_time t
    WHERE t.player_id = :viewerId
        AND t.puzzling_type = 'solo'
        AND t.seconds_to_solve IS NOT NULL
        AND t.suspicious = false
        AND t.pieces_placed IS NULL
)
SELECT fe.id AS feed_event_id, mine.best AS viewer_seconds, pst.seconds_to_solve
FROM feed_event fe
JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
JOIN my_puzzles ON my_puzzles.puzzle_id = pst.puzzle_id
JOIN player actor ON actor.id = pst.player_id
JOIN puzzle p ON p.id = pst.puzzle_id
CROSS JOIN LATERAL (
    SELECT MIN(m.seconds_to_solve) AS best
    FROM puzzle_solving_time m
    WHERE m.player_id = :viewerId
        AND m.puzzle_id = pst.puzzle_id
        AND m.puzzling_type = 'solo'
        AND m.seconds_to_solve IS NOT NULL
        AND m.suspicious = false
        AND m.pieces_placed IS NULL
        AND m.tracked_at < fe.occurred_at
) mine
WHERE fe.kind = 'finish'
    AND fe.occurred_at >= :since
    AND fe.occurred_at <= :now
    AND pst.puzzling_type = 'solo'
    AND pst.seconds_to_solve IS NOT NULL
    AND pst.suspicious = false
    AND pst.pieces_placed IS NULL
    AND pst.relay_result_id IS NULL
    AND pst.player_id <> :viewerId
    AND actor.ranking_opted_out = false
    AND %public%
    AND %notSecret%
    AND mine.best IS NOT NULL
    AND pst.seconds_to_solve < mine.best
    AND (fe.facts ->> 'prev_best_seconds' IS NULL OR CAST(fe.facts ->> 'prev_best_seconds' AS INT) >= mine.best)
    %hidden%%dismissed%%muted%
ORDER BY fe.occurred_at DESC, fe.id DESC
LIMIT 20
SQL;

    public function testTheRewriteAnswersAsTheStatementBefore(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $database = $container->get(Connection::class);

        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 6');
        self::assertCount(6, $puzzles);

        // Everybody's earlier solo time on every puzzle (3-4 days ago), then newer finishes in the last day: faster and
        // slower, by everybody, with the odd one relax, unfinished, needing verification or of a pair
        $recent = [];

        foreach ($puzzles as $p => $puzzle) {
            foreach (self::PLAYERS as $i => $player) {
                self::insertFeedTime($container, $player, $puzzle, 3000 + 300 * (($i + $p) % 5), 60 * 24 * 3 + 10 * $i);
                $recent[] = self::insertFeedTime($container, $player, $puzzle, 2600 + 250 * (($i * 2 + $p) % 5), 30 + 90 * $i + 7 * $p);
            }
        }

        // A second newer finish of one player, faster again: the row's prev_best_seconds = their own newer time
        $recent[] = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[0], 2000, 20);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[4], 1500, 45, [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        self::backfillHomeFeed($container);

        // The admin's finishes on puzzles 1-3 overtake several viewers: one needs verification, one is unfinished, one
        // relax - each with a feed row, so the read rules are what keeps them out (the writer would skip some)
        $database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => $recent[7]]);
        $database->executeStatement('UPDATE puzzle_solving_time SET pieces_placed = 10 WHERE id = :id', ['id' => $recent[12]]);
        $database->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = NULL WHERE id = :id', ['id' => $recent[17]]);
        // A secret puzzle, and a player opted out of rankings
        $database->executeStatement("UPDATE puzzle SET hide_until = " . TestClock::SQL_NOW . " + INTERVAL '5 days', approved = false WHERE id = :id", ['id' => $puzzles[5]]);
        $database->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $database->executeStatement(
            "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, actor_id, participant_ids, actor_country, competition_id, solving_time_id, listing_id, competition_round_id, pieces_count, weight, facts, created_at)
            SELECT gen_uuid_v7(), 'finish', 'finish:' || t.id, t.tracked_at, t.player_id, jsonb_build_array(t.player_id::text), NULL, NULL, t.id, NULL, NULL, 500, 0, '{}'::jsonb, t.tracked_at
            FROM puzzle_solving_time t WHERE t.id IN (:ids) ON CONFLICT DO NOTHING",
            ['ids' => [$recent[7], $recent[12], $recent[17]]],
            ['ids' => ArrayParameterType::STRING],
        );
        self::assertEquals(3, $database->fetchOne('SELECT COUNT(*) FROM feed_event WHERE solving_time_id IN (:ids)', ['ids' => [$recent[7], $recent[12], $recent[17]]], ['ids' => ArrayParameterType::STRING]));

        $getBeatYourTime = $container->get(GetBeatYourTime::class);
        $compared = 0;
        $nonEmpty = 0;

        foreach (self::PLAYERS as $viewer) {
            TestingViewer::signIn($container, $viewer);
            /** @var list<string> $someEvents */
            $someEvents = $database->fetchFirstColumn("SELECT id FROM feed_event WHERE kind = 'finish' ORDER BY id LIMIT 3");

            foreach ([[[], []], [[$someEvents[0] ?? ''], [PlayerFixture::PLAYER_ADMIN]], [$someEvents, []]] as [$dismissed, $muted]) {
                $expected = $this->legacy($viewer, $dismissed, $muted);
                $actual = array_map(
                    static fn (BeatYourTime $beat): array => [$beat->feedEventId, $beat->viewerSeconds, $beat->seconds],
                    $getBeatYourTime->forViewer($viewer, $dismissed, $muted),
                );

                self::assertSame($expected, $actual, 'Viewer ' . $viewer);
                $compared++;
                $nonEmpty += $actual !== [] ? 1 : 0;
            }
        }

        // A block either way: the blocked player's overtakes are gone for the blocker, the same in both statements
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_ADMIN],
        );
        TestingViewer::signIn($container, PlayerFixture::PLAYER_REGULAR);
        $blocked = $getBeatYourTime->forViewer(PlayerFixture::PLAYER_REGULAR, []);
        self::assertSame($this->legacy(PlayerFixture::PLAYER_REGULAR, [], []), array_map(static fn (BeatYourTime $beat): array => [$beat->feedEventId, $beat->viewerSeconds, $beat->seconds], $blocked));
        self::assertSame([], array_filter($blocked, static fn (BeatYourTime $beat): bool => $beat->player->playerId === PlayerFixture::PLAYER_ADMIN));

        TestingViewer::signOut($container);
        self::assertSame(15, $compared);
        self::assertGreaterThan(3, $nonEmpty, 'The fixture makes too few overtakes to compare anything.');
    }

    /**
     * @param list<string> $dismissed
     * @param list<string> $muted
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function legacy(string $viewerId, array $dismissed, array $muted): array
    {
        $container = self::getContainer();
        $dismissed = array_values(array_filter($dismissed, static fn (string $id): bool => Uuid::isValid($id)));
        $sql = strtr(self::LEGACY_SQL, [
            '%public%' => $container->get(PrivateProfileAccess::class)->sqlIsPublic('actor'),
            '%notSecret%' => PuzzleSecrecy::sqlNotSecret('p'),
            '%hidden%' => $container->get(HiddenPlayers::class)->sqlExclude('pst.player_id'),
            '%dismissed%' => $dismissed === [] ? '' : ' AND fe.id NOT IN (' . implode(', ', array_map(static fn (string $id): string => "'{$id}'::uuid", $dismissed)) . ')',
            '%muted%' => $muted === [] ? '' : ' AND pst.player_id NOT IN (' . implode(', ', array_map(static fn (string $id): string => "'{$id}'::uuid", $muted)) . ')',
        ]);

        /** @var list<array{feed_event_id: string, viewer_seconds: int|string, seconds_to_solve: int|string}> $rows */
        $rows = $container->get(Connection::class)->executeQuery($sql, [
            'viewerId' => $viewerId,
            'now' => TestClock::now()->format('Y-m-d H:i:s'),
            'since' => TestClock::now()->modify('-' . GetBeatYourTime::DAYS . ' days')->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        return array_map(static fn (array $row): array => [$row['feed_event_id'], (int) $row['viewer_seconds'], (int) $row['seconds_to_solve']], $rows);
    }
}
