<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Data-free signals of a lounge (docs/features/online-competitions/venue-parts.md §0 "Live updates", §4), published by
 * the controllers after the commit - the pages read what they show themselves:
 *
 * - venueChanged(): voices, hands, a switch - the shared answer is forgotten (LoungeVenue::forget()), then
 *   `{type: "online.venue", roundId}` on the stopwatch topic of the day's first round. Every phone of the event follows
 *   every online round's topic already (OfficialResultsSubscription::forOnlineParticipantOfEvent()), so once is enough;
 *   lounge_panel.js reads `venue` after a random 0-2 s, at most once per 3 s.
 * - chatChanged(): a new or deleted chat message - `{type: "online.lounge", roundId}` the same way (never `online.message`:
 *   the messages panel would read again on every line of the chat).
 * - both also tell the moderation page on hostsTopic() (`venue.signal`, like the hosts' other lists).
 *
 * Public topics on purpose: nothing but the type and a round. A Mercure failure never fails the write: logged (warning),
 * the pages catch up by polling (20 s).
 */
final readonly class LoungeSignal
{
    public const string VENUE_TYPE = 'online.venue';
    public const string CHAT_TYPE = 'online.lounge';

    public function __construct(
        private HubInterface $hub,
        private LoungeVenue $loungeVenue,
        private LoggerInterface $logger,
    ) {
    }

    public static function hostsTopic(string $competitionId): string
    {
        return '/online-lounge/moderation/' . strtolower($competitionId);
    }

    public function venueChanged(LoungeDay $day): void
    {
        try {
            $this->loungeVenue->forget($day->scope);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not forget a lounge\'s cached answer', ['exception' => $exception]);
        }

        $this->publish($day, self::VENUE_TYPE);
    }

    public function chatChanged(LoungeDay $day): void
    {
        $this->publish($day, self::CHAT_TYPE);
    }

    /**
     * Only the moderation page (a report)
     */
    public function hostsOnly(string $competitionId): void
    {
        $this->send([self::hostsTopic($competitionId) => ['type' => OnlineVenueLiveUpdates::SIGNAL_TYPE]]);
    }

    private function publish(LoungeDay $day, string $type): void
    {
        $roundId = strtolower($day->firstRound()->id->toString());

        $this->send([
            OfficialResultsSubscription::stopwatchTopic($roundId) => ['type' => $type, 'roundId' => $roundId],
            self::hostsTopic($day->competitionId) => ['type' => OnlineVenueLiveUpdates::SIGNAL_TYPE],
        ]);
    }

    /**
     * @param array<string, array<string, string>> $updates
     */
    private function send(array $updates): void
    {
        foreach ($updates as $topic => $data) {
            try {
                $this->hub->publish(new Update($topic, json_encode($data, JSON_THROW_ON_ERROR), private: false));
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not signal a lounge', [
                    'topic' => $topic,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
