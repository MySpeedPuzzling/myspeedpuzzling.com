<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HiddenUntilRound;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * "When an event starts" (docs/features/hidden-results.md §4): the rounds a player may hide a result until - a round
 * starting in (now + 1 minute, now + 90 days] whose start time is known, of a public event or of an event the player
 * helps organise (a draft included: the organiser hides their test solve until their own event starts).
 *
 * The list for the form (loaded after the page, never in it) and the one check the save trusts share one statement.
 */
readonly final class GetHiddenUntilRounds
{
    private const int LIMIT = 300;

    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @return list<HiddenUntilRound> soonest first
     */
    public function forPlayer(string $playerId, DateTimeImmutable $now): array
    {
        return $this->rounds($playerId, $now, null);
    }

    /**
     * The round, when the player may pick it now - its start as stored.
     */
    public function pickable(string $playerId, string $roundId, DateTimeImmutable $now): null|HiddenUntilRound
    {
        if (Uuid::isValid($roundId) === false) {
            return null;
        }

        return $this->rounds($playerId, $now, strtolower($roundId))[0] ?? null;
    }

    /**
     * @return list<HiddenUntilRound>
     */
    private function rounds(string $playerId, DateTimeImmutable $now, null|string $roundId): array
    {
        $editable = $this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds();
        $public = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $zone = RoundTimezone::sqlResolve('cr.timezone', 'c.location_country_code', 'cs.location_country_code');
        $onlyRound = $roundId !== null ? 'AND cr.id = :roundId' : '';
        $limit = self::LIMIT;

        $query = <<<SQL
SELECT
    cr.id AS round_id,
    cr.name AS round_name,
    c.id AS competition_id,
    c.name AS competition_name,
    cr.starts_at,
    {$zone} AS timezone,
    (c.id::text IN (:editable)) AS organised
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE cr.starts_at > :earliest
    AND cr.starts_at <= :latest
    AND cr.start_time_known = true
    AND ({$public} OR c.id::text IN (:editable))
    {$onlyRound}
ORDER BY cr.starts_at, c.name, cr.name, cr.id
LIMIT {$limit}
SQL;

        $parameters = [
            'earliest' => HiddenUntil::earliestAllowed($now)->format('Y-m-d H:i:s'),
            'latest' => HiddenUntil::latestAllowed($now)->format('Y-m-d H:i:s'),
            // An empty IN () is no SQL - a value no id has
            'editable' => $editable !== [] ? $editable : ['-'],
        ];
        $types = ['editable' => ArrayParameterType::STRING];

        if ($roundId !== null) {
            $parameters['roundId'] = $roundId;
        }

        /** @var list<array{round_id: string, round_name: string, competition_id: string, competition_name: string, starts_at: string, timezone: string, organised: bool}> $rows */
        $rows = $this->database->executeQuery($query, $parameters, $types)->fetchAllAssociative();

        return array_map(static fn (array $row): HiddenUntilRound => new HiddenUntilRound(
            roundId: $row['round_id'],
            roundName: $row['round_name'],
            competitionId: $row['competition_id'],
            competitionName: $row['competition_name'],
            startsAt: new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')),
            timezone: $row['timezone'],
            organisedByPlayer: $row['organised'],
        ), $rows);
    }
}
