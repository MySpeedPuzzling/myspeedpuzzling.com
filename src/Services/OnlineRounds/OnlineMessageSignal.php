<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Data-free signals of an online round's messages (docs/features/online-competitions/venue-parts.md §0 "Live updates",
 * §2), published by the controllers after the commit - the pages read what they show themselves:
 *
 * - toEverybody(): a host's message - `{type: "online.message", roundId}` on the round's public stopwatch topic, which
 *   every phone of the event follows already. A page waits a random 0-2 s and reads `messages` at most once per 3 s
 *   (assets/online/messages_panel.js); round_state.js pushAction() lets a message with a `type` pass.
 * - toHosts(): a puzzler's message, read or handled - `{type: "venue.signal"}` on the hosts' own topic hostsTopic() (the
 *   control room's list, assets/controllers/online_messages_host_controller.js through online_venue_live.js VenueLive).
 *   Never the stopwatch topic: 150 phones would read again for a message none of them may see.
 *
 * Public topics on purpose: nothing but the type and the round. A Mercure failure never fails the write: logged
 * (warning), the pages catch up by polling (20 s).
 */
final readonly class OnlineMessageSignal
{
    public const string MESSAGE_TYPE = 'online.message';

    public function __construct(
        private HubInterface $hub,
        private LoggerInterface $logger,
    ) {
    }

    public static function hostsTopic(string $roundId): string
    {
        return '/online-round/messages/' . strtolower($roundId);
    }

    public function toEverybody(string $roundId): void
    {
        $roundId = strtolower($roundId);
        $this->publish(OfficialResultsSubscription::stopwatchTopic($roundId), ['type' => self::MESSAGE_TYPE, 'roundId' => $roundId]);
    }

    public function toHosts(string $roundId): void
    {
        $this->publish(self::hostsTopic($roundId), ['type' => OnlineVenueLiveUpdates::SIGNAL_TYPE]);
    }

    /**
     * @param array<string, string> $data
     */
    private function publish(string $topic, array $data): void
    {
        try {
            $this->hub->publish(new Update($topic, json_encode($data, JSON_THROW_ON_ERROR), private: false));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not signal an online round\'s messages', [
                'topic' => $topic,
                'exception' => $exception,
            ]);
        }
    }
}
