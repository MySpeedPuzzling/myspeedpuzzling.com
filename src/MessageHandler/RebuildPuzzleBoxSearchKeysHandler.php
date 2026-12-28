<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RebuildPuzzleBoxSearchKeys;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * All of them at once: boxes are few, each confirmed by a person. An unchanged key is no write.
 */
#[AsMessageHandler]
readonly final class RebuildPuzzleBoxSearchKeysHandler
{
    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
    ) {
    }

    /**
     * @return list<string>
     */
    public function __invoke(RebuildPuzzleBoxSearchKeys $message): array
    {
        $wrong = [];

        foreach ($this->puzzleBoxRepository->all() as $box) {
            $before = $box->nameKey;
            $box->refreshSearchKey();

            // A key from before the other names has the folded main name only, without a line's newline: completed, not wrong
            if ($before !== $box->nameKey && str_starts_with($before, "\n")) {
                $wrong[] = $box->id->toString();
            }
        }

        return $wrong;
    }
}
