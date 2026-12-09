<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ReweighFeedEvents;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Recomputes `feed_event.weight` of finish rows with today's FeedWeight::of() - the same facts, seconds and "at an
 * event" the writer used (FeedFactsCalculator), so a re-tuned rule reaches the stored log. Idempotent: an unchanged
 * weight is not written.
 *
 * A genuine bulk operation (the CLAUDE.md exception, like the feed prune): tens of thousands of rows whose weight is a
 * pure function of columns they already hold - loading each FeedEvent through the unit of work would cost minutes and
 * memory for one integer. So it reads one UTC day at a time with DBAL, decides in PHP (the rule stays in one place,
 * FeedWeight), and writes only the changed ids, one UPDATE … FROM (VALUES …) per day.
 */
#[AsMessageHandler]
readonly final class ReweighFeedEventsHandler
{
    private const int ROWS_PER_UPDATE = 1000;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{rows: int, changed: int, before: array<int, int>, after: array<int, int>}
     */
    public function __invoke(ReweighFeedEvents $message): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $before = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
        $after = $before;
        $rows = 0;
        $changed = 0;

        for ($daysAgo = max(0, $message->days); $daysAgo >= 0; $daysAgo--) {
            $dayStart = $today->modify("-{$daysAgo} days");

            /** @var list<array{id: string, weight: int|string, facts: string, seconds_to_solve: null|int|string, at_event: bool}> $day */
            $day = $this->database->executeQuery(
                "SELECT fe.id, fe.weight, fe.facts, pst.seconds_to_solve, pst.competition_id IS NOT NULL AS at_event
                FROM feed_event fe
                JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id
                WHERE fe.kind = 'finish' AND fe.occurred_at >= :from AND fe.occurred_at < :to",
                ['from' => $dayStart->format('Y-m-d H:i:s'), 'to' => $dayStart->modify('+1 day')->format('Y-m-d H:i:s')],
            )->fetchAllAssociative();

            $updates = [];

            foreach ($day as $row) {
                /** @var array<mixed> $facts */
                $facts = Json::decode($row['facts'], forceArrays: true);
                $old = (int) $row['weight'];
                $new = FeedWeight::of(
                    FeedFacts::fromArray($facts),
                    $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null,
                    $row['at_event'],
                );

                $rows++;
                $before[$old] = ($before[$old] ?? 0) + 1;
                $after[$new] = ($after[$new] ?? 0) + 1;

                if ($new !== $old) {
                    $updates[$row['id']] = $new;
                }
            }

            foreach (array_chunk($updates, self::ROWS_PER_UPDATE, true) as $chunk) {
                $values = [];
                $parameters = [];
                $index = 0;

                foreach ($chunk as $id => $weight) {
                    $values[] = "(CAST(:id{$index} AS UUID), CAST(:weight{$index} AS SMALLINT))";
                    $parameters["id{$index}"] = $id;
                    $parameters["weight{$index}"] = $weight;
                    $index++;
                }

                $changed += (int) $this->database->executeStatement(
                    'UPDATE feed_event fe SET weight = v.weight FROM (VALUES ' . implode(', ', $values) . ') AS v(id, weight) WHERE fe.id = v.id',
                    $parameters,
                );
            }
        }

        return ['rows' => $rows, 'changed' => $changed, 'before' => $before, 'after' => $after];
    }
}
