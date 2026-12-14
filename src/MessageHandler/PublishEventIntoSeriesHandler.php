<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Message\PublishCompetition;
use SpeedPuzzling\Web\Message\PublishEventIntoSeries;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class PublishEventIntoSeriesHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(PublishEventIntoSeries $message): void
    {
        $this->messageBus->dispatch(new MoveEventToSeries(
            competitionId: $message->competitionId,
            targetSeriesId: $message->targetSeriesId,
            actingPlayerId: $message->actingPlayerId,
            numberTakenSlug: true,
        ));
        $this->messageBus->dispatch(new PublishCompetition($message->competitionId, notifyAdmin: false));
    }
}
