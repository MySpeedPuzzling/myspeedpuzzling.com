<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\DeclinePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DeclinePuzzleBoxChangeRequestHandler
{
    public function __construct(
        private PuzzleBoxChangeRequests $changeRequests,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PlayerRepository $playerRepository,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private PuzzleBoxDecisionLog $decisionLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleBoxChangeRequestNotFound
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     * @throws PuzzleIsStillSecret
     * @throws ModerationItemWithTheTeam
     */
    public function __invoke(DeclinePuzzleBoxChangeRequest $message): void
    {
        $changeRequest = $this->changeRequests->lockedForDecision($message->changeRequestId);
        $box = $this->puzzleBoxRepository->get($changeRequest->puzzleBoxId->toString());
        $moderator = $this->playerRepository->get($message->moderatorId);
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleBoxChange, $message->changeRequestId, $moderator);
        $this->changeRequests->assertNothingSecret($changeRequest, $box);

        $changeRequest->decline($moderator, $this->clock->now(), $message->reason);
        $this->changeRequests->tellWhoSuggested($changeRequest, NotificationType::PuzzleBoxChangeDeclined, $moderator);

        // The box stays as it is, so only what the answer was about
        $this->decisionLog->record(
            PuzzleModerationAction::BoxChangeDeclined,
            $moderator,
            $this->changeRequests->proposalsOf([$changeRequest])[0]->puzzleIds(),
            [
                'boxId' => $box->id->toString(),
                'name' => $box->name,
                'changeRequestId' => $changeRequest->id->toString(),
            ],
            $message->reason,
        );
    }
}
