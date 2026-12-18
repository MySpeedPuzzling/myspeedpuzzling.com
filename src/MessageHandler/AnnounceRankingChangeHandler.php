<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\AnnounceRankingChange;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AnnounceRankingChangeHandler
{
    public function __construct(
        private LeagueLiveUpdates $leagueLiveUpdates,
        private AfterResponse $afterResponse,
        private RequestStack $requestStack,
    ) {
    }

    public function __invoke(AnnounceRankingChange $message): void
    {
        $this->leagueLiveUpdates->changed($message->leagueId);

        // A worker has no response to wait for
        if ($this->requestStack->getMainRequest() === null) {
            $this->afterResponse->run();
        }
    }
}
