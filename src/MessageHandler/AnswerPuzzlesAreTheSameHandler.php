<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionNotFound;
use SpeedPuzzling\Web\Message\AnswerPuzzlesAreTheSame;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSuggestionRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxSuggestions;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * With nothing but those puzzles on the card it is answered; with more, it waits for the merge and then shows one less.
 */
#[AsMessageHandler]
readonly final class AnswerPuzzlesAreTheSameHandler
{
    public function __construct(
        private PuzzleBoxSuggestionRepository $repository,
        private PlayerRepository $playerRepository,
        private PuzzleBoxSuggestions $suggestions,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private PuzzleMergeRequestRepository $mergeRequestRepository,
    ) {
    }

    /**
     * @throws PuzzleBoxSuggestionNotFound
     * @throws PuzzleBoxSuggestionAlreadyDecided
     * @throws ModerationItemWithTheTeam
     * @throws InvalidPuzzleBox
     */
    public function __invoke(AnswerPuzzlesAreTheSame $message): string
    {
        $suggestion = $this->repository->get($message->suggestionId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($suggestion->isPending() === false) {
            throw new PuzzleBoxSuggestionAlreadyDecided();
        }

        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleBox, $message->suggestionId, $moderator);
        $puzzleIds = $this->suggestions->currentPuzzleIds($suggestion);
        $same = array_values(array_unique(array_map(strtolower(...), $message->puzzleIds)));

        if (count($same) < 2 || array_diff($same, $puzzleIds) !== []) {
            throw new InvalidPuzzleBox('Pick the two or more pictures that are the same puzzle.');
        }

        $isAnswered = count($same) === count($puzzleIds);

        if ($isAnswered) {
            $suggestion->decide(PuzzleBoxSuggestionStatus::SamePuzzle, $this->clock->now(), $moderator->id);
        }

        // Reported by somebody already (or tapped twice) - that request is the one to review
        foreach ($this->mergeRequestRepository->findPendingNamingAny($same) as $waiting) {
            if (array_diff($same, array_map(strtolower(...), $waiting->reportedDuplicatePuzzleIds)) === []) {
                if ($isAnswered) {
                    // Whoever reported it hears of the merge
                    $this->suggestions->tellWhoSuggested($suggestion, NotificationType::PuzzleBoxSuggestionSamePuzzle, by: $moderator, toldAlready: $waiting->reporter);
                }

                return $waiting->id->toString();
            }
        }

        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $message->mergeRequestId,
            sourcePuzzleId: $same[0],
            reporterId: $message->moderatorId,
            duplicatePuzzleIds: array_slice($same, 1),
        ));

        if ($isAnswered) {
            $this->suggestions->tellWhoSuggested($suggestion, NotificationType::PuzzleBoxSuggestionSamePuzzle, by: $moderator);
        }

        return $message->mergeRequestId;
    }
}
