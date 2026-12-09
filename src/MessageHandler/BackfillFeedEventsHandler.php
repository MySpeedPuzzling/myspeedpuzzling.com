<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\Services\HomeFeed\FeedFactsCalculator;
use SpeedPuzzling\Web\Services\HomeFeed\FeedResultRows;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One UTC day of Home's feed log from history (D17): finishes - the same skips as FeedResultRows::belongsInFeed() and
 * their facts through the same FeedFactsCalculator, so live and backfilled facts never disagree -, listings and
 * published rounds of results. No achievements: a backfilled day would only repeat the launch and drop stamps.
 *
 * Idempotent: rows go in with `ON CONFLICT (dedupe_key) DO NOTHING`, in chunks of 200 - a genuine bulk operation over
 * rows that must not be loaded one by one as entities (the CLAUDE.md exception). Times needing verification get rows,
 * like live ones: they are filtered when the feed is read.
 */
#[AsMessageHandler]
readonly final class BackfillFeedEventsHandler
{
    private const int CHUNK = 200;

    public function __construct(
        private Connection $database,
        private FeedFactsCalculator $factsCalculator,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(BackfillFeedEvents $message): int
    {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $message->day, new DateTimeZone('UTC'));

        if ($from === false) {
            return 0;
        }

        $parameters = [
            'from' => $from->format('Y-m-d H:i:s'),
            'to' => $from->modify('+1 day')->format('Y-m-d H:i:s'),
            'lateDays' => FeedResultRows::LATE_LOGGED_DAYS,
        ];
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $rows = [];

        /** @var list<array{id: string, player_id: string, tracked_at: string, team: null|string, competition_id: null|string, country: null|string, pieces_count: int|string}> $finishes */
        $finishes = $this->database->executeQuery(<<<SQL
SELECT t.id, t.player_id, t.tracked_at, t.team, t.competition_id, pl.country, z.pieces_count
FROM puzzle_solving_time t
JOIN player pl ON pl.id = t.player_id
JOIN puzzle z ON z.id = t.puzzle_id
WHERE t.tracked_at >= :from AND t.tracked_at < :to
    AND (t.created_via IS NULL OR t.created_via NOT IN ('event_import', 'spreadsheet_import', 'bulk'))
    AND t.pieces_placed IS NULL
    AND t.relay_result_id IS NULL
    AND (t.finished_at IS NULL OR t.finished_at >= t.tracked_at - make_interval(days => :lateDays))
ORDER BY t.tracked_at
SQL, $parameters)->fetchAllAssociative();

        foreach ($finishes as $finish) {
            $calculated = $this->factsCalculator->calculate($finish['id'], $finish['player_id']);
            $participants = [$finish['player_id']];

            if ($finish['team'] !== null) {
                /** @var array{puzzlers?: list<array{player_id?: null|string}>} $team */
                $team = Json::decode($finish['team'], forceArrays: true);

                foreach ($team['puzzlers'] ?? [] as $puzzler) {
                    if (isset($puzzler['player_id']) && $puzzler['player_id'] !== '') {
                        $participants[] = $puzzler['player_id'];
                    }
                }
            }

            $rows[] = [
                'kind' => FeedEventKind::Finish->value,
                'dedupe_key' => FeedResultRows::dedupeKey($finish['id']),
                'occurred_at' => $finish['tracked_at'],
                'actor_id' => $finish['player_id'],
                'participant_ids' => Json::encode(array_values(array_unique($participants))),
                'actor_country' => self::country($finish['country']),
                'competition_id' => $finish['competition_id'],
                'solving_time_id' => $finish['id'],
                'listing_id' => null,
                'competition_round_id' => null,
                'pieces_count' => (int) $finish['pieces_count'],
                'weight' => $calculated['weight'],
                'facts' => Json::encode((object) $calculated['facts']->toArray()),
            ];
        }

        /** @var list<array{id: string, player_id: string, added_at: string, country: null|string, pieces_count: int|string}> $listings */
        $listings = $this->database->executeQuery(<<<SQL
SELECT l.id, l.player_id, l.added_at, pl.country, z.pieces_count
FROM sell_swap_list_item l
JOIN player pl ON pl.id = l.player_id
JOIN puzzle z ON z.id = l.puzzle_id
WHERE l.added_at >= :from AND l.added_at < :to AND l.published_on_marketplace = true
SQL, $parameters)->fetchAllAssociative();

        foreach ($listings as $listing) {
            $rows[] = [
                'kind' => FeedEventKind::Listing->value,
                'dedupe_key' => 'listing:' . $listing['id'],
                'occurred_at' => $listing['added_at'],
                'actor_id' => $listing['player_id'],
                'participant_ids' => Json::encode([$listing['player_id']]),
                'actor_country' => self::country($listing['country']),
                'competition_id' => null,
                'solving_time_id' => null,
                'listing_id' => $listing['id'],
                'competition_round_id' => null,
                'pieces_count' => (int) $listing['pieces_count'],
                'weight' => 0,
                'facts' => '{}',
            ];
        }

        /** @var list<array{id: string, competition_id: string, published_at: string, results_count: int|string}> $rounds */
        $rounds = $this->database->executeQuery(<<<SQL
SELECT
    cr.id,
    cr.competition_id,
    COALESCE(cr.results_first_published_at, cr.results_published_at) AS published_at,
    (SELECT COUNT(*) FROM puzzle_solving_time r WHERE r.competition_round_id = cr.id AND r.suspicious = false AND r.pieces_placed IS NULL) AS results_count
FROM competition_round cr
WHERE cr.results_published_at IS NOT NULL
    AND COALESCE(cr.results_first_published_at, cr.results_published_at) >= :from
    AND COALESCE(cr.results_first_published_at, cr.results_published_at) < :to
SQL, $parameters)->fetchAllAssociative();

        foreach ($rounds as $round) {
            // A round without a single finished result is no news (and "0 results" above a link looks broken)
            if ((int) $round['results_count'] === 0) {
                continue;
            }

            $rows[] = [
                'kind' => FeedEventKind::RoundResults->value,
                'dedupe_key' => 'round:' . $round['id'],
                'occurred_at' => $round['published_at'],
                'actor_id' => null,
                'participant_ids' => '[]',
                'actor_country' => null,
                'competition_id' => $round['competition_id'],
                'solving_time_id' => null,
                'listing_id' => null,
                'competition_round_id' => $round['id'],
                'pieces_count' => null,
                'weight' => 2,
                'facts' => Json::encode((object) (new FeedFacts(resultsCount: (int) $round['results_count']))->toArray()),
            ];
        }

        $inserted = 0;

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $values = [];
            $bind = [];

            foreach ($chunk as $index => $row) {
                $values[] = "(:id{$index}, :kind{$index}, :dedupe{$index}, :occurred{$index}, :actor{$index}, CAST(:participants{$index} AS JSONB), :country{$index}, :competition{$index}, :time{$index}, :listing{$index}, :round{$index}, :pieces{$index}, :weight{$index}, CAST(:facts{$index} AS JSONB), :now)";
                $bind += [
                    "id{$index}" => Uuid::uuid7()->toString(),
                    "kind{$index}" => $row['kind'],
                    "dedupe{$index}" => $row['dedupe_key'],
                    "occurred{$index}" => $row['occurred_at'],
                    "actor{$index}" => $row['actor_id'],
                    "participants{$index}" => $row['participant_ids'],
                    "country{$index}" => $row['actor_country'],
                    "competition{$index}" => $row['competition_id'],
                    "time{$index}" => $row['solving_time_id'],
                    "listing{$index}" => $row['listing_id'],
                    "round{$index}" => $row['competition_round_id'],
                    "pieces{$index}" => $row['pieces_count'],
                    "weight{$index}" => $row['weight'],
                    "facts{$index}" => $row['facts'],
                ];
            }

            $bind['now'] = $now;

            $inserted += (int) $this->database->executeStatement(
                'INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, actor_id, participant_ids, actor_country, competition_id, solving_time_id, listing_id, competition_round_id, pieces_count, weight, facts, created_at) VALUES '
                . implode(', ', $values)
                . ' ON CONFLICT (dedupe_key) DO NOTHING',
                $bind,
            );
        }

        return $inserted;
    }

    private static function country(null|string $country): null|string
    {
        return $country !== null && strlen($country) === 2 ? strtolower($country) : null;
    }
}
