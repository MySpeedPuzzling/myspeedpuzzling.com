<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\StopwatchPerson;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Throwable;

/**
 * Tells the open pages of everybody in a shared stopwatch that something about it changed, over the one live stream every
 * signed-in page has. The message says which stopwatch and nothing else, no name and no puzzle: the page asks the server, which
 * knows what this person may see. Sent after the answer, and a lost one costs nothing: a page shown again asks by itself
 */
readonly final class StopwatchNews
{
    public function __construct(
        private AfterResponse $afterResponse,
        private HubInterface $hub,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * One topic for each player, not for each stopwatch: the topic of one page is dropped when another answer writes the
     * subscribe cookie again
     */
    public static function topicOf(string $playerId): string
    {
        return '/stopwatches/' . strtolower($playerId);
    }

    /**
     * @param list<StopwatchPerson> $everybody of the stopwatch, before or after the change. Only who joined is told
     * @param null|UuidInterface $goesOnAs "Back to 0:00" goes on with a new stopwatch
     * @param null|Player $also somebody who was in it until now
     * @param null|int $tappedAtMs of one clock on several phones: when the last tap was, so that a phone can tell how long the news took
     */
    public function tell(Stopwatch $stopwatch, array $everybody, null|Player $except = null, null|UuidInterface $goesOnAs = null, null|Player $also = null, null|int $tappedAtMs = null): void
    {
        $playerIds = [$stopwatch->player->id->toString()];

        foreach ($everybody as $person) {
            if ($person->isJoined() && $person->player !== null) {
                $playerIds[] = $person->player->id->toString();
            }
        }

        if ($also !== null) {
            $playerIds[] = $also->id->toString();
        }

        $playerIds = array_values(array_diff(array_unique($playerIds), [$except?->id->toString()]));

        if ($playerIds === []) {
            return;
        }

        $message = json_encode([
            'type' => 'stopwatch',
            'stopwatchId' => $stopwatch->id->toString(),
            'goesOnAs' => $goesOnAs?->toString(),
            ...($tappedAtMs !== null ? ['tappedAtMs' => $tappedAtMs] : []),
        ], JSON_THROW_ON_ERROR);

        $this->afterResponse->defer(function () use ($playerIds, $message): void {
            foreach ($playerIds as $playerId) {
                try {
                    $this->hub->publish(new Update(self::topicOf($playerId), $message, private: true));
                } catch (Throwable $exception) {
                    // The hub does not answer: it would not for the next one either
                    $this->logger->warning('The others in a stopwatch could not be told of a change', ['exception' => $exception]);

                    return;
                }
            }
        });
    }
}
