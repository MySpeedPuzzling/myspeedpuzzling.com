<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the other devices of an online entry that its finish or its devices changed (docs/features/online-competitions/
 * venue.md §4): a Done or an undo on the notebook reaches the camera phone, which takes the photo and the burst for that
 * moment from its buffer - and the phone of a partner in a pair/team the result their one phone recorded, whether it was
 * replaced by that phone or never got ready. A private Mercure topic per round entry (in a pair/team round the TEAM's -
 * which member's row holds the entry is known only once a phone was ready, keyOf()), in the subscription of every personal
 * link that opens the entry (OfficialResultsSubscription::forOnlineParticipantOfEvent()). The message is a signal only -
 * `{type: "online.entry"}`, no time, no id - the page fetches its state (compete_controller.js). A page that misses it
 * fetches it on its own every 15 s while a paired round runs.
 *
 * Called by the controller after the dispatch returned (committed), only for an entry with devices in a pairing or of a
 * pair/team (RecordedOnlineEntryEvents::$signalEntries). A Mercure failure is logged and never fails the request.
 */
final readonly class OnlineEntryLiveSignal
{
    public const string MESSAGE_TYPE = 'online.entry';

    public function __construct(
        private HubInterface $hub,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * What topic() and changed() take for a round entry: its team, or the row itself
     */
    public static function keyOf(CompetitionParticipantRound $entry): string
    {
        return ($entry->team ?? $entry)->id->toString();
    }

    public static function topic(string $entryId): string
    {
        return '/online-entry/' . strtolower($entryId);
    }

    public function changed(string $entryId): void
    {
        try {
            $this->hub->publish(new Update(
                self::topic($entryId),
                json_encode(['type' => self::MESSAGE_TYPE], JSON_THROW_ON_ERROR),
                private: true,
            ));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not tell the other devices of an online entry about a change', [
                'entry_id' => $entryId,
                'exception' => $exception,
            ]);
        }
    }
}
