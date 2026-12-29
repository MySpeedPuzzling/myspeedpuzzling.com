<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ApprovePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxChangeOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleBoxState;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The box itself goes through EditPuzzleBox - under the same lock, in this transaction - whose log row names the
 * suggestion: karma reads from it whose work it was (docs/features/karma.md "Boxes").
 */
#[AsMessageHandler]
readonly final class ApprovePuzzleBoxChangeRequestHandler
{
    public function __construct(
        private PuzzleBoxChangeRequests $changeRequests,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxContents $contents,
        private PlayerRepository $playerRepository,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleBoxChangeRequestNotFound
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     * @throws InvalidPuzzleBox Also when nothing of the suggestion would be in the box
     * @throws PuzzleBoxChangedMeanwhile
     * @throws ModerationItemWithTheTeam
     */
    public function __invoke(ApprovePuzzleBoxChangeRequest $message): void
    {
        $changeRequest = $this->changeRequests->lockedForDecision($message->changeRequestId);
        $box = $this->puzzleBoxRepository->get($changeRequest->puzzleBoxId->toString());
        $moderator = $this->playerRepository->get($message->moderatorId);
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleBoxChange, $message->changeRequestId, $moderator);
        $this->changeRequests->assertNothingSecret($changeRequest, $box);

        $content = $this->contents->check($message->name, $message->places, $message->puzzlesCount, $message->eans, $message->alternativeNames, $message->nameLanguage);
        $before = PuzzleBoxState::of($box, $this->puzzleBoxRepository->itemsOf($box));
        $proposal = $this->changeRequests->proposalsOf([$changeRequest])[0];
        // Done since, by something that does not close it (a puzzle inside was secret then): only the moderator's own edit
        $isDone = $proposal->leftFor($before)->isEmpty();
        $wentIn = $proposal->wentIn($before, $before->changedTo($content));

        // Before anything is changed: the player would read "approved" and find nothing of it
        if ($isDone === false && $wentIn->isNothing()) {
            throw new InvalidPuzzleBox('Nothing of the suggestion is in the box - put a part of it in, or decline it.');
        }

        $this->messageBus->dispatch(new EditPuzzleBox(
            boxId: $box->id->toString(),
            moderatorId: $message->moderatorId,
            name: $message->name,
            places: $message->places,
            puzzlesCount: $message->puzzlesCount,
            eans: $message->eans,
            shownPuzzleIds: $message->shownPuzzleIds,
            alternativeNames: $message->alternativeNames,
            nameLanguage: $message->nameLanguage,
            changeRequestId: $isDone ? null : $changeRequest->id->toString(),
        ));

        if ($isDone) {
            // The edit closed it when it changed anything
            if ($changeRequest->isPending()) {
                $this->changeRequests->close($changeRequest, PuzzleBoxChangeOutdatedReason::AlreadyApplied, $moderator);
            }

            return;
        }

        $changeRequest->approve($moderator, $this->clock->now(), $wentIn);
        $this->changeRequests->tellWhoSuggested($changeRequest, NotificationType::PuzzleBoxChangeApproved, $moderator);
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($changeRequest->reporter, $moderator));
    }
}
