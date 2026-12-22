<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * A moderator confirms that these puzzles come in one box (docs/features/multi-box/README.md).
 */
readonly final class CreatePuzzleBox implements SerializedByLock
{
    /**
     * @param list<PuzzleBoxPlace> $places In the order of the box
     * @param null|int $puzzlesCount How many are inside; null = the ones given
     * @param null|list<null|string> $eans The barcodes on the box; null = every code at least two of the puzzles share
     */
    public function __construct(
        public UuidInterface $boxId,
        public string $moderatorId,
        public string $name,
        public array $places,
        public null|int $puzzlesCount = null,
        public null|array $eans = null,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
