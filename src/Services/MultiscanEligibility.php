<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\MultiscanEligibilityReport;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Value\MultiscanAction;

/**
 * Which puzzles of a multiscan tray a batch action applies to, and why the
 * others are skipped. One implementation for the tray (counts on the buttons,
 * reasons under the rows) and for the batch handlers (which refuse anything
 * not eligible) - the numbers the user sees are the numbers the handler enforces.
 *
 * docs/features/multiscan/README.md §4
 */
readonly final class MultiscanEligibility
{
    /**
     * Skips that mean "already done" (the puzzle already is where the action would put it): the tray skips them
     * quietly and counts them in the recap. Every other reason blocks the puzzle, and the tray asks before it applies
     * the action to the rest.
     */
    public const array ALREADY_DONE_REASONS = ['already_in_collection', 'already_in_library', 'already_on_wishlist', 'same_collection', 'already_solved'];

    /**
     * @param list<string> $puzzleIds
     * @param null|string $collectionId the target collection (add, move), null = the system collection
     * @param null|string $sourceCollectionId Remove: the collection the puzzles leave. Move: the collection a puzzle
     *                                        held by several collections leaves when it is one of them (the page the
     *                                        scan was started from). An id or Collection::SYSTEM_ID, null = none
     * @param array<string, string> $chosenSources Move: puzzleId => the collection the player picked for a puzzle held
     *                                             by several collections (wins over $sourceCollectionId)
     */
    public function check(
        MultiscanAction $action,
        array $puzzleIds,
        UserPuzzleStatuses $statuses,
        null|string $collectionId = null,
        null|string $sourceCollectionId = null,
        array $chosenSources = [],
    ): MultiscanEligibilityReport {
        // Collections are keyed by id, the system collection by its marker (GetUserPuzzleStatuses)
        $target = $collectionId ?? Collection::SYSTEM_ID;
        $eligible = [];
        $skipped = [];
        $names = [];
        $lentIds = [];
        $sources = [];
        $sourceOptions = [];

        foreach (array_values(array_unique($puzzleIds)) as $puzzleId) {
            // A lent_puzzle row IS an open lend (a return deletes the row); the holder may have no name
            $lentTo = $statuses->lentToNames[$puzzleId] ?? null;
            $borrowedFrom = $statuses->borrowedFromNames[$puzzleId] ?? null;
            $isLent = isset($statuses->lentPuzzleIds[$puzzleId]);
            $isBorrowed = isset($statuses->borrowedPuzzleIds[$puzzleId]);

            $reason = match ($action) {
                MultiscanAction::AddToLibrary => isset($statuses->puzzleCollections[$puzzleId][$target])
                    ? 'already_in_collection'
                    : null,
                // Each puzzle leaves the collection it is in - no "from" to pick. One the target also holds is eligible
                // too: it only leaves the other one (MovePuzzlesToCollectionHandler)
                MultiscanAction::MoveToCollection => $this->moveSource($puzzleId, $statuses, $target, $sourceCollectionId, $chosenSources, $sources, $sourceOptions),
                MultiscanAction::RemoveFromCollection => $sourceCollectionId === null || !isset($statuses->puzzleCollections[$puzzleId][$sourceCollectionId])
                    ? 'not_in_collection'
                    : null,
                MultiscanAction::AddToWishlist => match (true) {
                    in_array($puzzleId, $statuses->collection, true) => 'already_in_library',
                    in_array($puzzleId, $statuses->wishlist, true) => 'already_on_wishlist',
                    default => null,
                },
                MultiscanAction::Lend => $isLent ? 'already_lent' : null,
                MultiscanAction::Borrow => $isBorrowed ? 'already_borrowed' : null,
                MultiscanAction::Return => ($isLent || $isBorrowed) ? null : 'not_lent',
                // Any finished result, solo or in a pair/team - the same rule MarkPuzzlesSolvedHandler skips by
                MultiscanAction::MarkSolved => $statuses->isSolved($puzzleId) ? 'already_solved' : null,
            };

            if ($isLent && $lentTo !== null) {
                $names[$puzzleId] = $lentTo;
            } elseif ($isBorrowed && $borrowedFrom !== null) {
                $names[$puzzleId] = $borrowedFrom;
            }

            if ($reason !== null) {
                $skipped[$puzzleId] = $reason;
                continue;
            }

            $eligible[] = $puzzleId;

            if ($action === MultiscanAction::Return) {
                $lentIds[$puzzleId] = $statuses->lentPuzzleIds[$puzzleId] ?? $statuses->borrowedPuzzleIds[$puzzleId];
            }
        }

        return new MultiscanEligibilityReport($eligible, $skipped, $names, $lentIds, $sources, $sourceOptions);
    }

    public static function isAlreadyDone(string $reason): bool
    {
        return in_array($reason, self::ALREADY_DONE_REASONS, true);
    }

    /**
     * The collection a puzzle leaves when it moves to $target: the only one holding it besides the target; of several,
     * the one the player picked for it, else the preferred one (the page the scan started from). Null = eligible with
     * its source written to $sources, else the skip reason.
     *
     * @param array<string, string> $chosenSources
     * @param array<string, string> $sources
     * @param array<string, list<string>> $sourceOptions
     */
    private function moveSource(
        string $puzzleId,
        UserPuzzleStatuses $statuses,
        string $target,
        null|string $preferred,
        array $chosenSources,
        array &$sources,
        array &$sourceOptions,
    ): null|string {
        $held = array_map('strval', array_keys($statuses->puzzleCollections[$puzzleId] ?? []));

        if ($held === []) {
            return 'not_in_any_collection';
        }

        $from = array_values(array_filter($held, static fn (string $collection): bool => $collection !== $target));

        $source = match (true) {
            $from === [] => null,
            count($from) === 1 => $from[0],
            isset($chosenSources[$puzzleId]) && in_array($chosenSources[$puzzleId], $from, true) => $chosenSources[$puzzleId],
            $preferred !== null && in_array($preferred, $from, true) => $preferred,
            default => null,
        };

        if ($from === []) {
            return 'same_collection';
        }

        if ($source === null) {
            $sourceOptions[$puzzleId] = $from;

            return 'pick_source';
        }

        $sources[$puzzleId] = $source;

        return null;
    }
}
