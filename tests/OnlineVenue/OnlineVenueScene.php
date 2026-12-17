<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineVenue;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The online venue's test scene, built inside each test (the shared fixtures stay as they are): the fixtures' "Online
 * Test Cup" becomes a public event of the Riverbend organisation whose online solo round starts in an hour (inside the
 * venue's window), and Riverbend gets an open venue `riverbend` with the passcode PASSCODE. Its team: the creator
 * PLAYER_WITH_STRIPE and the maintainer PLAYER_WITH_FAVORITES; the event's own creator is the admin.
 */
final class OnlineVenueScene
{
    public const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    public const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    public const string SOLO = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    public const string SLUG = 'riverbend';
    public const string PASSCODE = 'Tulip 7';

    public static function build(Connection $database, MessageBusInterface $messageBus, bool $open = true): string
    {
        $database->executeStatement(
            'UPDATE competition SET is_draft = false, organization_id = :organization WHERE id = :id',
            ['organization' => self::ORGANIZATION, 'id' => self::COMPETITION],
        );
        $database->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '1 hour' WHERE id = :id",
            ['id' => self::SOLO],
        );

        $venueId = Uuid::uuid7()->toString();
        $messageBus->dispatch(new SetUpOnlineVenue($venueId, self::ORGANIZATION));
        $messageBus->dispatch(new UpdateOnlineVenue(self::ORGANIZATION, self::SLUG, self::PASSCODE));

        if ($open) {
            $messageBus->dispatch(new ChangeOnlineVenueOpening(self::ORGANIZATION, true));
        }

        return $venueId;
    }

    /**
     * Another person on the event's list, not linked, not used - entered in the solo round
     */
    public static function addParticipant(Connection $database, string $name, null|string $playerId = null): string
    {
        $id = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, player_id) VALUES (:id, :name, NULL, :competition, 'imported', :player)",
            ['id' => $id, 'name' => $name, 'competition' => self::COMPETITION, 'player' => $playerId],
        );
        $database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_did_not_start) VALUES (:id, :participant, :round, false)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $id, 'round' => self::SOLO],
        );

        return $id;
    }

    /**
     * A second solo round with online timing of the event - and the given participants entered in it
     *
     * @param list<string> $participantIds
     */
    public static function addSecondRound(Connection $database, MessageBusInterface $messageBus, array $participantIds, int $startsInMinutes = 150): string
    {
        $roundId = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) VALUES (:id, :competition, 'Second round', 60, " . TestClock::SQL_NOW . " + INTERVAL '{$startsInMinutes} minutes', 'second-round', 'solo')",
            ['id' => $roundId, 'competition' => self::COMPETITION],
        );
        $messageBus->dispatch(new EnableOnlineRound(self::COMPETITION, $roundId, PlayerFixture::PLAYER_ADMIN));

        foreach ($participantIds as $participantId) {
            $database->executeStatement(
                'INSERT INTO competition_participant_round (id, participant_id, round_id, result_did_not_start) VALUES (:id, :participant, :round, false)',
                ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => $roundId],
            );
        }

        return $roundId;
    }

    /**
     * The account linked to a participant, the way and the moment the test is about
     */
    public static function link(Connection $database, string $participantId, string $playerId, ParticipantLinkMethod $via, string $connectedAt = TestClock::SQL_NOW): void
    {
        $database->executeStatement(
            "UPDATE competition_participant SET player_id = :player, connected_via = :via, connected_at = {$connectedAt}, online_link_confirmed_at = NULL WHERE id = :id",
            ['player' => $playerId, 'via' => $via->value, 'id' => $participantId],
        );
    }

    /**
     * The round's clock has started (a minute ago)
     */
    public static function start(Connection $database, string $roundId, string $ago = '1 minute'): void
    {
        $database->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '{$ago}' WHERE id = :id",
            ['id' => $roundId],
        );
    }
}
