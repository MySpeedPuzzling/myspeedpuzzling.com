<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingPuzzleBoxChanges;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxChangeOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleBoxState;

/**
 * Suggested changes of boxes while they wait (docs/features/multi-box/README.md "part 8"). Whatever changes a box closes
 * the suggestions it leaves nothing to do for, in its own transaction; closeAll() is the daily check. One whose box or
 * puzzles hold a secret one waits for the reveal untouched: closing it would say something about that puzzle.
 */
readonly final class PuzzleBoxChangeRequests
{
    public function __construct(
        private PuzzleBoxChangeRequestRepository $repository,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxContents $contents,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Nobody has a limit who decides about suggestions themselves.
     */
    public function hasRoomFor(Player $player, PuzzleBox $box): bool
    {
        return $player->isAdmin || $player->isModerator() || count(array_filter(
            $this->repository->pendingOf($box->id),
            static fn (PuzzleBoxChangeRequest $request): bool => $request->isFrom($player),
        )) < TooManyWaitingPuzzleBoxChanges::MAX;
    }

    /**
     * What is suggested, with the puzzles as they are now.
     *
     * @param list<PuzzleBoxChangeRequest> $requests
     * @param array<string, string> $mergedNow Puzzle id => the puzzle it is merged into by the merge running right now
     * @return list<PuzzleBoxProposal> In the order of the requests
     */
    public function proposalsOf(array $requests, array $mergedNow = []): array
    {
        $proposals = array_map(static fn (PuzzleBoxChangeRequest $request): PuzzleBoxProposal => $request->proposal(), $requests);
        $puzzleIds = array_values(array_unique(array_merge([], ...array_map(static fn (PuzzleBoxProposal $proposal): array => $proposal->puzzleIds(), $proposals))));

        if ($puzzleIds === []) {
            return $proposals;
        }

        $stored = $this->getCurrentPuzzleIds->of($puzzleIds);
        $currentIds = [];

        foreach ($puzzleIds as $puzzleId) {
            $currentIds[$puzzleId] = MergeRequestPuzzles::resolve([$puzzleId], $stored, $mergedNow)->onlyCurrentId();
        }

        return array_map(static fn (PuzzleBoxProposal $proposal): PuzzleBoxProposal => $proposal->withCurrentPuzzles($currentIds), $proposals);
    }

    /**
     * The suggestion somebody is about to decide, with the puzzles of its box and its own locked: a merge that closes it at
     * this moment finishes first.
     *
     * @throws PuzzleBoxChangeRequestNotFound
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     */
    public function lockedForDecision(string $changeRequestId): PuzzleBoxChangeRequest
    {
        $request = $this->repository->get($changeRequestId);
        $box = $this->puzzleBoxRepository->find($request->puzzleBoxId->toString());

        if ($box !== null) {
            $this->contents->lock($box, $this->proposalsOf([$request])[0]->puzzleIds());
            $this->repository->refresh($request);
        }

        if ($request->isPending() === false) {
            throw new PuzzleBoxChangeRequestAlreadyDecided();
        }

        return $request;
    }

    /**
     * It waits unseen until the reveal, so nobody decides it either.
     *
     * @throws PuzzleIsStillSecret
     */
    public function assertNothingSecret(PuzzleBoxChangeRequest $request, PuzzleBox $box): void
    {
        $secret = $this->isPuzzleKeptSecret->among([...$this->puzzleBoxRepository->puzzleIdsOf($box), ...$this->proposalsOf([$request])[0]->puzzleIds()]);

        if ($secret !== []) {
            throw new PuzzleIsStillSecret($secret[0]);
        }
    }

    /**
     * What came of it, for whoever suggested it - nobody is told what they decided themselves.
     *
     * @param null|Player $by Null = a merge or the daily check closed it
     */
    public function tellWhoSuggested(PuzzleBoxChangeRequest $request, NotificationType $type, null|Player $by): void
    {
        if ($request->reporter === null || ($by !== null && $request->isFrom($by))) {
            return;
        }

        $this->notificationRepository->save(new Notification(
            id: Uuid::uuid7(),
            player: $request->reporter,
            type: $type,
            notifiedAt: $this->clock->now(),
            targetBoxChangeRequest: $request,
        ));
    }

    /**
     * @param list<PuzzleBoxItem> $items The places as they are after the change
     * @param null|string $exceptId The suggestion this change comes from
     */
    public function afterBoxChange(PuzzleBox $box, array $items, Player $by, null|string $exceptId = null): void
    {
        $this->closeDone(PuzzleBoxState::of($box, $items), array_values(array_filter(
            $this->repository->pendingOf($box->id),
            static fn (PuzzleBoxChangeRequest $request): bool => $request->id->toString() !== strtolower($exceptId ?? ''),
        )), $by);
    }

    public function afterBoxUndone(PuzzleBox $box, Player $by): void
    {
        foreach ($this->repository->pendingOf($box->id) as $request) {
            $this->close($request, PuzzleBoxChangeOutdatedReason::BoxGone, $by);
        }
    }

    /**
     * Without a review - nobody judged it.
     */
    public function close(PuzzleBoxChangeRequest $request, PuzzleBoxChangeOutdatedReason $reason, null|Player $by): void
    {
        $request->close($reason, $this->clock->now());
        $this->tellWhoSuggested($request, NotificationType::PuzzleBoxChangeClosed, $by);
    }

    /**
     * Inside the merge's transaction, its places moved in memory and the merged puzzles still in the database. Only
     * suggestions about these puzzles: theirs are the rows the merge has locked.
     *
     * @param list<Puzzle> $mergedPuzzles
     */
    public function afterMerge(Puzzle $survivor, array $mergedPuzzles): void
    {
        $mergedNow = [];

        foreach ($mergedPuzzles as $mergedPuzzle) {
            $mergedNow[strtolower($mergedPuzzle->id->toString())] = strtolower($survivor->id->toString());
        }

        foreach ($this->pendingByBox() as $boxId => $requests) {
            $box = $this->puzzleBoxRepository->find($boxId);

            if ($box === null) {
                continue;
            }

            $state = PuzzleBoxState::of($box, $this->puzzleBoxRepository->itemsOf($box), $mergedNow);
            $isInBox = isset($state->places[strtolower($survivor->id->toString())]);
            $about = [];

            foreach ($this->proposalsOf($requests, $mergedNow) as $index => $proposal) {
                if ($isInBox || in_array(strtolower($survivor->id->toString()), $proposal->puzzleIds(), true)) {
                    $about[] = $requests[$index];
                }
            }

            $this->closeDone($state, $about, mergedNow: $mergedNow);
        }
    }

    /**
     * @return int How many were closed
     */
    public function closeAll(): int
    {
        $closed = 0;

        foreach ($this->pendingByBox() as $boxId => $requests) {
            $box = $this->puzzleBoxRepository->find($boxId);

            if ($box !== null) {
                $closed += $this->closeDone(PuzzleBoxState::of($box, $this->puzzleBoxRepository->itemsOf($box)), $requests);

                continue;
            }

            foreach ($requests as $request) {
                $this->close($request, PuzzleBoxChangeOutdatedReason::BoxGone, null);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * @return array<string, list<PuzzleBoxChangeRequest>>
     */
    private function pendingByBox(): array
    {
        $byBox = [];

        foreach ($this->repository->pending() as $request) {
            $byBox[$request->puzzleBoxId->toString()][] = $request;
        }

        return $byBox;
    }

    /**
     * @param list<PuzzleBoxChangeRequest> $requests
     * @param array<string, string> $mergedNow
     */
    private function closeDone(PuzzleBoxState $box, array $requests, null|Player $by = null, array $mergedNow = []): int
    {
        $closed = 0;

        foreach ($this->proposalsOf($requests, $mergedNow) as $index => $proposal) {
            // Decided in this transaction, and still waiting in the database only
            if ($requests[$index]->isPending() === false || $proposal->leftFor($box)->isEmpty() === false) {
                continue;
            }

            if ($this->isPuzzleKeptSecret->among([...array_map(strval(...), array_keys($box->places)), ...$proposal->puzzleIds()]) !== []) {
                continue;
            }

            $this->close($requests[$index], PuzzleBoxChangeOutdatedReason::AlreadyApplied, $by);
            $closed++;
        }

        return $closed;
    }
}
