<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\MultiscanEligibility;
use SpeedPuzzling\Web\Value\MultiscanAction;

final class MultiscanEligibilityTest extends TestCase
{
    private const string OWNED = 'p-owned';
    private const string LENT = 'p-lent';
    private const string BORROWED = 'p-borrowed';
    private const string WISHED = 'p-wished';
    private const string UNNAMED_HOLDER = 'p-unnamed-holder';
    private const string FRESH = 'p-fresh';

    private function statuses(): UserPuzzleStatuses
    {
        return new UserPuzzleStatuses(
            solved: [],
            wishlist: [self::WISHED],
            unsolved: [],
            collection: [self::OWNED, self::LENT],
            borrowed: [self::BORROWED],
            lent: [self::LENT, self::UNNAMED_HOLDER],
            sellSwap: [],
            lentPuzzleIds: [self::LENT => 'lent-1', self::UNNAMED_HOLDER => 'lent-2'],
            borrowedPuzzleIds: [self::BORROWED => 'lent-3'],
            puzzleCollections: [
                self::OWNED => [Collection::SYSTEM_ID => '__system_collection__', 'col-1' => 'Favourites'],
                self::LENT => [Collection::SYSTEM_ID => '__system_collection__'],
            ],
            lentToNames: [self::LENT => 'Anna'],
            borrowedFromNames: [self::BORROWED => 'Petr'],
        );
    }

    public function testAddToLibrarySkipsWhatIsAlreadyInThatCollection(): void
    {
        $report = (new MultiscanEligibility())->check(MultiscanAction::AddToLibrary, [self::OWNED, self::FRESH, self::OWNED], $this->statuses());

        self::assertSame([self::FRESH], $report->eligible);
        self::assertSame(['already_in_collection'], array_values($report->skipped));

        $named = (new MultiscanEligibility())->check(MultiscanAction::AddToLibrary, [self::OWNED, self::LENT], $this->statuses(), 'col-1');
        self::assertSame([self::LENT], $named->eligible, 'LENT is in the system collection only, so it can go into Favourites');
    }

    public function testMoveTakesEachPuzzleFromTheCollectionItIsIn(): void
    {
        $eligibility = new MultiscanEligibility();

        // OWNED is in the system collection and Favourites: the page's collection (preferred) decides
        $move = $eligibility->check(MultiscanAction::MoveToCollection, [self::OWNED, self::LENT, self::FRESH], $this->statuses(), 'col-2', 'col-1');
        self::assertSame([self::OWNED, self::LENT], $move->eligible);
        self::assertSame(['p-owned' => 'col-1', 'p-lent' => Collection::SYSTEM_ID], $move->sources);
        self::assertSame('not_in_any_collection', $move->reasonFor(self::FRESH));

        // No page collection: the row asks, offering only the puzzle's own collections; the player's pick wins
        $asks = $eligibility->check(MultiscanAction::MoveToCollection, [self::OWNED], $this->statuses(), 'col-2');
        self::assertSame('pick_source', $asks->reasonFor(self::OWNED));
        self::assertSame([Collection::SYSTEM_ID, 'col-1'], $asks->sourceOptions[self::OWNED]);

        $picked = $eligibility->check(MultiscanAction::MoveToCollection, [self::OWNED], $this->statuses(), 'col-2', 'col-1', [self::OWNED => Collection::SYSTEM_ID]);
        self::assertSame([self::OWNED => Collection::SYSTEM_ID], $picked->sources, 'the pick beats the page collection');

        // Into a collection that already holds it: it only leaves the other one
        $intoFavourites = $eligibility->check(MultiscanAction::MoveToCollection, [self::OWNED, self::LENT], $this->statuses(), 'col-1');
        self::assertSame([self::OWNED => Collection::SYSTEM_ID, self::LENT => Collection::SYSTEM_ID], $intoFavourites->sources);

        // Held only by the target: already there
        $intoItself = $eligibility->check(MultiscanAction::MoveToCollection, [self::LENT], $this->statuses());
        self::assertSame('same_collection', $intoItself->reasonFor(self::LENT));
    }

    public function testRemoveAppliesOnlyToWhatIsInTheSourceCollection(): void
    {
        $eligibility = new MultiscanEligibility();

        $remove = $eligibility->check(MultiscanAction::RemoveFromCollection, [self::OWNED, self::LENT], $this->statuses(), null, 'col-1');
        self::assertSame([self::OWNED], $remove->eligible);

        $noSource = $eligibility->check(MultiscanAction::RemoveFromCollection, [self::OWNED], $this->statuses());
        self::assertSame([], $noSource->eligible);
    }

    public function testAlreadyDoneSkipsAreQuietTheOthersBlock(): void
    {
        $eligibility = new MultiscanEligibility();

        $add = $eligibility->check(MultiscanAction::AddToLibrary, [self::OWNED, self::FRESH], $this->statuses());
        self::assertSame([self::OWNED => 'already_in_collection'], $add->alreadyDone());
        self::assertSame([], $add->blocked());

        $lend = $eligibility->check(MultiscanAction::Lend, [self::LENT, self::FRESH], $this->statuses());
        self::assertSame([], $lend->alreadyDone());
        self::assertSame([self::LENT => 'already_lent'], $lend->blocked());

        $move = $eligibility->check(MultiscanAction::MoveToCollection, [self::LENT, self::FRESH], $this->statuses());
        self::assertSame([self::LENT => 'same_collection'], $move->alreadyDone());
        self::assertSame([self::FRESH => 'not_in_any_collection'], $move->blocked());
    }

    public function testWishlistSkipsOwnedAndAlreadyWished(): void
    {
        $report = (new MultiscanEligibility())->check(MultiscanAction::AddToWishlist, [self::OWNED, self::WISHED, self::FRESH, self::BORROWED], $this->statuses());

        self::assertSame([self::FRESH, self::BORROWED], $report->eligible);
        self::assertSame('already_in_library', $report->reasonFor(self::OWNED));
        self::assertSame('already_on_wishlist', $report->reasonFor(self::WISHED));
    }

    public function testLendSkipsEveryOpenLendEvenWithoutAHolderName(): void
    {
        $report = (new MultiscanEligibility())->check(MultiscanAction::Lend, [self::LENT, self::UNNAMED_HOLDER, self::FRESH], $this->statuses());

        self::assertSame([self::FRESH], $report->eligible);
        self::assertSame('already_lent', $report->reasonFor(self::LENT));
        self::assertSame('already_lent', $report->reasonFor(self::UNNAMED_HOLDER));
        self::assertSame('Anna', $report->counterpartyNames[self::LENT]);
        self::assertArrayNotHasKey(self::UNNAMED_HOLDER, $report->counterpartyNames);
    }

    public function testBorrowSkipsWhatIsAlreadyBorrowed(): void
    {
        $report = (new MultiscanEligibility())->check(MultiscanAction::Borrow, [self::BORROWED, self::FRESH], $this->statuses());

        self::assertSame([self::FRESH], $report->eligible);
        self::assertSame('already_borrowed', $report->reasonFor(self::BORROWED));
        self::assertSame('Petr', $report->counterpartyNames[self::BORROWED]);
    }

    public function testReturnCoversOwnedAndHeldLendsAndMapsToLentPuzzleIds(): void
    {
        $report = (new MultiscanEligibility())->check(MultiscanAction::Return, [self::LENT, self::BORROWED, self::FRESH, self::UNNAMED_HOLDER], $this->statuses());

        self::assertSame([self::LENT, self::BORROWED, self::UNNAMED_HOLDER], $report->eligible);
        self::assertSame(['lent-1', 'lent-3', 'lent-2'], array_values($report->lentPuzzleIds));
        self::assertSame('not_lent', $report->reasonFor(self::FRESH));
    }
}
