<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\BorrowRequest;

use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Query\GetBorrowCandidates;
use SpeedPuzzling\Web\Query\GetBorrowRequests;
use SpeedPuzzling\Web\Query\GetWishedPuzzles;
use SpeedPuzzling\Web\Results\BorrowAskSheet;
use SpeedPuzzling\Web\Results\BorrowCandidate;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Results\WishedPuzzleOverview;
use SpeedPuzzling\Web\Value\BorrowAskSkipReason;

/**
 * What the ask-to-borrow sheet offers for the puzzles picked on the wishlist or a Wishlist collection (docs/features/wishlist-availability.md):
 * each puzzle goes to the owner the suggested plan picks (BorrowPlanBuilder), and the sheet lets the asker move it to
 * another owner of it or leave it out. Only puzzles the asker wishes for (WishedPuzzle); at most AskToBorrowPuzzles::MAX_PUZZLES of them.
 * A puzzle no person can lend goes to an organization the asker follows, where its team shows the collection to followers
 * (docs/features/collections/organization-collections.md O29, O31).
 * Three statements: the wishes, the candidates, the asker's open asks; a fourth only for puzzles no person can lend.
 */
readonly final class BorrowAskSheetBuilder
{
    public function __construct(
        private GetWishedPuzzles $getWishedPuzzles,
        private GetBorrowCandidates $getBorrowCandidates,
        private GetBorrowRequests $getBorrowRequests,
        private BorrowPlanBuilder $borrowPlanBuilder,
    ) {
    }

    /**
     * @param list<string> $pickedPuzzleIds
     */
    public function build(string $askerId, array $pickedPuzzleIds, UserPuzzleStatuses $askerStatuses): BorrowAskSheet
    {
        $wishlist = $this->getWishedPuzzles->among($askerId, $pickedPuzzleIds);
        $picked = array_values(array_filter($pickedPuzzleIds, static fn (string $id): bool => isset($wishlist[$id])));
        $truncated = count($picked) > AskToBorrowPuzzles::MAX_PUZZLES;
        $picked = array_slice($picked, 0, AskToBorrowPuzzles::MAX_PUZZLES);

        $notToBorrow = array_fill_keys([...$askerStatuses->collection, ...$askerStatuses->borrowed], true);
        $asked = $this->getBorrowRequests->openOfAsker($askerId, $picked);
        $candidates = array_values(array_filter(
            $this->getBorrowCandidates->forPuzzles($askerId, $picked),
            static fn (BorrowCandidate $candidate): bool => isset($notToBorrow[$candidate->puzzleId]) === false,
        ));

        $owners = [];
        $ownersByPuzzle = [];
        $lentOutOnly = [];

        foreach ($candidates as $candidate) {
            $owners[$candidate->ownerId] ??= $candidate;

            if ($candidate->lentOut) {
                $lentOutOnly[$candidate->puzzleId] ??= true;

                continue;
            }

            $lentOutOnly[$candidate->puzzleId] = false;

            if (isset($asked[$candidate->puzzleId]) === false) {
                $ownersByPuzzle[$candidate->puzzleId][] = $candidate->ownerId;
            }
        }

        $plan = $this->borrowPlanBuilder->plan(
            array_values(array_filter($candidates, static fn (BorrowCandidate $candidate): bool => isset($asked[$candidate->puzzleId]) === false)),
            $picked,
        );

        // Every owner gets a group - the plan's first, in its order; the rest stay empty until a puzzle moves there
        $puzzlesByOwner = $plan->puzzlesByOwner;

        foreach ($ownersByPuzzle as $ownerIds) {
            foreach ($ownerIds as $ownerId) {
                $puzzlesByOwner[$ownerId] ??= [];
            }
        }

        $missing = array_values(array_filter($plan->unassigned, static fn (string $id): bool => isset($asked[$id]) === false && isset($notToBorrow[$id]) === false));
        $organizations = $this->getBorrowCandidates->fromFollowedOrganizations($askerId, $missing);
        $puzzlesByOrganization = $this->borrowPlanBuilder->planOrganizations($organizations);
        $organizationsByPuzzle = [];

        foreach ($organizations as $candidate) {
            if ($candidate->lentOut) {
                $lentOutOnly[$candidate->puzzleId] ??= true;

                continue;
            }

            $organizationsByPuzzle[$candidate->puzzleId][$candidate->organizationId] = $candidate;
            $puzzlesByOrganization[$candidate->organizationId] ??= [];
        }

        $notAskable = [];

        foreach ($picked as $puzzleId) {
            if ($plan->ownerOf($puzzleId) !== null || isset($organizationsByPuzzle[$puzzleId])) {
                continue;
            }

            $notAskable[$puzzleId] = match (true) {
                isset($asked[$puzzleId]) => BorrowAskSkipReason::AlreadyAsked,
                ($lentOutOnly[$puzzleId] ?? false) === true => BorrowAskSkipReason::LentOut,
                default => BorrowAskSkipReason::Unavailable,
            };
        }

        return new BorrowAskSheet(
            owners: array_intersect_key($owners, $puzzlesByOwner),
            puzzlesByOwner: $puzzlesByOwner,
            ownersByPuzzle: $ownersByPuzzle,
            puzzles: array_filter($wishlist, static fn (WishedPuzzleOverview $puzzle): bool => in_array($puzzle->puzzleId, $picked, true)),
            notAskable: $notAskable,
            truncated: $truncated,
            puzzlesByOrganization: $puzzlesByOrganization,
            organizationsByPuzzle: $organizationsByPuzzle,
        );
    }
}
