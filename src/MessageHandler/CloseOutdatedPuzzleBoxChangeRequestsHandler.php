<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\CloseOutdatedPuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * No warning when it closes something, unlike CloseOutdatedPuzzleRequestsHandler: a suggestion that waited for the reveal
 * of a puzzle has nobody else to close it.
 */
#[AsMessageHandler]
readonly final class CloseOutdatedPuzzleBoxChangeRequestsHandler
{
    public function __construct(
        private PuzzleBoxChangeRequests $changeRequests,
    ) {
    }

    public function __invoke(CloseOutdatedPuzzleBoxChangeRequests $message): int
    {
        return $this->changeRequests->closeAll();
    }
}
