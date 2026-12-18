<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The data-free `online.giveaway` signal (docs/features/online-competitions/venue-parts.md §0 "Live updates", §6): a
 * giveaway drew, replaced, or a prize was chosen or skipped - `{type: "online.giveaway", roundId}` on the public
 * stopwatch topic of each of the event's online rounds around now (GetOnlinePeople::roundsNowOfEvent(), the same rounds
 * `online.people` goes to - every phone of the event follows them). Nothing of who or what is in it; the winner's card
 * (assets/online/winner_panel.js) reads `giveaways` again, spread over 2 s. Sent by the controllers after the commit; a
 * failure never fails the write (logged, the card asks every 20 s without a stream). round_state.js pushAction()
 * ignores a type it does not know.
 */
final readonly class OnlineGiveawaySignal
{
    public const string MESSAGE_TYPE = 'online.giveaway';

    public function __construct(
        private GetOnlinePeople $getOnlinePeople,
        private HubInterface $hub,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function changed(string $competitionId): void
    {
        try {
            foreach ($this->getOnlinePeople->roundsNowOfEvent(strtolower($competitionId), $this->clock->now()) as $roundId) {
                $roundId = strtolower($roundId);
                $this->hub->publish(new Update(
                    OfficialResultsSubscription::stopwatchTopic($roundId),
                    json_encode(['type' => self::MESSAGE_TYPE, 'roundId' => $roundId], JSON_THROW_ON_ERROR),
                    private: false,
                ));
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not signal an online event\'s giveaways', ['exception' => $exception]);
        }
    }
}
