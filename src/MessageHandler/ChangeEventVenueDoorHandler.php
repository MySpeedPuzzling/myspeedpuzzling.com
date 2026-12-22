<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\ChangeEventVenueDoor;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An event's own online venue door, or the venue's again (docs/features/online-competitions/venue.md §3 "As built: the
 * door"). The page asks who may: the organisation's team (ORGANIZATION_EDIT), as for the venue's door.
 */
#[AsMessageHandler]
readonly final class ChangeEventVenueDoorHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
    ) {
    }

    public function __invoke(ChangeEventVenueDoor $message): void
    {
        $this->competitionRepository->get($message->competitionId)->changeOnlineDoor($message->door);
    }
}
