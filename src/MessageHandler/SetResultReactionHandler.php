<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultReaction;
use SpeedPuzzling\Web\Exceptions\ResultNotReactable;
use SpeedPuzzling\Web\Message\SetResultReaction;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultReactionRepository;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionNotifications;
use SpeedPuzzling\Web\Value\ReactionKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Applause on a result (docs/features/home-feed/phase-3-reactions-share.md "Reactions: the rules"). Who may applaud is
 * decided here again, whatever the page showed: signed in, the result one the reactor can open, a result that gets
 * reactions, and not their own. Applause from a player the owner blocked is accepted exactly like anyone else's (the
 * blocked side must not be able to tell) - only its notification is left out (ReactionNotifications).
 */
#[AsMessageHandler]
readonly final class SetResultReactionHandler
{
    public function __construct(
        private GetReactableResult $getReactableResult,
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultReactionRepository $resultReactionRepository,
        private ReactionNotifications $reactionNotifications,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SetResultReaction $message): void
    {
        $result = $this->getReactableResult->forViewer([$message->solvingTimeId], $message->playerId)[strtolower($message->solvingTimeId)] ?? null;

        if ($result === null || $result->canBeReactedToBy($message->playerId, $message->on) === false) {
            throw new ResultNotReactable();
        }

        // A player who hid applause sees no reactions row at all (docs/features/home-feed/phase-4-comments.md)
        if ($this->playerRepository->get($message->playerId)->reactionsOptedOut) {
            throw new ResultNotReactable();
        }

        $existing = $this->resultReactionRepository->find($result->timeId, $message->playerId, $message->kind);

        if ($message->on === false) {
            if ($existing !== null) {
                $this->resultReactionRepository->delete($existing);
            }

            return;
        }

        if ($existing !== null) {
            return;
        }

        $this->resultReactionRepository->save(new ResultReaction(
            id: Uuid::uuid7(),
            solvingTime: $this->puzzleSolvingTimeRepository->get($result->timeId),
            player: $this->playerRepository->get($message->playerId),
            kind: ReactionKind::Applause,
            createdAt: $this->clock->now(),
        ));
        $this->reactionNotifications->reacted($result, $message->playerId);
    }
}
