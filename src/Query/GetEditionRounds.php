<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\League\LeagueLink;
use SpeedPuzzling\Web\Results\EditionRoundPuzzle;
use SpeedPuzzling\Web\Results\RoundPuzzleSlot;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundBadgeColor;
use SpeedPuzzling\Web\Value\RoundTimezone;

readonly final class GetEditionRounds
{
    private RoundPuzzlesVisibleNow $roundPuzzlesVisibleNow;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
        // Built here rather than injected: callers (and the secret puzzle tests) construct this query with the
        // connection and their clock only
        $this->roundPuzzlesVisibleNow = new RoundPuzzlesVisibleNow($database);
    }

    /**
     * @return array<EditionRoundDetail>
     */
    public function forCompetition(string $competitionId): array
    {
        // A published round that is a night of public leagues: its round results page says where it counts (round-results.md
        // "Divisions") - published leagues with a public home only, in this statement so the pages pay nothing for it
        $publicLeagues = GetLeaguePublicHead::sqlPublicLeaguesJson('l.id IN (SELECT league_lw.league_id FROM league_week_round league_lwr INNER JOIN league_week league_lw ON league_lw.id = league_lwr.week_id WHERE league_lwr.round_id = cr.id)');
        $roundsQuery = <<<SQL
SELECT
    cr.id,
    cr.name,
    cr.generated_name,
    cr.minutes_limit,
    cr.starts_at,
    cr.start_time_known,
    cr.day_known,
    cr.category,
    cr.badge_background_color,
    cr.badge_text_color,
    cr.slug,
    cr.results_link,
    cr.timezone,
    cr.results_published_at IS NOT NULL AS results_published,
    cr.puzzle_format,
    cr.puzzles_to_solve,
    -- The stopwatch's first start while it runs or counts down - a round started before its schedule is running now,
    -- not "in 8 days" (spws-demo-ux-leftovers.md §8.4); stopped (a rehearsal ended) or reset = the schedule again
    CASE WHEN cr.stopwatch_status IN ('running', 'scheduled') THEN COALESCE(cr.stopwatch_first_started_at, cr.stopwatch_started_at) END AS stopwatch_first_started_at,
    c.location_country_code,
    tz_cs.location_country_code AS series_country_code,
    -- The round's online timing has a hall (OnlineRound::hasHall(): live video on, or a simple timer's Stage - venue-parts.md
    -- §3 "As built: A4") - its watch page, in this statement so the pages pay nothing for it
    (COALESCE(o_r.video_enabled, false) OR COALESCE(o_r.camera_mode = 'none', false)) AS online_video,
    -- The event's "Allow spectators" (venue-parts.md §3 "As built: S"): the watch page exists only while it is on
    COALESCE(oss.spectators_allowed, false) AS spectators_allowed,
    -- The event's Broadcast on with the organiser's YouTube stream, for a round with online timing: its "Watch the
    -- broadcast" (venue-parts.md §3 "As built: B") - the stored link, checked in PHP (YoutubeVideoId)
    CASE WHEN o_r.round_id IS NOT NULL AND oss.broadcast_enabled THEN oss.youtube_url END AS broadcast_youtube_url,
    -- Accepted unofficial results of a published round (docs/features/online-competitions/venue-parts.md §5) - the
    -- round page reads them only when there are any, so an untouched round runs no statement more
    (cr.results_published_at IS NOT NULL AND EXISTS (SELECT 1 FROM round_unofficial_result urr WHERE urr.round_id = cr.id AND urr.status = 'accepted')) AS has_unofficial_results,
    CASE WHEN cr.results_published_at IS NOT NULL THEN {$publicLeagues} END AS public_leagues
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series tz_cs ON tz_cs.id = c.series_id
LEFT JOIN online_round o_r ON o_r.round_id = cr.id
LEFT JOIN online_stage_settings oss ON oss.competition_id = c.id
WHERE cr.competition_id = :competitionId
-- The position decides a round's automatic colour (RoundBadgeColor) - the same order everywhere, ties by id
ORDER BY cr.starts_at, cr.id
SQL;

        $rounds = $this->database
            ->executeQuery($roundsQuery, ['competitionId' => $competitionId])
            ->fetchAllAssociative();

        if ($rounds === []) {
            return [];
        }

        /** @var list<string> $roundIds */
        $roundIds = array_column($rounds, 'id');

        // The one rule of what of a round's puzzles anybody may see now (secret puzzle reveal, the puzzle's own
        // hide_until / hide_image_until embargo) - shared with every competition toolkit surface
        /** @var array<string, array<EditionRoundPuzzle>> $puzzlesByRound */
        $puzzlesByRound = [];
        /** @var array<string, list<RoundPuzzleSlot>> $slotsByRound */
        $slotsByRound = [];
        foreach ($this->roundPuzzlesVisibleNow->forRounds($roundIds, $this->clock->now()) as $roundId => $visible) {
            $slotsByRound[$roundId] = $visible->slots;

            foreach ($visible->puzzles as $puzzle) {
                $puzzlesByRound[$roundId][] = new EditionRoundPuzzle(
                    puzzleId: $puzzle->puzzleId,
                    puzzleName: $puzzle->puzzleName,
                    piecesCount: $puzzle->piecesCount,
                    puzzleImage: $puzzle->puzzleImage,
                    puzzleImageRatio: $puzzle->puzzleImageRatio,
                    manufacturerName: $puzzle->manufacturerName,
                    hidden: false,
                    imageHidden: $puzzle->imageHidden,
                    pictureWaitsForResults: $puzzle->pictureWaitsForResults,
                );
            }
        }

        // Rounds come ordered by start, so the index is the round's position in the schedule
        return array_map(static function (array $row, int $schedulePosition) use ($puzzlesByRound, $slotsByRound): EditionRoundDetail {
            /** @var array{id: string, name: string, generated_name: null|string, minutes_limit: null|int|string, starts_at: string, start_time_known: bool, day_known: bool, category: string, badge_background_color: null|string, badge_text_color: null|string, slug: null|string, results_link: null|string, timezone: null|string, results_published: bool, puzzle_format: string, puzzles_to_solve: null|int|string, stopwatch_first_started_at: null|string, location_country_code: null|string, series_country_code: null|string, online_video: bool, spectators_allowed: bool, broadcast_youtube_url: null|string, has_unofficial_results: bool, public_leagues: null|string} $row */

            $color = RoundBadgeColor::background($row['badge_background_color'], $schedulePosition);
            $puzzleFormat = RoundPuzzleFormat::tryFrom($row['puzzle_format']) ?? RoundPuzzleFormat::Total;

            return new EditionRoundDetail(
                id: $row['id'],
                name: $row['name'],
                generatedName: GeneratedRoundName::fromJson($row['generated_name']),
                startsAt: new DateTimeImmutable($row['starts_at']),
                minutesLimit: $row['minutes_limit'] !== null ? (int) $row['minutes_limit'] : null,
                category: RoundCategory::from($row['category']),
                badgeBackgroundColor: $row['badge_background_color'],
                badgeTextColor: $row['badge_text_color'],
                puzzles: $puzzlesByRound[$row['id']] ?? [],
                color: $color,
                textColor: RoundBadgeColor::text($color),
                slug: $row['slug'],
                resultsLink: $row['results_link'],
                timezone: RoundTimezone::resolve($row['timezone'], $row['location_country_code'], $row['series_country_code']),
                timezoneAssumed: RoundTimezone::isAssumed($row['timezone'], $row['location_country_code'], $row['series_country_code']),
                resultsPublished: $row['results_published'],
                onlineVideo: $row['online_video'],
                startTimeKnown: $row['start_time_known'],
                puzzleFormat: $puzzleFormat,
                puzzlesToSolve: $puzzleFormat === RoundPuzzleFormat::Pick && $row['puzzles_to_solve'] !== null ? (int) $row['puzzles_to_solve'] : null,
                // A pick round's places - what its entries' records name (competition toolkit A5 chips)
                puzzleSlots: $puzzleFormat === RoundPuzzleFormat::Pick ? ($slotsByRound[$row['id']] ?? []) : [],
                stopwatchStartedAt: $row['stopwatch_first_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_first_started_at'], new \DateTimeZone('UTC')) : null,
                leagues: LeagueLink::listFromJson($row['public_leagues']),
                dayKnown: $row['day_known'],
                hasUnofficialResults: $row['has_unofficial_results'],
                spectatorsAllowed: $row['spectators_allowed'],
                broadcastYoutubeUrl: $row['broadcast_youtube_url'],
            );
        }, $rounds, array_keys($rounds));
    }
}
