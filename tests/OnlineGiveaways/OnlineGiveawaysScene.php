<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineGiveaways;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;

/**
 * A giveaway of the Online Test Cup (OnlineRoundsFixture, venue-parts.md §6) with one winner and their prize, stored as
 * the draw stores it. seed() publishes the event (the fixture's is a draft) unless asked for a draft; person() adds a
 * row of the event's list linked to a player. Used by the pages test and the Blocklist / PrivateProfile / Draft /
 * HtmlEscaping canaries - the giveaways show on the event page and on every round results page of the event.
 */
final class OnlineGiveawaysScene
{
    public const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    public const string EVENT_PAGE = '/en/events/online-test-cup';
    public const string RESULTS_PAGE = '/en/events/online-test-cup/results/online-round';
    public const string HOSTS_PAGE = '/en/online-competitions/' . self::COMPETITION . '/giveaways';

    /**
     * A row of the event's list (going), linked to $playerId when given
     */
    public static function person(Connection $database, string $name, null|string $playerId = null): string
    {
        $id = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, player_id) VALUES (:id, :name, 'cz', :competition, 'imported', :player)",
            ['id' => $id, 'name' => $name, 'competition' => self::COMPETITION, 'player' => $playerId],
        );

        return $id;
    }

    /**
     * @return string the winner's id
     */
    public static function seed(
        Connection $database,
        string $participantId = OnlineRoundsFixture::PARTICIPANT_CONNECTED,
        string $title = 'Spring Giveaway',
        null|string $prize = 'A 1000-piece puzzle',
        bool $draft = false,
        bool $removed = false,
        bool $replaced = false,
    ): string {
        $database->executeStatement('UPDATE competition SET is_draft = :draft WHERE id = :id', ['draft' => $draft ? 'true' : 'false', 'id' => self::COMPETITION]);

        $giveawayId = Uuid::uuid7()->toString();
        $prizeId = Uuid::uuid7()->toString();
        $winnerId = Uuid::uuid7()->toString();
        $now = TestClock::SQL_NOW;

        $database->executeStatement(
            "INSERT INTO online_giveaway (id, competition_id, title, pool, repeat_winners, excluded_participant_ids, created_at, removed_at)
             VALUES (:id, :competition, :title, 'came', false, '[]', {$now}, " . ($removed ? $now : 'NULL') . ')',
            ['id' => $giveawayId, 'competition' => self::COMPETITION, 'title' => $title],
        );
        $database->executeStatement(
            'INSERT INTO online_giveaway_prize (id, giveaway_id, label, pieces, position) VALUES (:id, :giveaway, :label, 1, 0)',
            ['id' => $prizeId, 'giveaway' => $giveawayId, 'label' => $prize ?? 'Unchosen prize'],
        );
        $database->executeStatement(
            "INSERT INTO online_giveaway_winner (id, giveaway_id, participant_id, draw_order, turn, pool, pool_size, pick, drawn_at, prize_id, chosen_at, choice, replaced_at)
             VALUES (:id, :giveaway, :participant, 1, 1, :pool, 1, 0, {$now}, :prize, " . ($prize !== null ? $now : 'NULL') . ', ' . ($prize !== null ? "'winner'" : 'NULL') . ', ' . ($replaced ? $now : 'NULL') . ')',
            [
                'id' => $winnerId,
                'giveaway' => $giveawayId,
                'participant' => $participantId,
                'pool' => json_encode([strtolower($participantId)], JSON_THROW_ON_ERROR),
                'prize' => $prize !== null ? $prizeId : null,
            ],
        );

        return $winnerId;
    }
}
