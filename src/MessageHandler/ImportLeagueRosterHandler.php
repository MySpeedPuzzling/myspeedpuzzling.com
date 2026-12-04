<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\ParticipantImportNotApplicable;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Message\ImportLeagueRoster;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Results\League\LeagueEntrantsUpserted;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterImported;
use SpeedPuzzling\Web\Results\ParticipantImportResult;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\LeagueRosterPlanner;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Plans the roster again - under the league's lock and each venue's participants lock, inside one transaction - and
 * goes on only when the whole plan (league teams and tickets, every venue's plan, the teams to upsert) is the one the
 * preview showed and touches no venue whose lock it does not hold. Then it only dispatches: one ApplyParticipantImport
 * per venue (each plans once more under the lock it already holds) and UpsertLeagueEntrants. A refusal of any of them
 * rolls back everything.
 */
#[AsMessageHandler]
readonly final class ImportLeagueRosterHandler
{
    public function __construct(
        private GetLeagueRosterTargets $getLeagueRosterTargets,
        private LeagueRosterPlanner $planner,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws ParticipantImportPreviewStale
     * @throws ParticipantImportNotApplicable
     */
    public function __invoke(ImportLeagueRoster $message): LeagueRosterImported
    {
        $plan = $this->planner->plan($message->roster, $this->getLeagueRosterTargets->byId($message->leagueId), $message->choices);

        if (!hash_equals($plan->fingerprint, $message->expectedFingerprint)) {
            throw new ParticipantImportPreviewStale();
        }

        foreach ($plan->events as $event) {
            if (!in_array($event->event->id, $message->competitionIds, true)) {
                throw new ParticipantImportPreviewStale();
            }
        }

        if (!$plan->canBeApplied()) {
            throw new ParticipantImportNotApplicable();
        }

        $peopleAdded = 0;

        foreach ($plan->events as $event) {
            $result = $this->messageBus->dispatch(new ApplyParticipantImport(
                competitionId: $event->event->id,
                rows: $event->rows,
                mode: ParticipantImportMode::Update->value,
                expectedFingerprint: $event->plan->fingerprint,
            ))->last(HandledStamp::class)?->getResult();

            if ($result instanceof ParticipantImportResult) {
                $peopleAdded += $result->added;
            }
        }

        $upserted = $this->messageBus->dispatch(new UpsertLeagueEntrants($message->leagueId, $plan->upserts, LeagueEntrantSource::Import))
            ->last(HandledStamp::class)?->getResult();

        if (!$upserted instanceof LeagueEntrantsUpserted) {
            throw new ParticipantImportNotApplicable();
        }

        return new LeagueRosterImported($upserted->created, $upserted->updated, [...$plan->skippedRemoved(), ...$upserted->skippedRemoved], $peopleAdded);
    }
}
