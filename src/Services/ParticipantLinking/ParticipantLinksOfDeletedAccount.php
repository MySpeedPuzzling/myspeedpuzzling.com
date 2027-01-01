<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantLinking;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;

/**
 * Account deletion's side of the one link path (ParticipantLinks): set-based, since the deletion is (DeletePlayerHandler).
 */
readonly final class ParticipantLinksOfDeletedAccount
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The deleted account's competition rows (docs/features/competitions-management/participant-linking.md §11), called
     * by DeletePlayerHandler. Bulk SQL on purpose (the CLAUDE.md exception): every row of the account at once, like the
     * rest of the deletion, instead of loading each of its participants of every event through ParticipantLinks. In this
     * order:
     * 1. the link log forgets the account's name, and gets one `account_deleted` row per participant it was linked to;
     * 2. its own self-joined rows without official data go (soft delete - what leaving the event does,
     *    CompetitionSelfJoin::releaseOtherParticipants()): left with the profile's name and no player they would read as
     *    an unclaimed name anybody could pick from the "I'm going" list. Those rows - the ones the player left before
     *    too (a left row keeps its player for a later re-join) - lose everything personal: the name (empty), country,
     *    e-mail, organiser's note, import ids and links, also the name the link log copied (privacy policy: deleted
     *    immediately). Only the shell stays, for the round entries and history that point at it - their
     *    online-competition evidence photos go after the commit (the ids returned, DeletePlayerHandler);
     * 3. every row lets go of the account - the organiser's rows and self-joined ones holding official data stay on the
     *    list, unlinked, with nothing of the link left (a claim token only when the link was made with it - R6).
     *
     * Somebody whom a captain wrote down (ParticipantSource::TeamRegistration) is on no list of the organisers' either: their
     * row goes like a self-joined one, also where the account was only picked and never took the place ($withTheirName), and so
     * does the name in a pair or team that still waits.
     *
     * @param list<string> $withTheirName participants without the account who carry its name, removed already
     *
     * @return list<string> the participants emptied of everything personal
     */
    public function release(string $playerId, array $withTheirName = []): array
    {
        $conn = $this->database;
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        $conn->executeStatement('UPDATE participant_link_log SET player_name = \'\' WHERE player_id = :p', ['p' => $playerId]);

        $conn->executeStatement(
            <<<SQL
INSERT INTO participant_link_log (id, competition_id, participant_id, participant_name, player_id, player_name, action, method, by_player_id, at)
SELECT gen_uuid_v7(), cp.competition_id, cp.id, cp.name, cp.player_id, '', :action, NULL, NULL, CAST(:now AS timestamp)
FROM competition_participant cp
WHERE cp.player_id = :p
SQL,
            ['p' => $playerId, 'action' => ParticipantLinkAction::AccountDeleted->value, 'now' => $now],
        );

        // A registration the person made without an account before connecting it: its address and link go with the account,
        // from a row that became the organiser's too
        $conn->executeStatement(
            'UPDATE competition_participant SET email = NULL WHERE player_id = :p AND id IN (SELECT participant_id FROM guest_registration)',
            ['p' => $playerId],
        );
        $conn->executeStatement(
            'DELETE FROM guest_registration WHERE participant_id IN (SELECT id FROM competition_participant WHERE player_id = :p)',
            ['p' => $playerId],
        );

        // What they answered to an organiser's own questions, while the rows still say whose they are - from an organiser's row
        // too. And their name where somebody else picked them: it came from this profile. An answer that named nobody else and
        // says nothing more goes as well - no answer is no row
        $conn->executeStatement(
            'DELETE FROM competition_registration_answer WHERE participant_id IN (SELECT id FROM competition_participant WHERE player_id = :p)',
            ['p' => $playerId],
        );
        // ... and that they changed them. When they looked at the changes as an organiser goes with the account (foreign key)
        $conn->executeStatement(
            'DELETE FROM competition_registration_change WHERE participant_id IN (SELECT id FROM competition_participant WHERE player_id = :p)',
            ['p' => $playerId],
        );
        $conn->executeStatement(
            <<<SQL
DELETE FROM competition_registration_answer answer
WHERE answer.id IN (SELECT named.answer_id FROM competition_registration_named_puzzler named WHERE named.player_id = :p)
    AND answer.text IS NULL
    AND NOT EXISTS (
        SELECT 1 FROM competition_registration_named_puzzler other
        WHERE other.answer_id = answer.id AND other.player_id IS DISTINCT FROM :p
    )
SQL,
            ['p' => $playerId],
        );
        $conn->executeStatement('DELETE FROM competition_registration_named_puzzler WHERE player_id = :p', ['p' => $playerId]);
        // Whom they asked for on a place of their pair or team; asked for by somebody else they go with the account (foreign key)
        $conn->executeStatement(
            'DELETE FROM competition_team_wish WHERE asked_by_id IN (SELECT id FROM competition_participant WHERE player_id = :p)',
            ['p' => $playerId],
        );

        // Written down with the account picked, in a pair or team that waits for its places
        $conn->executeStatement(
            <<<SQL
UPDATE competition_team_registration registration
SET teammates = (
    SELECT COALESCE(jsonb_agg(teammate.said ORDER BY teammate.place), '[]'::jsonb)
    FROM jsonb_array_elements(registration.teammates) WITH ORDINALITY AS teammate(said, place)
    WHERE teammate.said ->> 'player' IS DISTINCT FROM :p
)
WHERE registration.team_id IS NULL AND registration.teammates @> jsonb_build_array(jsonb_build_object('player', CAST(:p AS text)))
SQL,
            ['p' => $playerId],
        );

        // What a captain answered for somebody who never took the place
        foreach ($withTheirName !== [] ? ['competition_registration_answer', 'competition_registration_change'] : [] as $table) {
            $conn->executeStatement(sprintf('DELETE FROM %s WHERE participant_id IN (:ids)', $table), ['ids' => $withTheirName], ['ids' => ArrayParameterType::STRING]);
        }

        $holdsOfficialData = OfficialResultsGuard::sqlParticipantHoldsOfficialData('cp');

        /** @var list<string> $erasedIds */
        $erasedIds = $conn->executeQuery(
            <<<SQL
UPDATE competition_participant cp
SET deleted_at = COALESCE(cp.deleted_at, CAST(:now AS timestamp)),
    name = '',
    country = NULL,
    email = NULL,
    organizer_note = NULL,
    remote_id = NULL,
    external_id = NULL,
    online_token = NULL,
    online_token_created_at = NULL,
    claim_token = NULL,
    claim_invited_at = NULL,
    claim_invitations_refused_at = NULL,
    answers_reminded_at = NULL,
    answer_reminders = 0,
    answer_reminders_refused_at = NULL
WHERE (cp.player_id = :p OR cp.id IN (:withTheirName))
    AND cp.source IN (:notTheOrganisers)
    AND NOT {$holdsOfficialData}
RETURNING cp.id
SQL,
            ['p' => $playerId, 'withTheirName' => $withTheirName, 'notTheOrganisers' => [ParticipantSource::SelfJoined->value, ParticipantSource::TeamRegistration->value], 'now' => $now],
            ['withTheirName' => ArrayParameterType::STRING, 'notTheOrganisers' => ArrayParameterType::STRING],
        )->fetchFirstColumn();

        if ($erasedIds !== []) {
            $conn->executeStatement(
                'UPDATE participant_link_log SET participant_name = \'\' WHERE participant_id IN (:ids)',
                ['ids' => $erasedIds],
                ['ids' => ArrayParameterType::STRING],
            );
        }

        // A claim link the account used goes with the link (R6, CompetitionParticipant::disconnect()) - set before
        // connected_via is cleared in the same statement (Postgres reads the old row on the right-hand side); the
        // person's time-lapse consent (venue.md §5) and what they answered when they registered go with the account
        $conn->executeStatement(
            'UPDATE competition_participant SET claim_token = CASE WHEN connected_via = :claimLink THEN NULL ELSE claim_token END, player_id = NULL, connected_at = NULL, connected_via = NULL, online_link_confirmed_at = NULL, online_timelapse_consent_at = NULL, privacy_ticked_at = NULL, phone = NULL, answers_reminded_at = NULL, answer_reminders = 0, answer_reminders_refused_at = NULL WHERE player_id = :p',
            ['p' => $playerId, 'claimLink' => ParticipantLinkMethod::ClaimLink->value],
        );

        return $erasedIds;
    }
}
