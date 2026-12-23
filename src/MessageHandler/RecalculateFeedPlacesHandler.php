<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use SpeedPuzzling\Web\Message\RecalculateFeedPlaces;
use SpeedPuzzling\Web\Services\HomeFeed\FeedFactsCalculator;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * `rank`, `of`, `puzzle_record` and `record_previous` of one UTC day's finish rows, still "as of" each result's `tracked_at`, through the
 * writer's own FeedFactsCalculator - and the weight that follows from them. Every other fact stays as it was written.
 * Idempotent: an unchanged row is not written.
 *
 * A genuine bulk operation (the CLAUDE.md exception, like ReweighFeedEventsHandler): well over a thousand rows a day,
 * four keys of a JSON column each - not loaded as entities.
 */
#[AsMessageHandler]
readonly final class RecalculateFeedPlacesHandler
{
    private const array PLACE_KEYS = ['rank' => true, 'of' => true, 'puzzle_record' => true, 'record_previous' => true];

    public function __construct(
        private Connection $database,
        private FeedFactsCalculator $factsCalculator,
    ) {
    }

    /**
     * @return array{rows: int, changed: int}
     */
    public function __invoke(RecalculateFeedPlaces $message): array
    {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $message->day, new DateTimeZone('UTC'));

        if ($from === false) {
            return ['rows' => 0, 'changed' => 0];
        }

        /** @var list<array{id: string, solving_time_id: string, actor_id: string, weight: int|string, facts: string, seconds_to_solve: int|string, at_event: bool}> $rows */
        $rows = $this->database->executeQuery(
            "SELECT fe.id, fe.solving_time_id, fe.actor_id, fe.weight, fe.facts, pst.seconds_to_solve, pst.competition_id IS NOT NULL AS at_event
            FROM feed_event fe
            JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
            WHERE fe.kind = 'finish'
                AND fe.occurred_at >= :from AND fe.occurred_at < :to
                AND fe.actor_id IS NOT NULL
                -- A relax solve has no place
                AND pst.seconds_to_solve IS NOT NULL",
            ['from' => $from->format('Y-m-d H:i:s'), 'to' => $from->modify('+1 day')->format('Y-m-d H:i:s')],
        )->fetchAllAssociative();

        $changed = 0;

        foreach ($rows as $row) {
            /** @var array<string, int|bool> $stored */
            $stored = Json::decode($row['facts'], forceArrays: true);
            $calculated = $this->factsCalculator->calculate($row['solving_time_id'], $row['actor_id'])['facts']->toArray();
            $place = array_intersect_key($calculated, self::PLACE_KEYS);
            $facts = array_diff_key($stored, self::PLACE_KEYS) + $place;
            $weight = FeedWeight::of(FeedFacts::fromArray($facts), (int) $row['seconds_to_solve'], $row['at_event']);

            // Loose on purpose: the same keys and values, in whatever order
            if ($facts == $stored && $weight === (int) $row['weight']) {
                continue;
            }

            $changed += (int) $this->database->executeStatement(
                "UPDATE feed_event
                SET facts = (facts - 'rank' - 'of' - 'puzzle_record' - 'record_previous') || CAST(:place AS JSONB), weight = :weight
                WHERE id = :id",
                ['place' => Json::encode((object) $place), 'weight' => $weight, 'id' => $row['id']],
            );
        }

        return ['rows' => count($rows), 'changed' => $changed];
    }
}
