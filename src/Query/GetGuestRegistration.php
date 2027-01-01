<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\GuestRegistrationView;
use SpeedPuzzling\Web\Results\OwnGuestRegistration;
use SpeedPuzzling\Web\Services\GuestRegistrationLinks;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * Registrations without an account (docs/features/competitions-management/registration.md "Without an account") for the two
 * people who may see them: whoever holds the personal link, and the player whose verified address made it.
 */
readonly final class GetGuestRegistration
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function byToken(string $token): null|GuestRegistrationView
    {
        if (OnlineToken::looksValid($token) === false) {
            return null;
        }

        $waitlisted = RegistrationStatus::Waitlisted->value;
        $official = OfficialResultsGuard::sqlParticipantHoldsOfficialData('cp');

        /** @var false|array{id: string, competition_id: string, name: string, country: null|string, round_ids: string, requested_at: string, own_answers: null|string, teams: null|string, participant_id: null|string, participant_name: null|string, participant_country: null|string, phone: null|string, removed: bool, connected: bool, registration_status: null|string, claim_token: null|string, online_token: null|string, is_organisers: bool, waitlist_position: null|int|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT gr.id, gr.competition_id, gr.name, gr.country, gr.round_ids, gr.requested_at, gr.own_answers, gr.teams,
    cp.id AS participant_id, cp.name AS participant_name, cp.country AS participant_country, cp.phone,
    cp.deleted_at IS NOT NULL AS removed, cp.player_id IS NOT NULL AS connected,
    cp.registration_status, cp.claim_token, cp.online_token,
    cp.id IS NOT NULL AND (cp.source <> :selfJoined OR {$official}) AS is_organisers,
    CASE WHEN cp.registration_status = '{$waitlisted}' THEN (
        SELECT COUNT(*)
        FROM competition_participant ahead
        WHERE ahead.competition_id = cp.competition_id
            AND ahead.deleted_at IS NULL
            AND ahead.registration_status = '{$waitlisted}'
            AND (COALESCE(ahead.registered_at, '-infinity'), ahead.id) <= (COALESCE(cp.registered_at, '-infinity'), cp.id)
    ) END AS waitlist_position
FROM guest_registration gr
LEFT JOIN competition_participant cp ON cp.id = gr.participant_id
WHERE gr.token_hash = :tokenHash
SQL,
            ['tokenHash' => GuestRegistrationLinks::hash($token), 'selfJoined' => ParticipantSource::SelfJoined->value],
        );

        if ($row === false) {
            return null;
        }

        /** @var list<string> $roundIds */
        $roundIds = json_decode($row['round_ids'], true, flags: JSON_THROW_ON_ERROR);
        $confirmed = $row['participant_id'] !== null;

        return new GuestRegistrationView(
            id: $row['id'],
            competitionId: $row['competition_id'],
            name: $row['participant_name'] ?? $row['name'],
            country: $confirmed ? $row['participant_country'] : $row['country'],
            roundIds: $roundIds,
            requestedAt: new DateTimeImmutable($row['requested_at']),
            participantId: $row['participant_id'],
            isRemoved: $row['removed'],
            isConnected: $row['connected'],
            isTheOrganisers: $row['is_organisers'],
            status: $confirmed ? (RegistrationStatus::tryFrom($row['registration_status'] ?? '') ?? RegistrationStatus::Reserved) : null,
            waitlistPosition: $row['waitlist_position'] !== null ? (int) $row['waitlist_position'] : null,
            claimToken: $row['claim_token'],
            onlineToken: $row['online_token'],
            phone: $row['phone'],
            ownAnswers: RegistrationOwnAnswers::fromStored($row['own_answers'] !== null ? json_decode($row['own_answers'], true, flags: JSON_THROW_ON_ERROR) : null),
            teams: RegistrationOwnAnswers::fromStored($row['teams'] !== null ? json_decode($row['teams'], true, flags: JSON_THROW_ON_ERROR) : null),
        );
    }

    /**
     * What the player registered at the event without their account, by its verified e-mail address - nobody else's
     *
     * @return list<OwnGuestRegistration>
     */
    public function ofAccount(string $competitionId, string $playerId): array
    {
        /** @var list<array{name: string, claim_token: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.name, cp.claim_token
FROM player p
INNER JOIN user_account ua ON ua.user_id = p.user_id AND ua.email_verified_at IS NOT NULL
INNER JOIN guest_registration gr ON gr.email = LOWER(ua.email) AND gr.competition_id = :competitionId
INNER JOIN competition_participant cp ON cp.id = gr.participant_id
WHERE p.id = :playerId
    AND cp.player_id IS NULL
    AND cp.deleted_at IS NULL
    AND cp.claim_token IS NOT NULL
ORDER BY gr.confirmed_at, gr.id
SQL,
            ['competitionId' => $competitionId, 'playerId' => $playerId],
        );

        return array_map(static fn (array $row): OwnGuestRegistration => new OwnGuestRegistration($row['name'], $row['claim_token']), $rows);
    }
}
