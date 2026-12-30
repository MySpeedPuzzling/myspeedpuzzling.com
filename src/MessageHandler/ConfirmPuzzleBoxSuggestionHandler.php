<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleBoxSuggestionVoice;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionNotFound;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Message\CreatePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSuggestionRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\PuzzleBoxes\MergeRequestAnsweredByBox;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxSuggestions;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The box itself goes through CreatePuzzleBox / EditPuzzleBox - under the same lock, in this transaction. Two or more
 * puzzles left out are a card of their own: a barcode may cover two boxes.
 */
#[AsMessageHandler]
readonly final class ConfirmPuzzleBoxSuggestionHandler
{
    public function __construct(
        private PuzzleBoxSuggestionRepository $repository,
        private PlayerRepository $playerRepository,
        private PuzzleBoxSuggestions $suggestions,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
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
    public function __invoke(ConfirmPuzzleBoxSuggestion $message): bool
    {
        $suggestion = $this->repository->get($message->suggestionId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($suggestion->isPending() === false) {
            throw new PuzzleBoxSuggestionAlreadyDecided();
        }

        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleBox, $message->suggestionId, $moderator);
        $puzzleIds = $this->suggestions->currentPuzzleIds($suggestion);
        $inBox = array_map(static fn (PuzzleBoxPlace $place): string => strtolower($place->puzzleId), $message->places);
        $leftOut = array_values(array_diff($puzzleIds, $inBox));

        // Another puzzle on the card, or a box its puzzles are in by now, that the moderator never saw
        if (array_diff($puzzleIds, $message->shownPuzzleIds) !== [] || $this->getPuzzleBoxAnswers->boxWithMostOf($puzzleIds) !== $message->existingBoxId) {
            throw new PuzzleBoxChangedMeanwhile();
        }

        if (array_intersect($puzzleIds, $inBox) === []) {
            throw new InvalidPuzzleBox('None of the puzzles of this card is in the box.');
        }

        if ($message->existingBoxId === null) {
            $this->suggestions->assertNotWithTheTeam($inBox, $inBox, $moderator);
            $this->messageBus->dispatch(new CreatePuzzleBox(
                boxId: $message->newBoxId,
                moderatorId: $message->moderatorId,
                name: $message->name,
                places: $message->places,
                puzzlesCount: $message->puzzlesCount,
                alternativeNames: $message->alternativeNames ?? new PuzzleNames(),
                nameLanguage: $message->nameLanguage,
            ));
        } else {
            $box = $this->puzzleBoxRepository->get($message->existingBoxId);
            $this->messageBus->dispatch(new EditPuzzleBox(
                boxId: $message->existingBoxId,
                moderatorId: $message->moderatorId,
                name: $message->name,
                places: $message->places,
                puzzlesCount: $message->puzzlesCount ?? max($box->puzzlesCount, PuzzleBoxPlace::countInside($message->places)),
                eans: EanList::fromStored($box->ean)->codes(),
                shownPuzzleIds: $message->shownPuzzleIds,
                alternativeNames: $message->alternativeNames,
                nameLanguage: $message->nameLanguage,
            ));
        }

        // Only now: a refused box leaves the card as it was
        $suggestion->decide(PuzzleBoxSuggestionStatus::OneBox, $this->clock->now(), $moderator->id);
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($moderator, ...array_map(
            static fn (PuzzleBoxSuggestionVoice $voice): null|Player => $voice->player,
            $this->repository->voicesOf($suggestion),
        )));

        if (count($leftOut) >= 2 && $this->getPuzzleBoxAnswers->boxOfAll($leftOut) === null && $this->getPuzzleBoxAnswers->areSeparate($leftOut) === false) {
            $this->suggestions->suggest($leftOut, PuzzleBoxSuggestionSource::LeftOut, $moderator);
        }

        $closedRequest = $this->mergeRequestAnsweredByBox->close(
            $message->mergeRequestId,
            $inBox,
            $moderator,
            sprintf('These are different puzzles that come in one box, "%s". They are linked now - thank you for noticing!', $message->name),
        );
        $this->suggestions->tellWhoSuggested($suggestion, NotificationType::PuzzleBoxSuggestionConfirmed, by: $moderator, toldAlready: $closedRequest?->reporter);

        return $closedRequest !== null;
    }
}
