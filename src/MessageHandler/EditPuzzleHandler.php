<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzleRecordUpdater;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Services\OutdatedPuzzleRequests;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A moderator's direct edit of a puzzle (docs/features/puzzle-approvals.md). Saved the same way as an
 * approved change request and recorded in the decision log with the puzzle before and after - an edit
 * that changes nothing records nothing.
 */
#[AsMessageHandler]
readonly final class EditPuzzleHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRecordUpdater $puzzleRecordUpdater,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private OutdatedPuzzleRequests $outdatedPuzzleRequests,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     * @throws ManufacturerNotFound
     * @throws InvalidPuzzleValues
     * @throws BoxPictureChangedMeanwhile
     */
    public function __invoke(EditPuzzle $message): void
    {
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $editor = $this->playerRepository->get($message->editorId);

        // A photo of the box may become the main picture - the log says what is saved
        $values = $message->values->withBoxPhotoAsOnlyPicture($puzzle);

        // Validates every value before it changes anything
        // Only an admin corrects a secret competition puzzle before its reveal
        $change = $this->puzzleRecordUpdater->update($puzzle, $values, allowSecret: $editor->isAdmin, artistsAddedBy: $editor, boxPictureAddedBy: $editor);

        if ($change['before'] === $change['after']) {
            return;
        }

        // The edit may have done what a pending change request proposes
        $this->outdatedPuzzleRequests->afterRecordChange($puzzle);

        $note = $message->note !== null ? trim($message->note) : '';

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::PuzzleEdited,
            decidedBy: $editor,
            puzzleId: $puzzle->id,
            puzzleName: $puzzle->name,
            note: $note !== '' ? $note : null,
            details: ['image' => $values->image->value] + $change,
        );

        // Karma (docs/features/karma.md): the editor - and the puzzle's adder, its EAN may have changed
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($editor, $puzzle->addedByUser));
    }
}
