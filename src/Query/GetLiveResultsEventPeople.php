<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * The live entry's "Already on the list?" beyond the round (docs/features/competitions-management/live-results.md):
 * the event's people who are no entry of the round yet - not in a solo round, in no pair/team of a pair/team round.
 * Picked there, they are put into the round by their id (RecordRoundResults `newEntry.participantId`) instead of being
 * typed in as a second person. Organiser tooling behind COMPETITION_EDIT: names as the organiser recorded them, no
 * blocklist; only people going to the event (CompetitionParticipantGoing) - somebody of the waitlist who turns up gets a
 * spot in the participants sheet first, an entry of a waitlisted person would be no entry of the round. One statement.
 *
 * A referee (live-results.md "Referees") gets no #code of a player private to them (`withPrivateCodes: false`,
 * PrivateProfileAccess) - organisers get every code, as on their participant list.
 *
 * A league's manager (docs/features/leagues/managers.md) gets only who is entered in the event's nights of their league
 * (`$onlyOfRoundIds`) - the rest of the event's list is its organisers' and referees'.
 */
readonly final class GetLiveResultsEventPeople
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @param null|list<string> $onlyOfRoundIds only people entered in one of these rounds; null = everybody going
     *
     * @return list<array{participantId: string, name: string, country: null|string, playerCode: null|string}>
     */
    public function notInRound(string $competitionId, string $roundId, bool $withPrivateCodes = true, null|array $onlyOfRoundIds = null): array
    {
        $ofRounds = $onlyOfRoundIds === null
            ? ''
            : 'AND EXISTS (SELECT 1 FROM competition_participant_round entered WHERE entered.participant_id = cp.id AND entered.round_id::text IN (:onlyOfRoundIds))';
        $going = CompetitionParticipantGoing::sql('cp');
        $code = $withPrivateCodes
            ? 'player.code'
            : "CASE WHEN {$this->privateProfileAccess->sqlIsPrivate('player')} THEN NULL ELSE player.code END";
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.id, cp.name, cp.country, {$code} AS player_code
FROM competition_participant cp
LEFT JOIN player ON player.id = cp.player_id
WHERE cp.competition_id = :competitionId
    AND {$going}
    {$ofRounds}
    AND NOT EXISTS (
        SELECT 1
        FROM competition_participant_round cpr
        INNER JOIN competition_round cr ON cr.id = cpr.round_id
        WHERE cpr.participant_id = cp.id
            AND cpr.round_id = :roundId
            AND (cr.category = 'solo' OR cpr.team_id IS NOT NULL)
    )
ORDER BY LOWER(cp.name), cp.id
SQL,
            ['competitionId' => $competitionId, 'roundId' => $roundId, ...($onlyOfRoundIds === null ? [] : ['onlyOfRoundIds' => $onlyOfRoundIds === [] ? [''] : $onlyOfRoundIds])],
            $onlyOfRoundIds === null ? [] : ['onlyOfRoundIds' => ArrayParameterType::STRING],
        );

        return array_map(static function (array $row): array {
            /** @var array{id: string, name: string, country: null|string, player_code: null|string} $row */
            return [
                'participantId' => $row['id'],
                'name' => $row['name'],
                'country' => $row['country'],
                'playerCode' => $row['player_code'] !== null ? strtoupper($row['player_code']) : null,
            ];
        }, $rows);
    }
}
