<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ConfirmPuzzlePicture;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzlePictureCheck;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Picture is fine" (docs/features/puzzles-needing-improvement.md "Picture is fine"): the puzzle remembers which
 * picture a moderator confirmed and for which of the two marks (Puzzle::confirmPictureShowsPuzzle(),
 * confirmPictureResolution()) and the decision log names who did, with the picture - the puzzle's history shows it. Confirming the same picture again changes and logs nothing. A hidden picture
 * is never on the list, so it cannot be confirmed either.
 */
#[AsMessageHandler]
readonly final class ConfirmPuzzlePictureHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleNotFound unknown, or its picture is hidden now
     * @throws PlayerNotFound
     * @throws InvalidPuzzleValues the puzzle has no picture
     */
    public function __invoke(ConfirmPuzzlePicture $message): void
    {
        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        if ($puzzle->isImageHiddenAt($this->clock->now())) {
            throw new PuzzleNotFound();
        }

        $moderator = $this->playerRepository->get($message->moderatorId);
        $confirmedBefore = match ($message->check) {
            PuzzlePictureCheck::ShowsPuzzle => $puzzle->pictureConfirmedFingerprint,
            PuzzlePictureCheck::GoodResolution => $puzzle->pictureResolutionConfirmedFingerprint,
        };
        $alreadyConfirmed = $puzzle->image !== null
            && $confirmedBefore === PuzzleImageFingerprint::of($puzzle->image);

        match ($message->check) {
            PuzzlePictureCheck::ShowsPuzzle => $puzzle->confirmPictureShowsPuzzle(),
            PuzzlePictureCheck::GoodResolution => $puzzle->confirmPictureResolution(),
        };

        if ($alreadyConfirmed) {
            return;
        }

        $this->puzzleModerationDecisionRecorder->record(
            action: match ($message->check) {
                PuzzlePictureCheck::ShowsPuzzle => PuzzleModerationAction::PictureConfirmed,
                PuzzlePictureCheck::GoodResolution => PuzzleModerationAction::PictureResolutionConfirmed,
            },
            decidedBy: $moderator,
            puzzleId: $puzzle->id,
            puzzleName: $puzzle->name,
            details: ['image' => $puzzle->image],
        );
    }
}
