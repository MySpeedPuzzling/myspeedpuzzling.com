<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Message\BorrowPuzzlesFromPlayer;
use SpeedPuzzling\Web\Message\LendPuzzlesToPlayer;
use SpeedPuzzling\Web\Query\GetLentPuzzleIds;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\BoxLoan;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Value\LendBorrowParticipant;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Just this puzzle / The whole box" when a puzzle is lent or borrowed (docs/features/multi-box/README.md "As built: part 9"). A loan
 * is always of one puzzle: the box's puzzles go together, those that cannot are left out and named.
 */
readonly final class WholeBoxLending
{
    // The windows' context when they are opened from the page of a box
    public const string FROM_BOX = 'box';

    public function __construct(
        private WholeBox $wholeBox,
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private GetLentPuzzleIds $getLentPuzzleIds,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The boxes this puzzle can be lent or borrowed with. None = nothing to ask: it comes in no box, or no other puzzle of it
     * could go. From the box's own page no puzzle was picked, and a box nothing of can go is there to be told.
     *
     * @param MultiscanAction::Lend|MultiscanAction::Borrow $action
     * @return list<BoxLoan>
     */
    public function offered(MultiscanAction $action, string $playerId, string $puzzleId, string $context): array
    {
        $boxes = $this->wholeBox->offeredWith($puzzleId);

        if ($boxes === []) {
            return [];
        }

        $statuses = $this->getUserPuzzleStatuses->byPlayerId($playerId);
        $fromBox = $context === self::FROM_BOX;
        $loans = array_map(static fn (PuzzleBoxView $box): BoxLoan => match ($action) {
            MultiscanAction::Lend => self::lendable($box, $statuses, $fromBox ? null : $puzzleId),
            MultiscanAction::Borrow => self::borrowable($box, $statuses),
        }, $boxes);

        return $fromBox ? $loans : array_values(array_filter(
            $loans,
            static fn (BoxLoan $loan): bool => array_diff($loan->puzzleIds, [$puzzleId]) !== [],
        ));
    }

    /**
     * Only what is theirs and at home goes: the menus offer no other puzzle for lending either.
     *
     * @param null|string $pickedId The puzzle the window was opened for: it may be lent wherever its window opens
     */
    public static function lendable(PuzzleBoxView $box, UserPuzzleStatuses $statuses, null|string $pickedId = null): BoxLoan
    {
        return self::sorted($box, static fn (string $puzzleId): null|string => match (true) {
            isset($statuses->lentPuzzleIds[$puzzleId]) => BoxLoan::LENT,
            isset($statuses->borrowedPuzzleIds[$puzzleId]) => BoxLoan::BORROWED,
            $puzzleId !== $pickedId && in_array($puzzleId, $statuses->collection, true) === false => BoxLoan::NOT_OWNED,
            default => null,
        });
    }

    /**
     * @param null|string $chosenId The box's id
     * @param list<BoxLoan> $loans
     */
    public static function chosen(array $loans, null|string $chosenId): null|BoxLoan
    {
        foreach ($loans as $loan) {
            if ($loan->box->boxId === $chosenId) {
                return $loan;
            }
        }

        return null;
    }

    /**
     * @return null|string What happened, for the player. Null = nothing: a puzzle was lent out while the form was open
     */
    public function lend(string $ownerId, BoxLoan $loan, LendBorrowParticipant $borrower, null|string $notes): null|string
    {
        return $this->dispatched(new LendPuzzlesToPlayer(
            ownerPlayerId: $ownerId,
            puzzleIds: $loan->puzzleIds,
            borrowerPlayerId: $borrower->playerId,
            borrowerName: $borrower->playerName,
            notes: $notes,
        )) ? $this->done('collection_selection.done.lent', $loan, $borrower) : null;
    }

    /**
     * @return null|string What happened, for the player. Null = nothing: the owner has lent all of them already, or something changed while the form was open
     */
    public function borrow(string $borrowerId, BoxLoan $loan, LendBorrowParticipant $owner, null|string $notes): null|string
    {
        if ($owner->playerId !== null) {
            // Known only now that the owner is named. One puzzle goes on from whoever has it and nobody is told; a box takes
            // nothing from anybody, so it has to name what it left - never why. What the owner does not have, a private profile
            // and a block are not looked at, like for one puzzle
            $lentElsewhere = $this->getLentPuzzleIds->byOwnerId($owner->playerId);
            $puzzleIds = $leftOut = [];

            foreach ($loan->box->puzzles as $puzzle) {
                if (in_array($puzzle->puzzleId, $loan->puzzleIds, true)) {
                    isset($lentElsewhere[$puzzle->puzzleId]) ? $leftOut[] = $puzzle->puzzleName : $puzzleIds[] = $puzzle->puzzleId;
                }
            }

            if ($leftOut !== []) {
                $loan = new BoxLoan($loan->box, $puzzleIds, [...$loan->leftOut, BoxLoan::UNAVAILABLE => $leftOut]);
            }
        }

        if ($loan->isPossible() === false) {
            return null;
        }

        return $this->dispatched(new BorrowPuzzlesFromPlayer(
            borrowerPlayerId: $borrowerId,
            puzzleIds: $loan->puzzleIds,
            ownerPlayerId: $owner->playerId,
            ownerName: $owner->playerName,
            notes: $notes,
        )) ? $this->done('lend_borrow.box.borrowed', $loan, $owner) : null;
    }

    private function dispatched(LendPuzzlesToPlayer|BorrowPuzzlesFromPlayer $message): bool
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (HandlerFailedException $exception) {
            if ($exception->getWrappedExceptions(MultiscanBatchRejected::class) === []) {
                throw $exception;
            }

            return false;
        } finally {
            $this->getUserPuzzleStatuses->reset();
        }

        return true;
    }

    private static function borrowable(PuzzleBoxView $box, UserPuzzleStatuses $statuses): BoxLoan
    {
        return self::sorted($box, static fn (string $puzzleId): null|string => match (true) {
            isset($statuses->borrowedPuzzleIds[$puzzleId]) => BoxLoan::BORROWED,
            isset($statuses->lentPuzzleIds[$puzzleId]) => BoxLoan::LENT,
            default => null,
        });
    }

    /**
     * @param \Closure(string): (null|BoxLoan::*) $reasonOf
     */
    private static function sorted(PuzzleBoxView $box, \Closure $reasonOf): BoxLoan
    {
        $puzzleIds = [];
        $leftOut = [];

        foreach ($box->puzzles as $puzzle) {
            $reason = $reasonOf($puzzle->puzzleId);

            if ($reason === null) {
                $puzzleIds[] = $puzzle->puzzleId;
            } else {
                $leftOut[$reason][] = $puzzle->puzzleName;
            }
        }

        return new BoxLoan($box, $puzzleIds, $leftOut);
    }

    private function done(string $key, BoxLoan $loan, LendBorrowParticipant $person): string
    {
        $sentences = [$this->translator->trans($key, ['%count%' => count($loan->puzzleIds), '%name%' => $person->displayName ?? $person->playerName ?? ''])];

        foreach ($loan->namesLeftOut() as $reason => $names) {
            $sentences[] = $this->translator->trans('lend_borrow.box.without_' . $reason, ['%puzzles%' => $names]);
        }

        return implode(' ', $sentences);
    }
}
