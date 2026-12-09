<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultReaction;
use SpeedPuzzling\Web\Exceptions\ResultNotReactable;
use SpeedPuzzling\Web\Message\AddPuzzleToWishList;
use SpeedPuzzling\Web\Message\RemovePuzzleFromWishList;
use SpeedPuzzling\Web\Message\SetResultReaction;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultReactionRepository;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionNotifications;
use SpeedPuzzling\Web\Value\ReactionKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * 👏 and ♡ on a result (docs/features/home-feed/phase-3-reactions-share.md "Reactions: the rules"). Who may react is
 * decided here again, whatever the page showed: signed in, the result one the reactor can open, a result that gets
 * reactions, and not their own. A reaction from a player the owner blocked is accepted exactly like anyone else's (the
 * blocked side must not be able to tell) - only its notification is left out (ReactionNotifications).
 *
 * ♡ means "the puzzle is on your wishlist", like the puzzle page's heart: on = the wishlist entry (the existing command,
 * `removeOnCollectionAdd: true` - "I want it" ends once you own it) + a `want` reaction the owner hears about; off = the
 * wishlist entry goes + this result's `want` reaction. Already on the wishlist: nothing to turn on.
 */
#[AsMessageHandler]
readonly final class SetResultReactionHandler
{
    public function __construct(
        private GetReactableResult $getReactableResult,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ResultReactionRepository $resultReactionRepository,
        private WishListItemRepository $wishListItemRepository,
        private ReactionNotifications $reactionNotifications,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SetResultReaction $message): void
    {
        $result = $this->getReactableResult->forViewer([$message->solvingTimeId], $message->playerId)[strtolower($message->solvingTimeId)] ?? null;

        if ($result === null || $result->canBeReactedToBy($message->playerId) === false) {
            throw new ResultNotReactable();
        }

        $existing = $this->resultReactionRepository->find($result->timeId, $message->playerId, $message->kind);

        if ($message->kind === ReactionKind::Applause) {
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

            return;
        }

        $player = $this->playerRepository->get($message->playerId);
        $puzzle = $this->puzzleRepository->get($result->puzzleId);

        if ($message->on === false) {
            // The heart said "on your wishlist", so that is what goes - and this result's reaction with it. A want
            // reaction on another result of the same puzzle stays ("I wanted it after X" stays true for X's owner)
            $this->messageBus->dispatch(new RemovePuzzleFromWishList($message->playerId, $result->puzzleId));

            if ($existing !== null) {
                $this->resultReactionRepository->delete($existing);
            }

            return;
        }

        // Already wished (from anywhere): the heart is filled, nothing to turn on - the owner's count does not change
        if ($this->wishListItemRepository->findByPlayerAndPuzzle($player, $puzzle) !== null) {
            return;
        }

        // Nested, same transaction (the AddPuzzleSolvingTimeHandler precedent); refuses a secret puzzle
        $this->messageBus->dispatch(new AddPuzzleToWishList(
            playerId: $message->playerId,
            puzzleId: $result->puzzleId,
            removeOnCollectionAdd: $message->removeOnCollectionAdd ?? true,
        ));

        if ($message->withWantReaction === false) {
            return;
        }

        if ($existing !== null) {
            // A want of the puzzle the result showed before it was moved: it counts for nobody - make it this puzzle's
            if ($existing->wantsPuzzle($result->puzzleId) === false) {
                $existing->wantedAgain($puzzle, $this->clock->now());
                $this->reactionNotifications->reacted($result, $message->playerId);
            }

            return;
        }

        $this->resultReactionRepository->save(new ResultReaction(
            id: Uuid::uuid7(),
            solvingTime: $this->puzzleSolvingTimeRepository->get($result->timeId),
            player: $player,
            kind: ReactionKind::Want,
            createdAt: $this->clock->now(),
            puzzle: $puzzle,
        ));
        $this->reactionNotifications->reacted($result, $message->playerId);
    }
}
