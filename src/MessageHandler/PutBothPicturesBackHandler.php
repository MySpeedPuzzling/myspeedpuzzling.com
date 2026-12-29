<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\PutBothPicturesBack;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzlePictureRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\OutdatedPuzzleRequests;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzlePictures\EarlierPuzzlePictures;
use SpeedPuzzling\Web\Services\PuzzleRecordUpdater;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\PuzzleImageChoice;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Both pictures as they were before one line of the history, in one save and one new line - RestorePuzzleImageHandler for
 * the pair. Each comes back as a copy under a new name; the files of the line stay, so the undo can be undone the same way.
 * Refused, with nothing changed, once either picture is another one than the line left: that would throw away what
 * somebody did since.
 */
#[AsMessageHandler]
readonly final class PutBothPicturesBackHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzlePictureRepository $puzzlePictureRepository,
        private EarlierPuzzlePictures $earlierPuzzlePictures,
        private PuzzleRecordUpdater $puzzleRecordUpdater,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private OutdatedPuzzleRequests $outdatedPuzzleRequests,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     * @throws PuzzleImageNotRestorable
     * @throws PuzzleIsStillSecret
     */
    public function __invoke(PutBothPicturesBack $message): void
    {
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($puzzle->isImageHiddenAt($this->clock->now())) {
            throw PuzzleImageNotRestorable::pictureHidden();
        }

        $earlier = $this->earlierPuzzlePictures->both(
            $puzzle->id->toString(),
            $message->decisionId,
            mainNow: $puzzle->image,
            boxNow: $this->puzzlePictureRepository->findBox($puzzle)?->path,
        );

        $change = $this->puzzleRecordUpdater->update(
            $puzzle,
            PuzzleRecordValues::ofPuzzle(
                $puzzle,
                PuzzleImageChoice::Restored,
                $earlier->main->stored,
                $earlier->box !== null ? BoxPictureChange::copyOf($earlier->box->stored) : BoxPictureChange::remove(),
            ),
            allowSecret: $moderator->isAdmin,
            boxPictureAddedBy: $earlier->box !== null ? $this->earlierPuzzlePictures->uploader($earlier->box, $moderator) : null,
        );

        // A pending proposal of the puzzle may ask for nothing more than this
        $this->outdatedPuzzleRequests->afterRecordChange($puzzle);

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::PuzzleEdited,
            decidedBy: $moderator,
            puzzleId: $puzzle->id,
            puzzleName: $puzzle->name,
            details: [
                'image' => PuzzleImageChoice::Restored->value,
                // The history line it undoes, and the stored objects the pictures were copied from
                'restoredFromDecisionId' => $earlier->main->decisionId,
                'restoredFrom' => $earlier->main->stored->path,
                'boxPictureFrom' => $earlier->box?->stored->path,
            ] + $change,
        );

        // Karma (docs/features/karma.md): a direct edit of the moderator
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($moderator));
    }
}
