<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class GiveAnotherAdvanceTryHandler
{
    public function __construct(
        private OnlineAdvanceRunRepository $runRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(GiveAnotherAdvanceTry $message): void
    {
        $run = $this->runRepository->getToChange($message->roundId, $message->runId);

        if ($run->onlineEntry->entry->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineAdvanceRunNotFound();
        }

        $latest = $this->runRepository->latestOf($run->onlineEntry->id->toString());

        // Only after the last one, and never while its recording waits for the decision or is accepted
        if ($latest !== $run || $run->mayBeFollowedByAnother() === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::CHANGED_MEANWHILE);
        }

        if ($run->anotherTryAt === null) {
            $run->giveAnotherTry($this->playerRepository->get($message->actingPlayerId), $this->clock->now());
        }
    }
}
