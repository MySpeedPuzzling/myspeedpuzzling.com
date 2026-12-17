<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeaguePlanVisibility;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetLeaguePlanVisibilityHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(SetLeaguePlanVisibility $message): void
    {
        $this->leagueRepository->get($message->leagueId)->showPlanTo($message->visibility);
    }
}
