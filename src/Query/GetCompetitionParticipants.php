<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Results\NotConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

readonly final class GetCompetitionParticipants
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private GetPublicParticipantNames $getPublicParticipantNames,
    ) {
    }

    /**
     * Who's going, linked to a player - the event and edition pages' public list. A private player the viewer may not
     * see (PrivateProfileAccess - unless it is the viewer, the rule of OfficialEntrantsView::entrant()) keeps the
     * event's own name for them (shortened like every public name), nothing of the profile: no player id, profile name,
     * code or profile country (participant-names-privacy.md "Who's going").
     *
     * At an online event a name somebody only picked from the list opens no player card (ParticipantLinkProven).
     *
     * @return array<ConnectedCompetitionParticipant>
     * @param array<string> $roundsFilter
     */
    public function getConnectedParticipants(string $competitionId, array $roundsFilter = [], bool $firstTryOnly = false, null|string $viewerPlayerId = null): array
    {
        // The public list: people going - a waitlist is not listed (its size is on the registration card)
        $going = CompetitionParticipantGoing::sql('competition_participant');
        $isOnline = EventIsOnline::sql('names_event', 'names_series');
        $proven = ParticipantLinkProven::sql('competition_participant');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('competition_participant');

        $query1 = <<<SQL
SELECT DISTINCT
    competition_participant.id AS participant_id,
    competition_participant.name AS participant_name,
    {$nameHidden} AS name_hidden,
    competition_participant.country AS participant_country,
    names_event.participant_names AS names_shown,
    player.id AS player_id,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    {$this->privateProfileAccess->sqlIsPrivate('player')} AS is_private,
    (NOT COALESCE({$isOnline}, false) OR {$proven}) AS opens_player_card
FROM
    competition_participant
INNER JOIN
    competition names_event ON names_event.id = competition_participant.competition_id
LEFT JOIN
    competition_series names_series ON names_series.id = names_event.series_id
INNER JOIN
    player ON player.id = competition_participant.player_id
SQL;

        if (count($roundsFilter) > 0) {
            $query1 .= <<<SQL

INNER JOIN 
    competition_participant_round ON competition_participant_round.participant_id = competition_participant.id
SQL;
        }

        $query1 .= <<<SQL

WHERE
    competition_participant.player_id IS NOT NULL
    AND competition_participant.competition_id = :competitionId
    AND {$going}
SQL;

        if (count($roundsFilter) > 0) {
            $query1 .= ' AND competition_participant_round.round_id IN (:rounds)';
        }

        $query1 .= $this->hiddenPlayers->sqlExclude('player.id');

        $queryParams = ['competitionId' => $competitionId];
        $paramTypes = [];

        if (count($roundsFilter) > 0) {
            $queryParams['rounds'] = $roundsFilter;
            $paramTypes['rounds'] = ArrayParameterType::STRING;
        }

        $participants = $this->database
            ->executeQuery($query1, $queryParams, $paramTypes)
            ->fetchAllAssociative();

        /** @var array<string> $playerIds */
        $playerIds = array_column($participants, 'player_id');

        if (empty($playerIds)) {
            return [];
        }

        $is500 = PiecesRange::sqlWithinClasses('puzzle.pieces_count', [500]);
        $query2 = <<<SQL
SELECT
    puzzle_solving_time.player_id,
    AVG(CASE
            WHEN puzzle_solving_time.finished_at >= :now::timestamp - INTERVAL '3 months'
            THEN puzzle_solving_time.seconds_to_solve
        END) AS average_time,
    MIN(CASE
            WHEN puzzle_solving_time.finished_at >= :now::timestamp - INTERVAL '3 months'
            THEN puzzle_solving_time.seconds_to_solve
        END) AS fastest_time,
    COUNT(CASE
            WHEN puzzle_solving_time.finished_at >= :now::timestamp - INTERVAL '3 months'
            THEN puzzle_solving_time.seconds_to_solve
        END) AS solved_puzzle_count
FROM 
    puzzle_solving_time
INNER JOIN
    puzzle ON puzzle.id = puzzle_solving_time.puzzle_id
WHERE
    puzzle_solving_time.player_id IN (:playerIds)
    AND puzzle_solving_time.puzzling_type = 'solo'
    AND puzzle_solving_time.suspicious = false
    AND {$is500}
SQL;

        if ($firstTryOnly) {
            $query2 .= ' AND puzzle_solving_time.first_attempt = true';
        }

        $query2 .= <<<SQL

GROUP BY
    puzzle_solving_time.player_id
SQL;

        $times = $this->database
            ->executeQuery($query2, [
                'playerIds' => $playerIds,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ], [
                'playerIds' => ArrayParameterType::STRING,
            ])
            ->fetchAllAssociative();


        /**
         * @var array<string, array{
         *      player_id: string,
         *      average_time: null|int|float,
         *      fastest_time: null|int,
         *      solved_puzzle_count: int,
         * }> $timesByPlayerId
         */
        $timesByPlayerId = [];

        foreach ($times as $time) {
            /** @var array{player_id: string, average_time: null|int|float, fastest_time: null|int, solved_puzzle_count: int} $time */
            $timesByPlayerId[$time['player_id']] = $time;
        }

        // How the event shows names publicly (participant-names-privacy.md) - the same for every row
        /** @var null|string $namesShown */
        $namesShown = $participants[0]['names_shown'] ?? null;
        $names = $this->getPublicParticipantNames->forEvent($competitionId, $namesShown);

        $viewerPlayerId = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;

        /** @var array<ConnectedCompetitionParticipant> $results */
        $results = array_map(static function (array $participant) use ($timesByPlayerId, $names, $viewerPlayerId): ConnectedCompetitionParticipant {
            /**
             * @var array{
             *     participant_id: string,
             *     participant_name: string,
             *     name_hidden: bool,
             *     participant_country: null|string,
             *     names_shown: null|string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     player_country: null|string,
             *     is_private: bool,
             *     opens_player_card: bool,
             * } $participant
             */

            $playerId = $participant['player_id'];
            $isNameHidden = $participant['name_hidden'];
            // A name the organisers hid (hidden-names.md): nothing of the profile either, for whoever looks
            $isPrivate = (bool) $participant['is_private'] || $isNameHidden;
            // The profile only for a viewer who may see the player (OfficialEntrantsView::entrant()'s rule)
            $visible = $isPrivate === false || ($isNameHidden === false && strtolower($playerId) === $viewerPlayerId);

            /**
             * A private player's numbers never leave here - not even as the row's place in the list (see the sort below)
             *
             * @var array{average_time: null|int|float, fastest_time: null|int|float, solved_puzzle_count: int} $timeData
             */
            $timeData = $isPrivate ? [
                'average_time' => null,
                'fastest_time' => null,
                'solved_puzzle_count' => 0,
            ] : $timesByPlayerId[$playerId] ?? [
                'average_time' => null,
                'fastest_time' => null,
                'solved_puzzle_count' => 0,
            ];

            $rounds = [];

            return new ConnectedCompetitionParticipant(
                participantId: $participant['participant_id'],
                participantName: $names->name($participant['participant_name'], $isNameHidden),
                playerId: $visible ? $playerId : null,
                playerName: $visible ? PlayerDisplayName::of($participant['player_name'], $participant['player_code']) : null,
                playerCountry: $isNameHidden ? null : CountryCode::fromCode($visible ? $participant['player_country'] : $participant['participant_country']),
                fastestTime: is_numeric($timeData['fastest_time']) ? (int) $timeData['fastest_time'] : null,
                averageTime: is_numeric($timeData['average_time']) ? (int) $timeData['average_time'] : null,
                solvedPuzzleCount: $timeData['solved_puzzle_count'],
                rounds: $rounds,
                isPrivate: $isPrivate,
                opensPlayerCard: $visible && $participant['opens_player_card'],
                isNameHidden: $isNameHidden,
            );
        }, $participants);

        // By the average first; everybody without one shown - no times, or a private player whose numbers are masked -
        // after them by the name on the list, so a masked row's place says nothing about its times
        usort($results, static function (ConnectedCompetitionParticipant $a, ConnectedCompetitionParticipant $b): int {
            if (($a->averageTime === null) !== ($b->averageTime === null)) {
                return $a->averageTime === null ? 1 : -1;
            }

            return $a->averageTime <=> $b->averageTime
                ?: $a->isNameHidden <=> $b->isNameHidden
                ?: strnatcasecmp($a->participantName, $b->participantName)
                ?: strcmp($a->participantId, $b->participantId);
        });

        return $results;
    }

    /**
     * @return array<NotConnectedCompetitionParticipant>
     * @param array<string> $roundsFilter
     */
    public function getNotConnectedParticipants(string $competitionId, array $roundsFilter = []): array
    {
        $going = CompetitionParticipantGoing::sql('competition_participant');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('competition_participant');
        $nameOrder = GetPublicParticipantNames::sqlOrder('competition_participant');

        $query = <<<SQL
SELECT DISTINCT competition_participant.id, competition_participant.name, {$nameHidden} AS name_hidden, {$nameOrder} AS name_order, competition_participant.country, names_event.participant_names AS names_shown
FROM competition_participant
INNER JOIN competition names_event ON names_event.id = competition_participant.competition_id
SQL;

        if (count($roundsFilter) > 0) {
            $query .= <<<SQL

INNER JOIN 
    competition_participant_round ON competition_participant_round.participant_id = competition_participant.id
SQL;
        }

        $query .= <<<SQL

WHERE competition_participant.player_id IS NULL AND competition_participant.competition_id = :competitionId
AND {$going}
SQL;

        if (count($roundsFilter) > 0) {
            $query .= ' AND competition_participant_round.round_id IN (:rounds)';
        }

        $query .= ' ORDER BY name_order, id';

        $queryParams = ['competitionId' => $competitionId];
        $paramTypes = [];

        if (count($roundsFilter) > 0) {
            $queryParams['rounds'] = $roundsFilter;
            $paramTypes['rounds'] = ArrayParameterType::STRING;
        }

        $data = $this->database
            ->executeQuery($query, $queryParams, $paramTypes)
            ->fetchAllAssociative();

        // How the event shows names publicly (participant-names-privacy.md) - the same for every row
        /** @var null|string $namesShown */
        $namesShown = $data[0]['names_shown'] ?? null;
        $names = $this->getPublicParticipantNames->forEvent($competitionId, $namesShown);

        return array_map(static function (array $row) use ($names): NotConnectedCompetitionParticipant {
            /**
             * @var array{
             *     id: string,
             *     name: string,
             *     name_hidden: bool,
             *     country: null|string,
             * } $row
             */

            return NotConnectedCompetitionParticipant::fromDatabaseRow(['id' => $row['id'], 'name' => $names->name($row['name'], $row['name_hidden']), 'country' => $row['name_hidden'] ? null : $row['country'], 'name_hidden' => $row['name_hidden']]);
        }, $data);
    }

    /**
     * @return array<string>
     */
    public function getPlayerConnections(string $competitionId, string $playerId): array
    {
        $query = <<<SQL
SELECT id
FROM competition_participant
WHERE player_id = :playerId AND competition_id = :competitionId
AND deleted_at IS NULL
SQL;

        /** @var array<string> $rows */
        $rows = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'competitionId' => $competitionId,
            ])
            ->fetchFirstColumn();

        return $rows;
    }

    public function isPlayerSelfJoined(string $competitionId, string $playerId): bool
    {
        $query = <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant
    WHERE player_id = :playerId AND competition_id = :competitionId
    AND deleted_at IS NULL
    AND source = 'self_joined'
)
SQL;

        return (bool) $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                'competitionId' => $competitionId,
            ])
            ->fetchOne();
    }

    public function hasNotConnectedParticipants(string $competitionId): bool
    {
        $going = CompetitionParticipantGoing::sql('competition_participant');

        $query = <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant
    WHERE competition_id = :competitionId
    AND player_id IS NULL
    AND name_hidden_at IS NULL
    AND {$going}
)
SQL;

        return (bool) $this->database
            ->executeQuery($query, ['competitionId' => $competitionId])
            ->fetchOne();
    }

    /**
     * The one not-connected participant whose name equals the given name, ignoring case, accents, apostrophes, dash
     * kinds and extra whitespace (ParticipantNameKey). A participant with a different country does not match, and neither
     * does an ambiguous name — then the player picks from the list themselves.
     *
     * With `$playerId`: a participant the log refuses for that player (a refused pair, participant-linking.md D11) is
     * no match - the join page then shows the list instead of a claim that would only say "ask the organiser".
     */
    public function findNotConnectedParticipantMatchingName(string $competitionId, string $name, null|string $country, null|string $playerId = null): null|string
    {
        return $this->matchNotConnectedParticipantsByName($competitionId, $name, $country, $playerId)['participantId'];
    }

    /**
     * findNotConnectedParticipantMatchingName() with the number of names that match (one statement): the join page's hint
     * "2 people on the list are called Jan Mikeš - pick yours" (participant-linking.md §6.1). `participantId` only when
     * exactly one matches.
     *
     * @return array{participantId: null|string, count: int}
     */
    public function matchNotConnectedParticipantsByName(string $competitionId, string $name, null|string $country, null|string $playerId = null): array
    {
        if (trim($name) === '') {
            return ['participantId' => null, 'count' => 0];
        }

        $going = CompetitionParticipantGoing::sql('competition_participant');
        // The name key of the import and the link suggestions (participant-linking.md §3.5) - curly apostrophes and
        // dashes of every kind too
        $nameKey = ParticipantNameKey::sql('name');
        $typedKey = ParticipantNameKey::sql('CAST(:name AS TEXT)');
        $refusing = GetRefusedParticipantLinks::sqlRefusingActions();
        $notRefused = $playerId !== null ? <<<SQL
AND NOT EXISTS (
    SELECT 1 FROM participant_link_log refusal
    WHERE refusal.competition_id = :competitionId
        AND refusal.participant_id = competition_participant.id
        AND refusal.player_id = :playerId
        AND refusal.action IN ({$refusing})
)
SQL : '';

        $query = <<<SQL
SELECT id, COUNT(*) OVER () AS matches
FROM competition_participant
WHERE competition_id = :competitionId
AND player_id IS NULL
AND name_hidden_at IS NULL
AND {$going}
AND {$nameKey} = {$typedKey}
AND (country IS NULL OR CAST(:country AS TEXT) IS NULL OR country = :country)
{$notRefused}
ORDER BY id
LIMIT 1
SQL;

        $parameters = [
            'competitionId' => $competitionId,
            'name' => $name,
            'country' => $country,
        ];

        if ($playerId !== null) {
            $parameters['playerId'] = $playerId;
        }

        /** @var false|array{id: string, matches: int|string} $row */
        $row = $this->database
            ->executeQuery($query, $parameters)
            ->fetchAssociative();

        if ($row === false) {
            return ['participantId' => null, 'count' => 0];
        }

        $count = (int) $row['matches'];

        return ['participantId' => $count === 1 ? $row['id'] : null, 'count' => $count];
    }

    /**
     * Whether a participant may be picked from the organiser's list (`?participant=`, participant-linking.md §6.3, §6.4,
     * R12): of this event, going (not removed, not waitlisted), linked to nobody and not hidden from the public. One statement.
     */
    public function isPickable(string $competitionId, string $participantId): bool
    {
        if (Uuid::isValid($participantId) === false) {
            return false;
        }

        $going = CompetitionParticipantGoing::sql('competition_participant');

        return (bool) $this->database->fetchOne(
            <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM competition_participant
    WHERE id = :participantId
        AND competition_id = :competitionId
        AND player_id IS NULL
        AND name_hidden_at IS NULL
        AND {$going}
)
SQL,
            ['participantId' => $participantId, 'competitionId' => $competitionId],
        );
    }

    /**
     * The name key of the join flow's name match, in SQL (case, accents and whitespace runs do not matter) - the join
     * page and the event page's "Is this you?" card (GetEventAttendance) compare names the same way, so the card's
     * "Yes" always picks what the page would have matched. Constants and column names only.
     */
    public static function sqlNameKey(string $expression): string
    {
        return ParticipantNameKey::sql($expression);
    }
}
