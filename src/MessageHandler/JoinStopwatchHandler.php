<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StopwatchPerson;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\StopwatchCommonStart;
use SpeedPuzzling\Web\Services\StopwatchNews;
use SpeedPuzzling\Web\Services\StopwatchSameClock;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Asks again what the page asked before it showed "Join" (GetStopwatchToJoin). Every refusal is the same one: which of the reasons
 * it was is nobody's business
 */
#[AsMessageHandler]
readonly final class JoinStopwatchHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private GetUserBlocks $getUserBlocks,
        private StopwatchInvitations $stopwatchInvitations,
        private StopwatchNews $stopwatchNews,
        private StopwatchCommonStart $stopwatchCommonStart,
        private StopwatchSameClock $stopwatchSameClock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     * @throws TooManyStopwatchPeople
     */
    public function __invoke(JoinStopwatch $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        $now = $this->clock->now();

        if (
            $this->stopwatchSameClock->mayBeJoined($stopwatch, $now) === false
            || $stopwatch->isOwnedBy($player)
            || $this->getUserBlocks->blockedEitherWay($player->id->toString(), [$stopwatch->player->id->toString()]) !== []
        ) {
            throw new StopwatchNotFound();
        }

        $everybody = $this->stopwatchPersonRepository->withThoseGone($stopwatch);
        $person = array_find($everybody, static fn (StopwatchPerson $person): bool => $person->player?->id->equals($player->id) === true);

        $hasStarted = $stopwatch->startedAt() !== null;

        // Tapped twice
        if ($person?->isJoined() === true && ($hasStarted === false || $person->ownStopwatch !== null || $stopwatch->kind === StopwatchKind::Together)) {
            return;
        }

        if ($person === null || $person->isGone()) {
            if ($message->codeHash === null || $stopwatch->isOpenedBy($message->codeHash, $now) === false || $person?->removedByOwner === true) {
                throw new StopwatchNotFound();
            }

            if (count(array_filter($everybody, static fn (StopwatchPerson $person): bool => $person->isGone() === false)) >= PuzzlersGrouping::MOST_CO_PUZZLERS) {
                throw new TooManyStopwatchPeople();
            }

            $person ??= new StopwatchPerson(
                id: Uuid::uuid7(),
                stopwatch: $stopwatch,
                player: $player,
                guestName: null,
                addedBy: $player,
                addedAt: $now,
                position: $everybody === [] ? 0 : $everybody[count($everybody) - 1]->position + 1,
            );
            $this->stopwatchPersonRepository->save($person);
        }

        $person->joins($now);

        // Answered: the line stays, as read
        foreach ($this->stopwatchInvitations->ofPerson($person) as $invitation) {
            $invitation->readBy($now);
        }

        // One phone's until now
        $stopwatch->becomesTogether();

        if ($hasStarted && $stopwatch->kind === StopwatchKind::Each) {
            $this->stopwatchCommonStart->forLatecomer($person);
        }

        $this->stopwatchNews->tell($stopwatch, $everybody, except: $player);
    }
}
