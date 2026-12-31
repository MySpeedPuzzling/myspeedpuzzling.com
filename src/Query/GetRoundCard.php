<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\LockScreenSettings;
use SpeedPuzzling\Web\Results\RoundCardFacts;
use SpeedPuzzling\Web\Results\RoundCardPerson;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\LiveResultsBeforePublishing;
use SpeedPuzzling\Web\Value\LockScreenSwitch;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\RoundCardClock;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * What the lock screen cards of a competition round say, and to whom (docs/features/mobile-apps/lock-screen.md "A round"). Asked
 * again at every look at the round, for every delivery and when a phone registers a card: people() is the one gate - going,
 * the event public, an online one not before GetDueEventReminders::ONLINE_EVENTS_FROM, their own switch.
 *
 * It never reads a puzzle and never another person: a card has no place for either.
 */
readonly final class GetRoundCard
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|RoundCardFacts null = the round was deleted
     */
    public function facts(string $roundId): null|RoundCardFacts
    {
        $isOnline = EventIsOnline::sql('c', 'cs');
        $going = CompetitionParticipantGoing::sql('cp');
        $solo = RoundCategory::Solo->value;
        $showsResultsNow = LiveResultsBeforePublishing::sql('c');

        /** @var false|array{id: string, competition_id: string, name: string, generated_name: null|string, slug: null|string, category: string, minutes_limit: null|int, starts_at: string, start_known: bool, timezone: null|string, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, results_published_at: null|string, extra_minutes: null|int, event_name: string, event_slug: null|string, series_name: null|string, series_slug: null|string, country: null|string, series_country: null|string, is_online: bool, competitor_pages: bool, shows_results_now: bool, entries: int, finished: int} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    cr.id, cr.competition_id, cr.name, cr.generated_name::text AS generated_name, cr.slug, cr.category, cr.minutes_limit,
    cr.starts_at, cr.day_known AND cr.start_time_known AS start_known, cr.timezone,
    cr.stopwatch_status, cr.stopwatch_started_at, cr.stopwatch_stopped_at, cr.results_published_at,
    (SELECT online_round.extra_minutes FROM online_round WHERE online_round.round_id = cr.id) AS extra_minutes,
    c.name AS event_name, c.slug AS event_slug, cs.name AS series_name, cs.slug AS series_slug,
    c.location_country_code AS country, cs.location_country_code AS series_country,
    {$isOnline} AS is_online, c.competitor_pages, {$showsResultsNow} AS shows_results_now,
    counted.entries, counted.finished
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
CROSS JOIN LATERAL (
    SELECT COUNT(*) AS entries, COUNT(entry.result_seconds) AS finished
    FROM (
        SELECT cpr.result_seconds
        FROM competition_participant_round cpr
        INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
        WHERE cr.category = '{$solo}' AND cpr.round_id = cr.id AND cpr.result_did_not_start = false AND {$going}
        UNION ALL
        SELECT ct.result_seconds
        FROM competition_team ct
        WHERE cr.category <> '{$solo}' AND ct.round_id = cr.id AND ct.result_did_not_start = false
            AND EXISTS (
                SELECT 1 FROM competition_participant_round cpr
                INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
                WHERE cpr.team_id = ct.id AND {$going}
            )
    ) entry
) counted
WHERE cr.id = :roundId
SQL,
            ['roundId' => $roundId],
        );

        if ($row === false) {
            return null;
        }

        return new RoundCardFacts(
            roundId: strtolower($row['id']),
            competitionId: strtolower($row['competition_id']),
            name: $row['name'],
            generatedName: GeneratedRoundName::fromJson($row['generated_name']),
            slug: $row['slug'],
            category: RoundCategory::from($row['category']),
            minutesLimit: $row['minutes_limit'],
            timezone: RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country']),
            event: new CompetitionReference($row['event_name'], $row['event_slug'], $row['series_name'], $row['series_slug']),
            isOnline: $row['is_online'],
            hasCompetitorPages: $row['competitor_pages'],
            showsResultsNow: $row['shows_results_now'],
            clock: RoundCardClock::of(
                startsAt: $row['start_known'] ? self::moment($row['starts_at']) : null,
                stopwatchStatus: $row['stopwatch_status'],
                stopwatchStartedAt: self::moment($row['stopwatch_started_at']),
                stopwatchStoppedAt: self::moment($row['stopwatch_stopped_at']),
                minutesLimit: $row['minutes_limit'],
                publishedAt: self::moment($row['results_published_at']),
                isOnline: $row['is_online'],
                extraMinutes: $row['extra_minutes'] ?? 0,
                now: $this->clock->now(),
            ),
            entries: $row['entries'],
            finished: $row['finished'],
        );
    }

    /**
     * Who may have the round's card now, by player id
     *
     * @param null|list<string> $playerIds only these
     * @return array<string, RoundCardPerson>
     */
    public function people(string $roundId, null|array $playerIds = null): array
    {
        if ($playerIds === []) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isOnline = EventIsOnline::sql('c', 'cs');
        $table = PersonsTableSql::name('c', 'cr', 'cpr', 'ct');
        $solo = RoundCategory::Solo->value;
        $only = $playerIds !== null ? 'AND cp.player_id IN (:playerIds)' : '';

        /** @var list<array{player_id: string, locale: null|string, participant_id: string, entry_id: string, team_id: null|string, is_solo: bool, table_name: null|string, result_seconds: null|int, categories: null|string, lock_screen: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT DISTINCT ON (cp.player_id)
    cp.player_id, player.locale, cp.id AS participant_id, cpr.id AS entry_id, ct.id AS team_id, cr.category = '{$solo}' AS is_solo,
    {$table} AS table_name,
    CASE WHEN cr.category = '{$solo}' THEN cpr.result_seconds ELSE ct.result_seconds END AS result_seconds,
    push_settings.categories::text AS categories, push_settings.lock_screen::text AS lock_screen
FROM competition_participant_round cpr
INNER JOIN competition_round cr ON cr.id = cpr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
INNER JOIN player ON player.id = cp.player_id
LEFT JOIN competition_team ct ON ct.id = cpr.team_id
LEFT JOIN push_settings ON push_settings.player_id = cp.player_id
WHERE cpr.round_id = :roundId
    AND {$going}
    AND {$visible}
    AND (CAST(:onlineToo AS BOOLEAN) OR NOT {$isOnline})
    {$only}
ORDER BY cp.player_id, cp.id
SQL,
            [
                'roundId' => $roundId,
                'onlineToo' => GetDueEventReminders::isOnlineToo($this->clock->now()) ? 'true' : 'false',
                ...($playerIds !== null ? ['playerIds' => $playerIds] : []),
            ],
            $playerIds !== null ? ['playerIds' => ArrayParameterType::STRING] : [],
        );

        $people = [];

        foreach ($rows as $row) {
            if (new LockScreenSettings(self::switches($row['lock_screen']))->isOn(LockScreenSwitch::Competitions) === false) {
                continue;
            }

            $playerId = strtolower($row['player_id']);

            $people[$playerId] = new RoundCardPerson(
                playerId: $playerId,
                locale: $row['locale'],
                participantId: strtolower($row['participant_id']),
                entry: match (true) {
                    $row['is_solo'] => RoundEntryRef::participantRound($row['entry_id']),
                    $row['team_id'] !== null => RoundEntryRef::team($row['team_id']),
                    default => null,
                },
                table: $row['table_name'],
                resultSeconds: $row['result_seconds'],
                hearsReminders: self::switches($row['categories'])[PushCategory::RoundSoon->value] ?? PushCategory::RoundSoon->enabledByDefault(),
            );
        }

        return $people;
    }

    /**
     * The round whose card an open page of theirs may show: of two in one day the later one, as on the phone
     */
    public function liveRoundOf(string $playerId): null|string
    {
        $start = RoundStartSql::start('cr');

        $roundId = $this->database->fetchOne(
            <<<SQL
SELECT cr.id
FROM round_card
INNER JOIN competition_round cr ON cr.id = round_card.round_id
INNER JOIN competition_participant_round cpr ON cpr.round_id = cr.id
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
WHERE cp.player_id = :playerId
    AND round_card.said_phase IS NOT NULL
    AND round_card.next_look_at IS NOT NULL
ORDER BY {$start} DESC, cr.id
LIMIT 1
SQL,
            ['playerId' => $playerId],
        );

        return is_string($roundId) ? strtolower($roundId) : null;
    }

    /**
     * @return array<string, bool>
     */
    private static function switches(null|string $json): array
    {
        $switches = $json !== null ? json_decode($json, true) : null;

        /** @var array<string, bool> */
        return is_array($switches) ? array_filter($switches, is_bool(...)) : [];
    }

    /**
     * @return ($moment is null ? null : DateTimeImmutable)
     */
    private static function moment(null|string $moment): null|DateTimeImmutable
    {
        return $moment !== null ? new DateTimeImmutable($moment, new DateTimeZone('UTC')) : null;
    }
}
