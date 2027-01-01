<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchCommonStart;
use SpeedPuzzling\Web\Services\StopwatchNews;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetStopwatchBackToZeroHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchInvitations $stopwatchInvitations,
        private StopwatchNews $stopwatchNews,
        private StopwatchCommonStart $stopwatchCommonStart,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     * @throws StopwatchAlreadyStarted others are in the middle of it
     */
    public function __invoke(SetStopwatchBackToZero $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $new = $this->stopwatchRepository->find($message->newStopwatchId->toString());

        if ($new !== null) {
            // The page makes the new id: sent again, everything is done
            if ($new->isOwnedBy($player) && $message->newStopwatchId->equals($message->stopwatchId) === false) {
                return;
            }

            throw new StopwatchNotFound();
        }

        $old = $this->stopwatchRepository->get($message->stopwatchId->toString());

        if ($old->isOwnedBy($player) === false || $old->status === StopwatchStatus::Finished) {
            throw new StopwatchNotFound();
        }

        if ($old->isShared()) {
            // Nobody joins meanwhile
            $old = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());
        }

        // Also who is gone: somebody taken out must not come back by way of a new stopwatch
        $everybody = $this->stopwatchPersonRepository->withThoseGone($old);
        $clocks = $old->isShared() ? $this->stopwatchCommonStart->clocksThatMayGo($old, $everybody) : [];

        // The puzzle it has already, so nobody asks again whether they may use it
        $new = new Stopwatch($message->newStopwatchId, $player, $old->puzzle);
        $new->takesAfter($old);
        $this->entityManager->persist($new);

        foreach ($everybody as $person) {
            $person->goesOnWith($new);
        }

        if ($everybody !== []) {
            $this->stopwatchInvitations->goOnWith($old, $new);
        }

        if ($old->isShared()) {
            $this->stopwatchNews->tell($old, $everybody, except: $player, goesOnAs: $new->id);
        } elseif ($old->hasCommonStart()) {
            $this->stopwatchCommonStart->withoutClock($old);
        }

        foreach ([$old, ...$clocks] as $stopwatch) {
            $this->entityManager->remove($stopwatch);
        }
    }
}
