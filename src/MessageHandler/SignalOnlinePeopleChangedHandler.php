<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCameraOff;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoardSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\LoungeDay;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * `{type: "online.people", roundId}` on the public stopwatch topic of the player's online rounds - who it was about is
 * not in it; after a block or an unblock (`venueToo`) and after a change of an event's participants also `online.venue` of
 * the lounge. The cached answers go first, so a page that reads at once gets the new ones. One statement and nothing more
 * for a player, or an event, without an online round now.
 */
readonly final class SignalOnlinePeopleChangedHandler
{
    // assets/online/people.js
    public const string MESSAGE_TYPE = 'online.people';

    public function __construct(
        private GetOnlinePeople $getOnlinePeople,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private OnlineBoardSignal $onlineBoardSignal,
        private HubInterface $hub,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private LoungeDays $loungeDays,
        private LoungeSignal $loungeSignal,
        private OnlineAccessLight $onlineAccessLight,
        private AdvanceCameraOff $advanceCameraOff,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SignalOnlinePeopleChanged $message): void
    {
        try {
            $rounds = $this->getOnlinePeople->roundsNowOf($message->playerId, $this->clock->now());

            foreach (array_unique($rounds) as $competitionId) {
                $this->onlinePeopleDirectory->forget($competitionId);
            }

            $this->tell(array_map(strval(...), array_keys($rounds)));

            if ($message->venueToo) {
                $this->tellLounges($rounds);
            }
        } catch (\Throwable $e) {
            // The change itself is committed; the pages read again by themselves within a minute
            $this->logger->warning('The pages of an online event were not told that somebody in it changed', ['exception' => $e]);
        }
    }

    /**
     * The event's participants changed: everything they are in is forgotten before the first page is told. The lounge hears
     * of it too - somebody put into a round that runs is solving now, their camera there is out (LoungeVenue). One signal,
     * however many people changed and days the event has: every page of the event follows it (LoungeSignal), and the
     * answers of the other days name the people's generation
     */
    #[AsMessageHandler]
    public function eventChanged(SignalOnlineEventPeopleChanged $message): void
    {
        $this->onlinePeopleDirectory->forget($message->competitionId);

        // Somebody entered or taken out: the boards' counts and rows (it never throws)
        if ($message->boardToo) {
            $this->onlineBoardSignal->eventChanged($message->competitionId);
        }

        try {
            $roundIds = $this->getOnlinePeople->roundsNowOfEvent($message->competitionId, $this->clock->now());

            if ($roundIds !== []) {
                // The phones of whoever came in or left: before they are told, their next beat knows their round
                $this->onlineAccessLight->eventPeopleChanged($message->competitionId);
                $this->tell($roundIds);
                $day = array_find(
                    $this->loungeDays->allOf($message->competitionId),
                    static fn (LoungeDay $day): bool => array_intersect($day->roundIds(), array_map(strtolower(...), $roundIds)) !== [],
                );

                if ($day !== null) {
                    $this->loungeSignal->venueChanged($day);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('The pages of an online event were not told that its participants changed', ['exception' => $e]);
        }

        if ($message->camerasToo) {
            try {
                $this->advanceCameraOff->inEvent($message->competitionId);
            } catch (\Throwable $e) {
                $this->logger->error('A solve in advance: nobody looked whose camera must go off after a change of the event', ['competition_id' => $message->competitionId, 'exception' => $e]);
            }
        }
    }

    /**
     * A block or an unblock: the lounges of those rounds' days answer the blocked person differently (the blocker's camera
     * left out) - their pages read the venue again now, not at a read of their own minutes later
     *
     * @param array<string, string> $rounds round id => competition id
     */
    private function tellLounges(array $rounds): void
    {
        $roundIds = array_map(static fn (int|string $roundId): string => strtolower((string) $roundId), array_keys($rounds));

        foreach (array_unique($rounds) as $competitionId) {
            foreach ($this->loungeDays->allOf($competitionId) as $day) {
                if (array_intersect($day->roundIds(), $roundIds) !== []) {
                    $this->loungeSignal->venueChanged($day);
                }
            }
        }
    }

    /**
     * @param list<string> $roundIds
     */
    private function tell(array $roundIds): void
    {
        foreach ($roundIds as $roundId) {
            $this->hub->publish(new Update(
                OfficialResultsSubscription::stopwatchTopic($roundId),
                json_encode(['type' => self::MESSAGE_TYPE, 'roundId' => $roundId], JSON_THROW_ON_ERROR),
                private: false,
            ));
        }
    }
}
