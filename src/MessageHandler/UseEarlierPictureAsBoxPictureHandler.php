<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Message\UseEarlierPictureAsBoxPicture;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzlePictureRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\OutdatedPuzzleRequests;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzlePictures\EarlierPuzzlePictures;
use SpeedPuzzling\Web\Services\PuzzleRecordUpdater;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A moderator's direct edit like any other (PuzzleRecordUpdater, `puzzle_edited` in the decision log), with every other
 * value as the puzzle has it now. The picture is copied under a new name; the one it is copied from stays.
 */
#[AsMessageHandler]
readonly final class UseEarlierPictureAsBoxPictureHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzlePictureRepository $puzzlePictureRepository,
        private EarlierPuzzlePictures $earlierPuzzlePictures,
        private PuzzleRecordUpdater $puzzleRecordUpdater,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private OutdatedPuzzleRequests $outdatedPuzzleRequests,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     * @throws PuzzleImageNotRestorable
     * @throws PuzzleIsStillSecret
     */
    public function __invoke(UseEarlierPictureAsBoxPicture $message): void
    {
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($puzzle->isImageHiddenAt($this->clock->now())) {
            throw PuzzleImageNotRestorable::pictureHidden();
        }

        $earlier = $this->earlierPuzzlePictures->get(
            $puzzle->id->toString(),
            $message->decisionId,
            boxPicture: $message->wasBoxPicture,
            current: $message->wasBoxPicture ? $this->puzzlePictureRepository->findBox($puzzle)?->path : $puzzle->image,
        );

        $values = PuzzleRecordValues::ofPuzzle($puzzle, boxPicture: BoxPictureChange::copyOf($earlier->stored))
            ->withBoxPhotoAsOnlyPicture($puzzle);

        $change = $this->puzzleRecordUpdater->update($puzzle, $values, allowSecret: $moderator->isAdmin, boxPictureAddedBy: $this->earlierPuzzlePictures->uploader($earlier, $moderator));

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::PuzzleEdited,
            decidedBy: $moderator,
            puzzleId: $puzzle->id,
            puzzleName: $puzzle->name,
            details: [
                'image' => $values->image->value,
                // The history line it came from, and the stored object it was copied from
                'boxPictureFromDecisionId' => $earlier->decisionId,
                'boxPictureFrom' => $earlier->stored->path,
            ] + $change,
        );

        // Somebody may have called the picture it replaced wrong
        $this->outdatedPuzzleRequests->afterRecordChange($puzzle);

        // Karma (docs/features/karma.md): a direct edit of the moderator
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($moderator));
    }
}
