<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ResultMedia;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Exceptions\DuplicateCaseChanged;
use SpeedPuzzling\Web\Exceptions\DuplicateCaseNotFound;
use SpeedPuzzling\Web\Message\CompensateXpForDeletedSolve;
use SpeedPuzzling\Web\Message\KeepDuplicateCopy;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultDuplicateCaseRepository;
use SpeedPuzzling\Web\Repository\ResultMediaRepository;
use SpeedPuzzling\Web\Results\DuplicateCopiesDeleted;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesOfRemovedCopy;
use SpeedPuzzling\Web\Services\DuplicateResults\DuplicateCaseSetResolver;
use SpeedPuzzling\Web\Services\DuplicateResults\ResultReviewReactions;
use SpeedPuzzling\Web\Services\FirstTry\FirstTryAssessor;
use SpeedPuzzling\Web\Services\Gallery\GalleryEntriesOfRemovedCopy;
use SpeedPuzzling\Web\Services\RoundResults\SolvingTimeRoundResolver;
use SpeedPuzzling\Web\Value\FirstTryEntry;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Value\SolvingTimeDeletedVia;

/**
 * "Keep this one" / "Delete my copy" on a set of copies (docs/features/duplicate-results.md, "Review page"):
 * every other copy of the set the player tracks is deleted - a copy tracked by somebody else only by them. When the
 * player tracks the kept copy too, it first takes over what only the deleted ones had (photo, comment, competition,
 * and the first-try tag when it may move there), so nothing is lost with them.
 *
 * Every open case with a deleted copy is closed as copy_deleted, for everybody - a teammate copy is a case for each
 * member, and the first deletion settles it for all. A case between two copies that both stay (the kept one and a
 * copy only its tracker may delete, or two such copies) stays open: there are still two results, and their tracker
 * decides about their own copy.
 */
#[AsMessageHandler]
readonly final class KeepDuplicateCopyHandler
{
    public function __construct(
        private DuplicateCaseSetResolver $setResolver,
        private ResultDuplicateCaseRepository $caseRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private FirstTryAssessor $firstTryAssessor,
        private SolvingTimeRoundResolver $roundResolver,
        private ResultReviewReactions $resultReviewReactions,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private CustomValuesOfRemovedCopy $customValuesOfRemovedCopy,
        private ResultMediaRepository $resultMediaRepository,
        private GalleryEntriesOfRemovedCopy $galleryEntriesOfRemovedCopy,
    ) {
    }

    /**
     * @throws DuplicateCaseNotFound
     * @throws DuplicateCaseChanged
     * @throws CanNotModifyOtherPlayersTime
     */
    public function __invoke(KeepDuplicateCopy $message): DuplicateCopiesDeleted
    {
        ['copies' => $copies] = $this->setResolver->resolve($message->caseId, $message->playerId, $message->copyTimeIds);

        $kept = $copies[strtolower($message->keepTimeId)] ?? throw new DuplicateCaseNotFound();
        $player = $this->playerRepository->get($message->playerId);

        $deleted = array_values(array_filter(
            $copies,
            static fn (PuzzleSolvingTime $copy): bool => $copy !== $kept && $copy->isTrackedBy($player),
        ));

        // Nothing of the player's to delete - keeping it would delete somebody else's copy
        if ($deleted === []) {
            throw new CanNotModifyOtherPlayersTime();
        }

        // Oldest first: with several copies to take over from, the original's photo and comment win
        usort($deleted, static fn (PuzzleSolvingTime $a, PuzzleSolvingTime $b): int => $a->trackedAt <=> $b->trackedAt);

        $firstTryLeftOff = false;

        if ($kept->isTrackedBy($player)) {
            $firstTryMayMove = $this->firstTryMayMove($kept, $deleted, $player);
            $firstTryLeftOff = $firstTryMayMove === false;

            $coverBefore = $kept->finishedPuzzlePhoto;

            if ($kept->takeOverFrom($deleted, $player, $firstTryMayMove)) {
                $roundResolution = $this->roundResolver->resolve($kept);
                $kept->roundResolved($roundResolution->round, $roundResolution->chosen);
            }

            if ($coverBefore === null && $kept->finishedPuzzlePhoto !== null) {
                $this->takeOverShowToOthers($kept, $deleted);
            }
        }

        $now = $this->clock->now();
        $deletedIds = array_map(static fn (PuzzleSolvingTime $copy): string => $copy->id->toString(), $deleted);

        foreach ($this->caseRepository->findOpenReferencing($deletedIds) as $openCase) {
            $openCase->copyDeleted($now, $message->via);
        }

        // What the players wrote into their own fields on the copies stays - on the kept result
        // (docs/features/custom-fields.md "When a copy of a result is removed")
        $this->customValuesOfRemovedCopy->moveTo($deleted, $kept);
        // The albums and event hides that named a copy name the kept result (docs/features/galleries.md §4.7)
        $this->galleryEntriesOfRemovedCopy->moveTo($deleted, $kept);

        $badgePlayerIds = [];

        foreach ($deleted as $copy) {
            $copyPuzzleId = $copy->puzzle->id->toString();
            $memberPlayerIds = $copy->memberPlayerIds();

            $this->puzzleSolvingTimeRepository->delete($copy, SolvingTimeDeletedVia::DuplicateKeptCopy);

            // Every member of a pair/team copy earned XP for it (docs/features/xp-levels/README.md) - compensated
            // like a result deleted by hand
            $this->messageBus->dispatch(new CompensateXpForDeletedSolve($copy->id->toString(), $copyPuzzleId, $memberPlayerIds));

            foreach ($memberPlayerIds as $memberPlayerId) {
                $badgePlayerIds[$memberPlayerId] = true;
            }
        }

        // Achievements follow the current results (docs/features/badges.md)
        foreach (array_keys($badgePlayerIds) as $badgePlayerId) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer((string) $badgePlayerId));
        }

        $this->resultReviewReactions->recordFor($player->id->toString());

        return new DuplicateCopiesDeleted(deleted: count($deleted), firstTryLeftOff: $firstTryLeftOff);
    }

    /**
     * The kept result took its cover over from a deleted copy: the copy's "Show to others" decision goes with it
     * (docs/features/result-photos.md) - a photo that was private on the copy stays private, and the kept result's own
     * switch (if it still had one) never shows a photo the player did not switch on.
     *
     * @param list<PuzzleSolvingTime> $deleted
     */
    private function takeOverShowToOthers(PuzzleSolvingTime $kept, array $deleted): void
    {
        $source = null;

        foreach ($deleted as $copy) {
            if ($copy->finishedPuzzlePhoto === $kept->finishedPuzzlePhoto) {
                $source = $copy;

                break;
            }
        }

        // Read, not loaded: the copy is deleted below, its row with it (the foreign key cascades)
        $sourcePublic = $source !== null ? $this->resultMediaRepository->photosPublicOf($source) : null;
        $keptMedia = $this->resultMediaRepository->ofSolvingTime($kept);

        if ($sourcePublic === null) {
            // Nobody decided about the copy's photo: neither about it on the kept result
            if ($keptMedia !== null) {
                $this->resultMediaRepository->delete($keptMedia);
            }

            return;
        }

        if ($keptMedia !== null) {
            $keptMedia->showPhotosToOthers($sourcePublic, $this->clock->now());

            return;
        }

        $this->resultMediaRepository->save(new ResultMedia($kept, $sourcePublic, $this->clock->now()));
    }

    /**
     * Whether a deleted copy's first-try tag may move to the kept one. A solo result: always - it was the player's
     * own first try, nobody else is touched. A pair/team result is a first try for everybody in it, so it must not
     * become a second first try of any of them (docs/features/first-try-integrity.md): the first-try rules decide,
     * the copies deleted now do not count.
     *
     * @param list<PuzzleSolvingTime> $deleted
     * @return bool false only when there is a tag to move and it may not
     */
    private function firstTryMayMove(PuzzleSolvingTime $kept, array $deleted, Player $player): bool
    {
        $tagged = array_filter($deleted, static fn (PuzzleSolvingTime $copy): bool => $copy->firstAttempt);

        if ($kept->firstAttempt || $tagged === [] || $kept->team === null) {
            return true;
        }

        $assessment = $this->firstTryAssessor->assess(new FirstTryEntry(
            actorPlayerId: $player->id->toString(),
            puzzleId: $kept->puzzle->id->toString(),
            memberPlayerIds: array_map('strtolower', $kept->memberPlayerIds()),
            solvedAt: $kept->finishedAt ?? $kept->trackedAt,
            editedTimeId: $kept->id->toString(),
        ));

        $deletedIds = array_map(static fn (PuzzleSolvingTime $copy): string => $copy->id->toString(), $deleted);

        foreach ($assessment->holds as $hold) {
            if (in_array($hold->timeId, $deletedIds, true) === false) {
                return false;
            }
        }

        return true;
    }
}
