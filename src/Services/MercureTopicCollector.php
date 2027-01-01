<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Services\DataImport\ImportProgress;
use Symfony\Contracts\Service\ResetInterface;

final class MercureTopicCollector implements ResetInterface
{
    /** @var list<string> */
    private array $topics = [];

    public function __construct(
        private readonly StopwatchTogether $stopwatchTogether,
    ) {
    }

    public function addTopic(string $topic): void
    {
        if (!in_array($topic, $this->topics, true)) {
            $this->topics[] = $topic;
        }
    }

    /** @return list<string> */
    public function getTopics(): array
    {
        return $this->topics;
    }

    /**
     * @param bool $withStopwatches false on the pages of online events: they stay as they are until 28 February 2027 (docs/TODO.md)
     * @return list<string>
     */
    public function getAllTopicsForPlayer(string $playerId, bool $withStopwatches = true): array
    {
        $baseTopics = [
            '/unread-count/' . $playerId,
            '/conversations/' . $playerId,
            // The bell's unread count (docs/features/notifications.md "Live badge")
            MercureNotifier::notificationsCountTopic($playerId),
            // The progress of the player's spreadsheet imports (ImportProgress). One topic per player, not per
            // import: a topic of one page would be dropped whenever another request rewrites the subscribe cookie
            ImportProgress::topicOf($playerId),
        ];

        // Only for whom the switch is on: every topic makes the cookie of every signed-in page longer
        if ($withStopwatches && $this->stopwatchTogether->isOn()) {
            $baseTopics[] = StopwatchNews::topicOf($playerId);
        }

        $allTopics = $baseTopics;
        foreach ($this->topics as $topic) {
            if (!in_array($topic, $allTopics, true)) {
                $allTopics[] = $topic;
            }
        }

        return $allTopics;
    }

    public function reset(): void
    {
        $this->topics = [];
    }
}
