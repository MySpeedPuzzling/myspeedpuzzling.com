<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\UnofficialResults;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;

/**
 * Unofficial results of the Online Test Cup's solo round (OnlineRoundsFixture, venue-parts.md §5). seed() publishes the
 * event (the fixture's is a draft) and the round's results and stores one unofficial result as the tests ask for it -
 * accepted by default. ended() puts the round's clock two days back and stopped, so its days for sending in are open.
 * Used by the handler and page tests and the Blocklist / PrivateProfile / Draft / HtmlEscaping canaries.
 */
final class UnofficialResultsScene
{
    public const string RESULTS_PAGE = '/en/events/online-test-cup/results/online-round';
    public const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    public const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    /**
     * @param list<string> $names
     */
    public static function seed(
        Connection $database,
        array $names,
        null|string $playerId = null,
        string $status = 'accepted',
        string $source = 'sent',
        bool $published = true,
        bool $draft = false,
        int $seconds = 4321,
        null|string $note = null,
    ): string {
        $database->executeStatement('UPDATE competition SET is_draft = :draft WHERE id = :id', ['draft' => $draft ? 'true' : 'false', 'id' => self::COMPETITION]);
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . ($published ? TestClock::SQL_NOW : 'NULL') . ' WHERE id = :id',
            ['id' => self::ROUND],
        );

        $id = Uuid::uuid7()->toString();
        $database->executeStatement(
            'INSERT INTO round_unofficial_result (id, competition_id, round_id, player_id, names, seconds, note, source, status, on_the_list, created_at, updated_at)
             VALUES (:id, :competition, :round, :player, :names, :seconds, :note, :source, :status, false, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            [
                'id' => $id,
                'competition' => self::COMPETITION,
                'round' => self::ROUND,
                'player' => $playerId,
                'names' => json_encode($names, JSON_THROW_ON_ERROR),
                'seconds' => $seconds,
                'note' => $note,
                'source' => $source,
                'status' => $status,
            ],
        );

        return $id;
    }

    /**
     * The round's clock ran $daysAgo days ago for its 60 minutes and was stopped: it has ended, and it takes unofficial
     * results for 14 days after (the database default is 0 = off)
     */
    public static function ended(Connection $database, string $roundId = self::ROUND, int $daysAgo = 2): void
    {
        $database->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '{$daysAgo} days', stopwatch_stopped_at = " . TestClock::SQL_NOW . " - INTERVAL '{$daysAgo} days' + INTERVAL '60 minutes' WHERE id = :id",
            ['id' => $roundId],
        );
        $database->executeStatement('UPDATE online_round SET unofficial_days = 14 WHERE round_id = :id', ['id' => $roundId]);
    }
}
