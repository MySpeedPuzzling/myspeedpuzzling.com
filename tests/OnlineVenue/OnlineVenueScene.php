<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineVenue;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineRoundJoining;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineJoinCloses;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorWho;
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
     * The venue's door (its default is Balanced: a name the list does not have waits for a host)
     */
    public static function door(MessageBusInterface $messageBus, VenueDoorPolicy $door): void
    {
        $messageBus->dispatch(new ChangeOnlineVenueDoor(self::ORGANIZATION, $door));
    }

    /**
     * The door every venue had before its settings (2026-12-21): anybody may come, the passcode from everybody - a name
     * the list does not have joins by the join link's rules
     */
    public static function anyoneWithThePasscode(): VenueDoorPolicy
    {
        return new VenueDoorPolicy(VenueDoorWho::Anyone, VenueDoorPasscode::Everyone, false, 0, false);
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
     * A pair (or team) round of the event with online timing; the event gets its join link (people may join it)
     */
    public static function addTeamRound(Connection $database, MessageBusInterface $messageBus, string $name = 'Pairs', null|int $teamSize = 2, int $startsInMinutes = 150, bool $joinLink = true): string
    {
        $roundId = Uuid::uuid7()->toString();
        $pairs = $teamSize === 2;
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category, team_size) VALUES (:id, :competition, :name, 60, " . TestClock::SQL_NOW . " + INTERVAL '{$startsInMinutes} minutes', :slug, :category, :size)",
            ['id' => $roundId, 'competition' => self::COMPETITION, 'name' => $name, 'slug' => 'r-' . $roundId, 'category' => $pairs ? 'duo' : 'team', 'size' => $pairs ? null : $teamSize],
        );
        $messageBus->dispatch(new EnableOnlineRound(self::COMPETITION, $roundId, PlayerFixture::PLAYER_ADMIN));

        if ($joinLink) {
            $messageBus->dispatch(new EnableOnlineJoin(self::COMPETITION));
            // Offered by the first switch-on only
            $messageBus->dispatch(new ChangeOnlineRoundJoining(self::COMPETITION, $roundId, true, OnlineJoinCloses::AtStart));
        }

        return $roundId;
    }

    /**
     * The organiser's list: these people in the round - with $together as one pair/team
     *
     * @param list<string> $participantIds
     */
    public static function enter(Connection $database, string $roundId, array $participantIds, bool $together = false, null|string $teamName = null): null|string
    {
        $teamId = $together ? Uuid::uuid7()->toString() : null;

        if ($teamId !== null) {
            $database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => $teamId, 'round' => $roundId, 'name' => $teamName]);
        }

        foreach ($participantIds as $participantId) {
            $database->executeStatement(
                'INSERT INTO competition_participant_round (id, participant_id, round_id, team_id, result_did_not_start) VALUES (:id, :participant, :round, :team, false)',
                ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => $roundId, 'team' => $teamId],
            );
        }

        return $teamId;
    }

    /**
     * Two players who puzzled together: each is offered to the other as a partner (OnlineJoinCoPuzzlers)
     */
    public static function coPuzzlers(Connection $database, string $playerA, string $playerB): void
    {
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement(
            'INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ", 'Old pair')",
            ['id' => $teamId, 'key' => sha1($teamId)],
        );

        foreach ([$playerA, $playerB] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
            );
        }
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

    /**
     * Their phone takes part in the round - the pair's/team's entry hangs on them
     */
    public static function plays(Connection $database, string $participantId, string $roundId, null|string $teamId = null): string
    {
        $entry = Uuid::uuid7()->toString();
        $database->executeStatement(
            'INSERT INTO online_entry (id, entry_id, first_seen_at, review_status) SELECT :id, id, ' . TestClock::SQL_NOW . ", 'pending' FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round",
            ['id' => $entry, 'participant' => $participantId, 'round' => $roundId],
        );

        if ($teamId !== null) {
            $database->executeStatement('UPDATE competition_team SET online_captain_round_id = (SELECT id FROM competition_participant_round WHERE team_id = :id AND participant_id = :participant) WHERE id = :id', ['id' => $teamId, 'participant' => $participantId]);
        }

        return $entry;
    }

    /**
     * Their Finished tap, so many seconds after the round's start
     */
    public static function finished(Connection $database, string $participantId, string $roundId, int $seconds): void
    {
        $database->executeStatement(
            "INSERT INTO online_entry_event (id, online_entry_id, type, device_id, client_ms, received_at_ms, payload)
             SELECT :event, entry.id, 'finish.button', 'a-phone', moment.ms, moment.ms, '{}'
             FROM online_entry entry
             INNER JOIN competition_participant_round place ON place.id = entry.entry_id
             INNER JOIN competition_round round ON round.id = place.round_id
             CROSS JOIN LATERAL (SELECT (EXTRACT(EPOCH FROM round.stopwatch_started_at) + CAST(:seconds AS integer))::bigint * 1000 AS ms) moment
             WHERE place.participant_id = :participant AND place.round_id = :round",
            ['event' => Uuid::uuid7()->toString(), 'seconds' => $seconds, 'participant' => $participantId, 'round' => $roundId],
        );
    }

    /**
     * The host accepted what they recorded before the event - with a team: the pair's/team's, on their row
     */
    public static function solvedInAdvance(Connection $database, string $participantId, string $roundId, null|string $teamId = null): void
    {
        $entry = self::plays($database, $participantId, $roundId, $teamId);
        $database->executeStatement('UPDATE online_round SET advance_ever_allowed = true WHERE round_id = :id', ['id' => $roundId]);
        $database->executeStatement(
            "INSERT INTO online_advance_run (id, online_entry_id, status, code, code_made_at, created_at, started_at_ms) VALUES (:id, :entry, 'accepted', 'AB12', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', 1000)',
            ['id' => Uuid::uuid7()->toString(), 'entry' => $entry],
        );
    }
}
