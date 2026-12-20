<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\ParticipantImportNotApplicable;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\ParticipantImportResult;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportApplier;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Plans again - inside the transaction the middleware opened, under the event's lock (SerializedByLock) - and
 * applies only the plan the organiser saw: same rows, same mode, same event state and the same people kept because
 * of results (D8, D11). Everything is checked before anything is changed. Never touches the stashed file - the
 * controller marks it applied after a successful dispatch.
 */
#[AsMessageHandler]
readonly final class ApplyParticipantImportHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private ParticipantImportPlanner $planner,
        private ParticipantImportApplier $applier,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws ParticipantImportPreviewStale
     * @throws ParticipantImportNotApplicable
     */
    public function __invoke(ApplyParticipantImport $message): ParticipantImportResult
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        $mode = ParticipantImportMode::tryFrom($message->mode) ?? throw new ParticipantImportNotApplicable();

        $plan = $this->planner->plan($message->competitionId, $message->rows, $mode);

        if (!hash_equals($plan->fingerprint, $message->expectedFingerprint)) {
            throw new ParticipantImportPreviewStale();
        }

        if (!$plan->canBeApplied()) {
            throw new ParticipantImportNotApplicable();
        }

        // Removing more than a quarter of the event needs the typed number of people (D7) - here too, not only in the form
        if ($plan->isLargeRemoval() && $message->confirmedRemovedCount !== $plan->removedPeople()) {
            throw new ParticipantImportNotApplicable();
        }

        $result = $this->applier->apply($message->competitionId, $plan);

        // The people imported into an event using online timing get their personal links now, not when a page is viewed
        // (docs/features/online-competitions/README.md §5.4) - the query reads the database, so the import is flushed
        // first (inside the middleware's transaction, under the event's lock)
        if (EventIsOnline::of($competition)) {
            $this->entityManager->flush();
            $this->onlinePersonalLinks->giveMissingIfOnlineTimingIsUsed($competition, $this->clock->now());
        }

        // The open online pages of the event read who is in which round again
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);

        return $result;
    }
}
