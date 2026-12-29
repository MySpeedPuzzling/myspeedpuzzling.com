<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * "One box, different puzzles" - as the moderator left the card: a new box, or puzzles added to one that exists. The
 * handler returns whether it closed the merge request.
 */
readonly final class ConfirmPuzzleBoxSuggestion implements SerializedByLock
{
    /**
     * @param list<PuzzleBoxPlace> $places In the order of the box, without what was left out
     * @param UuidInterface $newBoxId Not used when an existing box is given
     * @param list<string> $shownPuzzleIds What the moderator had in front of them, ticked or not
     * @param null|string $mergeRequestId The report that these puzzles are one - closed when all of its puzzles are in the box
     * @param null|PuzzleNames $alternativeNames Null = not asked: those of an existing box stay, with the language of its name
     */
    public function __construct(
        public string $suggestionId,
        public string $moderatorId,
        public string $name,
        public array $places,
        public null|int $puzzlesCount,
        public UuidInterface $newBoxId,
        public array $shownPuzzleIds,
        public null|string $existingBoxId = null,
        public null|string $mergeRequestId = null,
        public null|PuzzleNames $alternativeNames = null,
        public null|string $nameLanguage = null,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
