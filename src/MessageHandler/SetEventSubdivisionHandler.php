<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SetEventSubdivision;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Value\UsState;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetEventSubdivisionHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionSeriesRepository $competitionSeriesRepository,
    ) {
    }

    public function __invoke(SetEventSubdivision $message): void
    {
        $state = UsState::fromCode($message->subdivisionCode);

        if ($state === null) {
            return;
        }

        $event = $message->kind === 'series'
            ? $this->competitionSeriesRepository->get($message->id)
            : $this->competitionRepository->get($message->id);

        // A person may have set it meanwhile - the backfill never overwrites; outside the US it is dropped by the entity
        if ($event->locationSubdivisionCode === null) {
            $event->changeLocationSubdivision($state);
        }
    }
}
