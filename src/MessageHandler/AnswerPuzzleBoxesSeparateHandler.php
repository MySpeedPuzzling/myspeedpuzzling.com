<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionNotFound;
use SpeedPuzzling\Web\Message\AnswerPuzzleBoxesSeparate;
use SpeedPuzzling\Web\Message\ConfirmSeparatePuzzleBoxes;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSuggestionRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\PuzzleBoxes\MergeRequestAnsweredByBox;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxSuggestions;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class AnswerPuzzleBoxesSeparateHandler
{
    public function __construct(
        private PuzzleBoxSuggestionRepository $repository,
        private PlayerRepository $playerRepository,
        private PuzzleBoxSuggestions $suggestions,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private MergeRequestAnsweredByBox $mergeRequestAnsweredByBox,
    ) {
    }

    /**
     * @throws PuzzleBoxSuggestionNotFound
     * @throws PuzzleBoxSuggestionAlreadyDecided
     * @throws ModerationItemWithTheTeam
     * @throws PuzzleBoxChangedMeanwhile
     * @throws InvalidPuzzleBox
     */
    public function __invoke(AnswerPuzzleBoxesSeparate $message): bool
    {
        $suggestion = $this->repository->get($message->suggestionId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($suggestion->isPending() === false) {
            throw new PuzzleBoxSuggestionAlreadyDecided();
        }

        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleBox, $message->suggestionId, $moderator);
        $puzzleIds = $this->suggestions->currentPuzzleIds($suggestion);

        if (array_diff($puzzleIds, $message->shownPuzzleIds) !== []) {
            throw new PuzzleBoxChangedMeanwhile();
        }

        $this->messageBus->dispatch(new ConfirmSeparatePuzzleBoxes(
            separationId: $message->separationId,
            moderatorId: $message->moderatorId,
            puzzleIds: $puzzleIds,
        ));

        // Only now: a refused answer leaves the card as it was
        $suggestion->decide(PuzzleBoxSuggestionStatus::SeparateBoxes, $this->clock->now(), $moderator->id);

        $closedRequest = $this->mergeRequestAnsweredByBox->close(
            $message->mergeRequestId,
            $puzzleIds,
            $moderator,
            'These are different puzzles, each in a box of its own - the brand printed the same barcode on them.',
        );
        $this->suggestions->tellWhoSuggested($suggestion, NotificationType::PuzzleBoxSuggestionSeparate, by: $moderator, toldAlready: $closedRequest?->reporter);

        return $closedRequest !== null;
    }
}
