<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\ChangePuzzleBoxPicture;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxPictures;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Changes nothing but the picture, so it needs no lock of the boxes: an edit at the same time writes other columns.
 */
#[AsMessageHandler]
readonly final class ChangePuzzleBoxPictureHandler
{
    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private PlayerRepository $playerRepository,
        private PuzzleBoxPictures $pictures,
        private PuzzleBoxDecisionLog $decisionLog,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     * @throws PuzzleChangeRequestNotFound
     * @throws InvalidPuzzleBox
     * @throws PuzzleIsStillSecret
     * @throws ModerationItemWithTheTeam
     */
    public function __invoke(ChangePuzzleBoxPicture $message): void
    {
        $box = $this->puzzleBoxRepository->get($message->boxId);
        $moderator = $this->playerRepository->get($message->moderatorId);
        $items = $this->puzzleBoxRepository->itemsOf($box);

        $source = match (true) {
            $message->photo !== null => null,
            $message->pictureOfPuzzleId !== null => $this->pictureIn($items, $message->pictureOfPuzzleId),
            $message->proposedInChangeRequestId !== null => $this->proposedPicture($items, $message->proposedInChangeRequestId, $moderator),
            default => null,
        };

        if ($message->photo === null && $source === null && $box->image === null) {
            return;
        }

        // Taking the picture away is always fine
        if ($message->photo !== null || $source !== null) {
            $this->assertNothingIsHidden($items);
        }

        $before = PuzzleBoxDecisionLog::snapshot($box, $items);

        // --- validated, now apply ---

        $box->changePicture(match (true) {
            $message->photo !== null => $this->pictures->storeUploaded($message->photo),
            $source !== null => $this->pictures->copyOf($source),
            default => null,
        });

        $this->decisionLog->record(
            PuzzleModerationAction::BoxEdited,
            $moderator,
            PuzzleBoxDecisionLog::idsOf(array_map(static fn (PuzzleBoxItem $item) => $item->puzzle, $items)),
            [...PuzzleBoxDecisionLog::snapshot($box, $items), 'before' => $before],
        );
    }

    /**
     * @param list<PuzzleBoxItem> $items
     *
     * @throws PuzzleIsStillSecret
     */
    private function assertNothingIsHidden(array $items): void
    {
        $now = $this->clock->now();

        foreach ($items as $item) {
            if ($item->puzzle->isImageHiddenAt($now) || ($item->puzzle->hideUntil !== null && $item->puzzle->hideUntil > $now)) {
                throw new PuzzleIsStillSecret($item->puzzle->id->toString());
            }
        }
    }

    /**
     * @param list<PuzzleBoxItem> $items
     *
     * @throws InvalidPuzzleBox
     */
    private function pictureIn(array $items, string $puzzleId): string
    {
        foreach ($items as $item) {
            if ($item->puzzle->id->toString() === strtolower($puzzleId) && $item->puzzle->image !== null) {
                return $item->puzzle->image;
            }
        }

        throw new InvalidPuzzleBox('That picture is not one of a puzzle in this box.');
    }

    /**
     * @param list<PuzzleBoxItem> $items
     *
     * @throws PuzzleChangeRequestNotFound
     * @throws InvalidPuzzleBox
     * @throws ModerationItemWithTheTeam
     */
    private function proposedPicture(array $items, string $changeRequestId, Player $moderator): string
    {
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::ChangeRequest, $changeRequestId, $moderator);
        $changeRequest = $this->puzzleChangeRequestRepository->get($changeRequestId);
        $puzzleId = $changeRequest->puzzle->id->toString();

        // A decided one has no photo of its own any more: approved it went to the puzzle, rejected it is gone
        if (
            $changeRequest->status !== PuzzleReportStatus::Pending
            || $changeRequest->proposedImage === null
            || array_any($items, static fn (PuzzleBoxItem $item): bool => $item->puzzle->id->toString() === $puzzleId) === false
        ) {
            throw new InvalidPuzzleBox('That photo is not there any more - look again.');
        }

        return $changeRequest->proposedImage;
    }
}
