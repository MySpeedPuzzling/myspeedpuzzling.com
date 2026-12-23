<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Message\AddPuzzlesToCollection;
use SpeedPuzzling\Web\Message\AddPuzzlesToWishList;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Results\WholeBoxAdded;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Just this puzzle / The whole box" when a puzzle is added to a collection or to the wishlist
 * (docs/features/multi-box/README.md "As built: part 4"). A box is never an item itself: its puzzles are added, each once -
 * the ones already there are left alone. "All of them as one picture" is never added with the box.
 */
readonly final class WholeBox
{
    public function __construct(
        private GetPuzzleBoxes $getPuzzleBoxes,
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private MultiscanEligibility $eligibility,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * The boxes this puzzle is one of several in - not those it is the "all as one picture" of.
     *
     * @return list<PuzzleBoxView>
     */
    public function offeredWith(string $puzzleId): array
    {
        return self::withOthers($this->getPuzzleBoxes->ofPuzzle($puzzleId), $puzzleId);
    }

    /**
     * offeredWith() for a page that has read the puzzle's boxes already.
     *
     * @param array<PuzzleBoxView> $boxes
     * @return list<PuzzleBoxView>
     */
    public static function withOthers(array $boxes, string $puzzleId): array
    {
        return array_values(array_filter(
            $boxes,
            static fn (PuzzleBoxView $box): bool => $box->count() > 1 && $box->numberOf($puzzleId) !== null,
        ));
    }

    /**
     * Null for "Just this puzzle" - and for a box that was undone while the form was open.
     *
     * @param list<PuzzleBoxView> $offered
     */
    public static function chosen(array $offered, string $boxId): null|PuzzleBoxView
    {
        foreach ($offered as $box) {
            if ($box->boxId === $boxId) {
                return $box;
            }
        }

        return null;
    }

    /**
     * The first of these boxes the collection does not hold whole - null when it holds all of them.
     *
     * @param list<PuzzleBoxView> $boxes
     */
    public static function firstNotAllIn(array $boxes, UserPuzzleStatuses $statuses, string $collectionId): null|PuzzleBoxView
    {
        foreach ($boxes as $box) {
            foreach ($box->puzzleIds() as $puzzleId) {
                if (isset($statuses->puzzleCollections[$puzzleId][$collectionId]) === false) {
                    return $box;
                }
            }
        }

        return null;
    }

    /**
     * @param null|string $collectionId null = the system collection
     */
    public function addToCollection(string $playerId, PuzzleBoxView $box, null|string $collectionId, null|string $comment): WholeBoxAdded
    {
        $report = $this->eligibility->check(MultiscanAction::AddToLibrary, $box->puzzleIds(), $this->freshStatuses($playerId), $collectionId);

        if ($report->eligible !== []) {
            $this->messageBus->dispatch(new AddPuzzlesToCollection($playerId, $report->eligible, $collectionId, $comment));
            $this->getUserPuzzleStatuses->reset();
        }

        return new WholeBoxAdded($report->eligible, count($report->skipped));
    }

    /**
     * Puzzles the player owns are left out, like the ones wished for already.
     */
    public function addToWishlist(string $playerId, PuzzleBoxView $box, bool $removeOnCollectionAdd): WholeBoxAdded
    {
        $report = $this->eligibility->check(MultiscanAction::AddToWishlist, $box->puzzleIds(), $this->freshStatuses($playerId));

        if ($report->eligible !== []) {
            $this->messageBus->dispatch(new AddPuzzlesToWishList($playerId, $report->eligible, $removeOnCollectionAdd));
            $this->getUserPuzzleStatuses->reset();
        }

        return new WholeBoxAdded($report->eligible, count($report->skipped));
    }

    // Read before this request's own writes (a new collection), the page reads them again afterwards
    private function freshStatuses(string $playerId): UserPuzzleStatuses
    {
        $this->getUserPuzzleStatuses->reset();

        return $this->getUserPuzzleStatuses->byPlayerId($playerId);
    }
}
