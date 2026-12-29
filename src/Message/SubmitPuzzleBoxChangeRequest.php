<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * A player suggests to change a box. The handler returns what of it waits already (PuzzleBoxProposal) and was left out.
 */
readonly final class SubmitPuzzleBoxChangeRequest implements SerializedByLock
{
    /**
     * @param null|PuzzleBoxNames $names As the player left them, null = not asked
     * @param null|PuzzleBoxNames $shownNames What the player had in front of them, null = the names the box has now
     * @param null|int $puzzlesCount The number on the box, null = not said
     * @param list<PuzzleBoxPlace> $puzzlesToAdd
     * @param list<string> $puzzlesToRemove
     */
    public function __construct(
        public UuidInterface $changeRequestId,
        public string $boxId,
        public string $playerId,
        public null|PuzzleBoxNames $names = null,
        public null|PuzzleBoxNames $shownNames = null,
        public null|int $puzzlesCount = null,
        public array $puzzlesToAdd = [],
        public array $puzzlesToRemove = [],
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
