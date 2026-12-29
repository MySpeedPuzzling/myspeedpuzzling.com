<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Message\RestorePuzzleImage;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\OutdatedPuzzleRequests;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzlePictures\EarlierPuzzlePictures;
use SpeedPuzzling\Web\Services\PuzzleRecordUpdater;
use SpeedPuzzling\Web\Value\PuzzleImageChoice;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Restore this picture" (docs/features/puzzle-approvals.md "Restoring a picture"): the picture an image change of the
 * puzzle's history replaced comes back as a moderator's direct edit - saved by PuzzleRecordUpdater (every other field
 * as the puzzle has it now) and logged as `puzzle_edited` with `details.restoredFromDecisionId`, which the history
 * shows as "Picture restored".
 *
 * What is restored is what the history shows for that line (EarlierPuzzlePictures - PuzzleHistoryEntry::$previousImage),
 * copied from its originals archive copy when the approval kept one, else from the old object itself, under a NEW name
 * (PuzzleImageStorage::useCopyOf()): the image caches key on the name, and the new fingerprint runs the analyses again.
 * The object it is copied from stays. Refused (PuzzleImageNotRestorable), with nothing changed, when neither exists any
 * more or the puzzle's picture is hidden now.
 */
#[AsMessageHandler]
readonly final class RestorePuzzleImageHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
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
     * @throws InvalidPuzzleValues
     */
    public function __invoke(RestorePuzzleImage $message): void
    {
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        // A hidden picture's file name must not be guessable - PuzzleImageStorage would build one from the public record
        if ($puzzle->isImageHiddenAt($this->clock->now())) {
            throw PuzzleImageNotRestorable::pictureHidden();
        }

        $earlier = $this->earlierPuzzlePictures->get($puzzle->id->toString(), $message->decisionId, boxPicture: false, current: $puzzle->image);

        // Validates every value before it changes anything; only an admin corrects a secret competition puzzle
        $change = $this->puzzleRecordUpdater->update(
            $puzzle,
            PuzzleRecordValues::ofPuzzle($puzzle, PuzzleImageChoice::Restored, $earlier->stored),
            allowSecret: $moderator->isAdmin,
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
                // The history line it went back from, and the stored object the new picture was copied from
                'restoredFromDecisionId' => $earlier->decisionId,
                'restoredFrom' => $earlier->stored->path,
            ] + $change,
        );

        // Karma (docs/features/karma.md): a direct edit of the moderator
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($moderator));
    }
}
