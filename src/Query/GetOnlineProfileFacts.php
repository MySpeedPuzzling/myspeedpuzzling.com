<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;

/**
 * What the way of an online result to the profile asks the database (docs/features/online-competitions/venue-parts.md
 * §1 "The result goes to the profile") - always for an explicit player, never the request's viewer (it runs in an
 * asynchronous handler):
 *
 * - hasConfirmedOnlineResult(): the proof a hidden result of a secret round puzzle needs from somebody who is not its
 *   organiser (SaveHiddenResultHandler) - the player's row of an online round with this puzzle is going
 *   (CompetitionParticipantGoing) and proven to be theirs (CompetitionParticipant::isProvenToBeThePlayers(): linked in a
 *   way that is confirmed, or they held its personal link), and its entry (theirs or their pair's/team's) holds an
 *   official result. Read on the server, never claimed by a message.
 * - hasTimeInRound(): the player has a result linked to the round already (solo, or as a member of a pair/team) - then
 *   nothing is added, as the round page's "Add to my profile" offers nothing.
 * - codesShownTo(): the members of a pair/team the adder may fill in by their code (the caller passes only proven
 *   members whose own switch is not off): not private to the adder (by their own setting, or the adder is on their allow
 *   list - PrivateProfileAccess's rule) and no block either way. A block in either direction = the name on the list:
 *   nothing is ever linked to somebody who blocked the adder, and the result says nothing of why (the list's name is
 *   what anybody without an account gets too).
 */
readonly final class GetOnlineProfileFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function hasConfirmedOnlineResult(string $playerId, string $roundId, string $puzzleId): bool
    {
        if (!Uuid::isValid($playerId) || !Uuid::isValid($roundId) || !Uuid::isValid($puzzleId)) {
            return false;
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $confirmed = implode(', ', array_map(
            static fn (ParticipantLinkMethod $method): string => "'" . $method->value . "'",
            array_values(array_filter(ParticipantLinkMethod::cases(), static fn (ParticipantLinkMethod $method): bool => $method->isConfirmed())),
        ));

        return $this->database->fetchOne(<<<SQL
SELECT 1
FROM competition_participant cp
INNER JOIN competition_participant_round cpr ON cpr.participant_id = cp.id AND cpr.round_id = :roundId
INNER JOIN online_round o ON o.round_id = cpr.round_id
INNER JOIN competition_round_puzzle crp ON crp.round_id = cpr.round_id AND crp.puzzle_id = :puzzleId
LEFT JOIN competition_team t ON t.id = cpr.team_id
WHERE cp.player_id = :playerId
    AND {$going}
    AND (
        cp.connected_via IN ({$confirmed})
        OR (cp.connected_at IS NOT NULL AND cp.online_link_confirmed_at IS NOT NULL AND cp.online_link_confirmed_at >= cp.connected_at)
    )
    AND (
        (t.id IS NULL AND (cpr.result_seconds IS NOT NULL OR cpr.result_pieces_placed IS NOT NULL))
        OR (t.id IS NOT NULL AND (t.result_seconds IS NOT NULL OR t.result_pieces_placed IS NOT NULL))
    )
LIMIT 1
SQL, [
            'playerId' => strtolower($playerId),
            'roundId' => strtolower($roundId),
            'puzzleId' => strtolower($puzzleId),
        ]) !== false;
    }

    public function hasTimeInRound(string $playerId, string $roundId): bool
    {
        if (!Uuid::isValid($playerId) || !Uuid::isValid($roundId)) {
            return false;
        }

        return $this->database->fetchOne(<<<'SQL'
SELECT 1
FROM puzzle_solving_time pst
WHERE pst.competition_round_id = :roundId
    AND (
        pst.player_id = :playerId
        OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS text))))
    )
LIMIT 1
SQL, [
            'playerId' => strtolower($playerId),
            'roundId' => strtolower($roundId),
        ]) !== false;
    }

    /**
     * @param list<string> $memberIds
     * @return array<string, string> member player id => their code, for those the adder may fill in by it
     */
    public function codesShownTo(string $adderId, array $memberIds): array
    {
        $memberIds = array_values(array_filter(array_map(strtolower(...), $memberIds), Uuid::isValid(...)));

        if ($memberIds === [] || !Uuid::isValid($adderId)) {
            return [];
        }

        $public = PrivateProfileAccess::sqlPublicByOwnSetting('member');
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT member.id, member.code
FROM player member
WHERE member.id IN (:memberIds)
    AND member.code IS NOT NULL
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE (ub.blocker_id = :adderId AND ub.blocked_id = member.id)
            OR (ub.blocker_id = member.id AND ub.blocked_id = :adderId)
    )
    AND (
        {$public}
        OR EXISTS (SELECT 1 FROM private_profile_viewer ppv WHERE ppv.owner_id = member.id AND ppv.viewer_id = :adderId)
    )
SQL, [
            'memberIds' => $memberIds,
            'adderId' => strtolower($adderId),
        ], [
            'memberIds' => ArrayParameterType::STRING,
        ]);

        $codes = [];

        foreach ($rows as $row) {
            /** @var array{id: string, code: string} $row */
            $codes[strtolower($row['id'])] = $row['code'];
        }

        return $codes;
    }
}
