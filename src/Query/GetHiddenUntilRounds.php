<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HiddenUntilRound;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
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
        // The logo it shows (EventLogo: own, series', a publicly visible organization's)
        $logo = EventLogo::sql('c', 'cs', 'logo_o');
        $logoOrganization = EventLogo::sqlJoinOrganization('logo_o', 'c', 'cs');

        $query = <<<SQL
SELECT
    cr.id AS round_id,
    cr.name AS round_name,
    cr.generated_name AS round_generated_name,
    c.id AS competition_id,
    c.name AS competition_name,
    c.shortcut AS competition_shortcut,
    cs.name AS series_name,
    cs.shortcut AS series_shortcut,
    {$logo} AS logo,
    c.location,
    c.location_country_code,
    c.is_online,
    cr.starts_at,
    {$zone} AS timezone,
    (c.id::text IN (:editable)) AS organised
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
{$logoOrganization}
WHERE cr.starts_at > :earliest
    AND cr.starts_at <= :latest
    AND cr.start_time_known = true
    -- Its day not known yet (RoundDay): no start to wait for
    AND cr.day_known = true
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

        /** @var list<array{round_id: string, round_name: string, round_generated_name: null|string, competition_id: string, competition_name: string, competition_shortcut: null|string, series_name: null|string, series_shortcut: null|string, logo: null|string, location: null|string, location_country_code: null|string, is_online: bool, starts_at: string, timezone: string, organised: bool}> $rows */
        $rows = $this->database->executeQuery($query, $parameters, $types)->fetchAllAssociative();

        return array_map(static fn (array $row): HiddenUntilRound => new HiddenUntilRound(
            roundId: $row['round_id'],
            roundName: $row['round_name'],
            roundGeneratedName: GeneratedRoundName::fromJson($row['round_generated_name']),
            competitionId: $row['competition_id'],
            competitionName: $row['competition_name'],
            startsAt: new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')),
            timezone: $row['timezone'],
            organisedByPlayer: $row['organised'],
            competitionShortcut: $row['competition_shortcut'],
            seriesName: $row['series_name'],
            seriesShortcut: $row['series_shortcut'],
            logo: $row['logo'],
            location: $row['location'],
            locationCountryCode: CountryCode::fromCode($row['location_country_code']),
            isOnline: $row['is_online'],
        ), $rows);
    }
}
