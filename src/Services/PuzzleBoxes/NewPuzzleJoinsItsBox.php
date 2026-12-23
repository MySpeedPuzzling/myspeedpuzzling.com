<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\ConfirmPuzzleBoxSuggestion;
use SpeedPuzzling\Web\Query\GetPuzzleBoxForEditing;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Results\BoxOfNewPuzzle;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A new puzzle a player said comes in a box we know: approved and added to the box in one go, so the moderator does not
 * answer the same thing twice (docs/features/multi-box/README.md "Moderators").
 */
readonly final class NewPuzzleJoinsItsBox
{
    public function __construct(
        private GetPuzzleBoxSuggestions $getPuzzleBoxSuggestions,
        private GetPuzzleBoxForEditing $getPuzzleBoxForEditing,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function of(string $puzzleId): null|BoxOfNewPuzzle
    {
        $puzzleId = strtolower($puzzleId);

        foreach ($this->getPuzzleBoxSuggestions->pendingWith($puzzleId) as $card) {
            try {
                $draft = $this->getPuzzleBoxForEditing->draft($card->puzzleIds);

                if ($draft->boxId === null) {
                    continue;
                }

                $inBox = array_map(static fn (PuzzleBoxPlace $place): string => strtolower($place->puzzleId), $this->getPuzzleBoxForEditing->box($draft->boxId)->places);
            } catch (PuzzleIsStillSecret) {
                continue;
            }

            // Another new puzzle on the card is a decision of its own - the card stays for it
            if (array_values(array_diff($card->puzzleIds, $inBox)) === [$puzzleId]) {
                return new BoxOfNewPuzzle($card->id, $draft, array_map(static fn (PuzzleBoxPlace $place): string => strtolower($place->puzzleId), $draft->places));
            }
        }

        return null;
    }

    /**
     * After the approval, which may have changed the name the label is read from.
     *
     * @return null|string The box it is in now, null = the card still waits
     */
    public function join(string $puzzleId, string $suggestionId, string $moderatorId): null|string
    {
        $found = $this->of($puzzleId);

        if ($found === null || $found->suggestionId !== $suggestionId) {
            return null;
        }

        try {
            $this->messageBus->dispatch(new ConfirmPuzzleBoxSuggestion(
                suggestionId: $found->suggestionId,
                moderatorId: $moderatorId,
                name: $found->box->name,
                places: $found->box->places,
                puzzlesCount: $found->box->puzzlesCount,
                newBoxId: Uuid::uuid7(),
                shownPuzzleIds: $found->shownPuzzleIds,
                existingBoxId: $found->box->boxId,
            ));
        } catch (HttpExceptionInterface) {
            return null;
        }

        return $found->box->name;
    }
}
