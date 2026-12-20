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
 *   `{type: "online.venue", roundId}` (the day's first round) in one update on the stopwatch topics of **every online
 *   round of the event**: a page follows the rounds its event had when its state was read
 *   (OfficialResultsSubscription::forOnlineParticipantOfEvent()), so a round added since - the day's first one now, or a
 *   day of its own - would be told on a topic no open page follows. The hub hands one update once to a page, however many
 *   of its topics it follows. lounge_panel.js reads `venue` after a random 0-2 s, at most once per 3 s.
 * - clockChanged(): the same signal with `clock: true` - a round's clock moved (start, countdown, end, Reset): who solves now
 *   may have changed, so every page reads `people` again too (compete_controller.js; the strip of "other participants").
 *   Not on every voice or camera: those change nothing there, and 150 pages would read for each.
 * - chatChanged(): a new or deleted chat message - `{type: "online.lounge", roundId}` the same way (never `online.message`:
 *   the messages panel would read again on every line of the chat).
 * - both also tell the moderation page on hostsTopic() (`venue.signal`, like the hosts' other lists).
 *
 * Public topics on purpose: nothing but the type and a round. A Mercure failure never fails the write: logged (warning),
 * the pages catch up by polling (7-8 s without a stream, lounge_panel.js).
 */
final readonly class LoungeSignal
{
    public const string VENUE_TYPE = 'online.venue';
    public const string CHAT_TYPE = 'online.lounge';
    // A table's chat (F3): a type of its own - a page not at that table (and every page of an older release) ignores it
    public const string TABLE_CHAT_TYPE = 'online.table';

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
        $this->forgetAndPublish($day);
    }

    /**
     * A round's clock moved (RoundStopwatchLiveUpdates) - the venue and `people` are read again, on every day of the event:
     * who solves a round after midnight leaves the lounge of the evening before too
     */
    public function clockChanged(LoungeDay $day): void
    {
        $this->forgetAndPublish($day, ['clock' => true], $day->eventScopes());
    }

    /**
     * @param array<string, bool> $more
     * @param null|list<string> $scopes whose cached answer is forgotten - null: the day's own
     */
    private function forgetAndPublish(LoungeDay $day, array $more = [], null|array $scopes = null): void
    {
        try {
            foreach ($scopes ?? [$day->scope] as $scope) {
                $this->loungeVenue->forget($scope);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not forget a lounge\'s cached answer', ['exception' => $exception]);
        }

        $this->publish($day, self::VENUE_TYPE, $more);
    }

    /**
     * A table's chat (F3) names its table: only the pages sitting there read it (the id is in every lounge page's venue
     * answer already - nothing new is told)
     */
    public function chatChanged(LoungeDay $day, null|string $tableId = null): void
    {
        if ($tableId === null) {
            $this->publish($day, self::CHAT_TYPE);

            return;
        }

        $this->publish($day, self::TABLE_CHAT_TYPE, ['table' => strtolower($tableId)]);
    }

    /**
     * Only the moderation page (a report)
     */
    public function hostsOnly(string $competitionId): void
    {
        $this->send([self::hostsTopic($competitionId)], ['type' => OnlineVenueLiveUpdates::SIGNAL_TYPE]);
    }

    /**
     * @param array<string, bool|string> $more
     */
    private function publish(LoungeDay $day, string $type, array $more = []): void
    {
        $roundId = strtolower($day->firstRound()->id->toString());

        $this->send(
            array_map(OfficialResultsSubscription::stopwatchTopic(...), array_values(array_unique([$roundId, ...$day->roundIds(), ...$day->eventRoundIds()]))),
            ['type' => $type, 'roundId' => $roundId, ...$more],
        );
        $this->hostsOnly($day->competitionId);
    }

    /**
     * @param list<string> $topics
     * @param array<string, string|bool> $data
     */
    private function send(array $topics, array $data): void
    {
        try {
            $this->hub->publish(new Update($topics, json_encode($data, JSON_THROW_ON_ERROR), private: false));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not signal a lounge', [
                'topics' => $topics,
                'exception' => $exception,
            ]);
        }
    }
}
