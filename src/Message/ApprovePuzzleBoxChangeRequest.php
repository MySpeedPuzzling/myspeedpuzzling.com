<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * The whole box as the moderator saves it, with a suggested change or a part of it in it - otherwise what EditPuzzleBox is.
 */
readonly final class ApprovePuzzleBoxChangeRequest implements SerializedByLock
{
    /**
     * @param list<PuzzleBoxPlace> $places All of them, in the order of the box
     * @param list<null|string> $eans
     * @param list<string> $shownPuzzleIds What the moderator had in front of them, ticked or not
     * @param null|PuzzleNames $alternativeNames Null = they and the language of the main name stay as they are
     */
    public function __construct(
        public string $changeRequestId,
        public string $moderatorId,
        public string $name,
        public array $places,
        public int $puzzlesCount,
        public array $eans,
        public array $shownPuzzleIds,
        public null|PuzzleNames $alternativeNames = null,
        public null|string $nameLanguage = null,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
