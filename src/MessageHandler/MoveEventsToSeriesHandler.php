<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\EditionNotMovableIntoDraft;
use SpeedPuzzling\Web\Exceptions\EventRefusedBySeries;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\RejectedEventNotMovable;
use SpeedPuzzling\Web\Message\MoveEventsToSeries;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

#[AsMessageHandler]
readonly final class MoveEventsToSeriesHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private CompetitionRepository $competitionRepository,
    ) {
    }

    /**
     * @throws EventRefusedBySeries
     */
    public function __invoke(MoveEventsToSeries $message): void
    {
        foreach ($message->competitionIds as $competitionId) {
            $event = $this->competitionRepository->get($competitionId);

            // Moved there meanwhile (the form sent twice) - it is where it should be
            if ($event->series?->id->toString() === strtolower($message->targetSeriesId)) {
                continue;
            }

            $name = $event->name;

            try {
                $this->messageBus->dispatch(new MoveEventToSeries(
                    competitionId: $competitionId,
                    targetSeriesId: $message->targetSeriesId,
                    actingPlayerId: $message->actingPlayerId,
                    numberTakenSlug: true,
                ));
            } catch (Throwable $failure) {
                foreach ([EditionNotMovableIntoDraft::class, OnlineTimingInUse::class, RejectedEventNotMovable::class] as $refusal) {
                    $reason = EventWizardRefusal::find($failure, $refusal);

                    if ($reason !== null) {
                        throw new EventRefusedBySeries($name, $reason);
                    }
                }

                throw $failure;
            }
        }
    }
}
