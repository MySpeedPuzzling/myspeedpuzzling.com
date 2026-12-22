<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\ParticipantToConfirm;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\LinkRequestStatus;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The people of a league's events whose link is nobody's but the player's word (ParticipantLinkMethod::isConfirmed()),
 * with the account behind each - named as the participants sheet names it: a private profile outside the viewer's reach or
 * a blocked player is withheld. Organiser tooling; the caller names only people of events the viewer may
 * COMPETITION_EDIT (LeagueNamesToConfirm). One statement, none for nobody.
 */
readonly final class GetParticipantsToConfirm
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @param list<string> $participantIds
     * @return array<string, ParticipantToConfirm> by participant id, in name order; those confirmed, unlinked or removed
     *     meanwhile are missing
     */
    public function byIds(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<array{id: string, name: string, competition_id: string, competition_name: string, player_id: string, player_name: null|string, player_code: string, is_private: bool, connected_via: null|string, disputed: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cp.id::text AS id,
    cp.name,
    c.id::text AS competition_id,
    c.name AS competition_name,
    p.id::text AS player_id,
    p.name AS player_name,
    p.code AS player_code,
    {$this->privateProfileAccess->sqlIsPrivate('p')} AS is_private,
    cp.connected_via,
    EXISTS (
        SELECT 1 FROM participant_link_request request
        WHERE request.participant_id = cp.id AND request.status = :pending AND request.player_id <> cp.player_id
    ) AS disputed
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
INNER JOIN player p ON p.id = cp.player_id
WHERE cp.id IN (:participantIds)
    AND cp.deleted_at IS NULL
ORDER BY cp.name, c.name, cp.id
SQL, [
            'participantIds' => $participantIds,
            'pending' => LinkRequestStatus::Pending->value,
        ], [
            'participantIds' => ArrayParameterType::STRING,
        ]);

        $people = [];

        foreach ($rows as $row) {
            $via = ParticipantLinkMethod::tryFrom((string) $row['connected_via']);

            if ($via?->isConfirmed() === true) {
                continue;
            }

            $playerId = strtolower($row['player_id']);
            $withheld = $row['is_private'] || $this->hiddenPlayers->isHidden($playerId);
            $id = strtolower($row['id']);
            $people[$id] = new ParticipantToConfirm(
                participantId: $id,
                name: $row['name'],
                competitionId: strtolower($row['competition_id']),
                competitionName: $row['competition_name'],
                playerId: $playerId,
                playerName: $withheld ? null : $row['player_name'],
                playerCode: $withheld ? null : $row['player_code'],
                // Picked their name: by a claim, or at the online venue's "Is this you?"
                picked: $via === ParticipantLinkMethod::Claim || $via === ParticipantLinkMethod::VenueMatch,
                disputed: $row['disputed'],
                key: substr(hash_hmac('sha256', 'confirm-link|' . $id . '|' . $playerId, $this->secret), 0, 32),
            );
        }

        return $people;
    }
}
