<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RefreshPopularPuzzles;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Computes every entry, then writes it over the old one - never deletes first, so a reader always finds a value.
 */
#[AsMessageHandler]
readonly final class RefreshPopularPuzzlesHandler
{
    public function __construct(
        private PopularPuzzles $popularPuzzles,
    ) {
    }

    /**
     * @return array{payloads: array<string, float>, statements: array<string, float>, saved: bool} milliseconds per
     *     payload (cache key) and per statement
     */
    public function __invoke(RefreshPopularPuzzles $message): array
    {
        return $this->popularPuzzles->refresh();
    }
}
