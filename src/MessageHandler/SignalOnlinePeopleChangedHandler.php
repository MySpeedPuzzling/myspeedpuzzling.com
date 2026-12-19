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
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoardSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * `{type: "online.people", roundId}` on the public stopwatch topic of the player's online rounds - who it was about is
 * not in it; after a block or an unblock (`venueToo`) also `online.venue` of the lounges of those rounds' days. The cached directory goes first, so a page that reads at once gets the new one. One statement and nothing
 * more for a player without an online event now.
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
     * The event's participants changed (the participants sheet, a join, the venue door)
     */
    #[AsMessageHandler]
    public function eventChanged(SignalOnlineEventPeopleChanged $message): void
    {
        try {
            $this->onlinePeopleDirectory->forget($message->competitionId);
            $this->tell($this->getOnlinePeople->roundsNowOfEvent($message->competitionId, $this->clock->now()));
        } catch (\Throwable $e) {
            $this->logger->warning('The pages of an online event were not told that its participants changed', ['exception' => $e]);
        }

        // Somebody entered or taken out: the boards' counts and rows (it never throws)
        if ($message->boardToo) {
            $this->onlineBoardSignal->eventChanged($message->competitionId);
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
