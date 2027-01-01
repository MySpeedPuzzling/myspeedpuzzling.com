<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Services\WholeTeamRounds;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\EditionAlreadyInSeries;
use SpeedPuzzling\Web\Exceptions\EditionNotMovableIntoDraft;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionSlug;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\RejectedEventNotMovable;
use SpeedPuzzling\Web\Exceptions\RejectedSeriesTakesNoEvents;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Query\GetRoundsUsingOnlineTiming;
use SpeedPuzzling\Web\Query\GetRoundsWithPublishedOfficialResults;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\FollowedCompetitionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\CompetitionSlugGenerator;
use SpeedPuzzling\Web\Services\Drafts\UnpublishBlockers;
use SpeedPuzzling\Web\Services\EventWizard\WaitingEventLinksApplier;
use SpeedPuzzling\Web\Services\Restructuring\EventUrlRedirects;
use SpeedPuzzling\Web\Value\FollowTarget;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * docs/features/organizations/README.md "Restructuring tools": a one-time event becomes a date of a series, an edition
 * goes to another series. The event keeps its slug when it is free in the target series (else the caller sends a new one
 * or asks for a numbered one - CompetitionSlugTaken otherwise); its organization, approval and visibility are the target
 * series' from now on, its own draft flag stays. Participants, rounds, results and solving times stay with it, and so do
 * the results its old series linked to it by itself. Its old address and its rounds' results addresses redirect.
 *
 * A one-time event's followers follow the series. An event that becomes public by the move (its series is approved, it
 * was not) gets what approving does: waiting result links and the notifications about official results.
 *
 * A series nobody sees takes only an event without participants, official results and linked solving times when the move
 * would hide them (UnpublishBlockers): a draft never holds those, and a public event's people must not lose its page to a
 * series still waiting for approval.
 */
#[AsMessageHandler]
readonly final class MoveEventToSeriesHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionSeriesRepository $competitionSeriesRepository,
        private PlayerRepository $playerRepository,
        private FollowedCompetitionRepository $followedCompetitionRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private CompetitionSlugGenerator $slugGenerator,
        private EventUrlRedirects $eventUrlRedirects,
        private UnpublishBlockers $unpublishBlockers,
        private GetRoundsUsingOnlineTiming $getRoundsUsingOnlineTiming,
        private WholeTeamRounds $wholeTeamRounds,
        private WaitingEventLinksApplier $waitingEventLinksApplier,
        private GetRoundsWithPublishedOfficialResults $getRoundsWithPublishedOfficialResults,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws EditionAlreadyInSeries
     * @throws RejectedEventNotMovable
     * @throws RejectedSeriesTakesNoEvents
     * @throws InvalidCompetitionSlug
     * @throws CompetitionSlugTaken
     * @throws EditionNotMovableIntoDraft
     * @throws OnlineTimingInUse an event with a round using online timing moved into a series that is not online
     * @throws WholeTeamsRegistered an event with a pair or team registered as a whole moved into an online series
     */
    public function __invoke(MoveEventToSeries $message): void
    {
        $event = $this->competitionRepository->get($message->competitionId);
        $oldSeries = $event->series;
        $target = $this->competitionSeriesRepository->get($message->targetSeriesId);
        // Who moves it - the caller checked the rights, the player must exist
        $this->playerRepository->get($message->actingPlayerId);

        if ($oldSeries !== null && $target->id->equals($oldSeries->id)) {
            throw new EditionAlreadyInSeries();
        }

        if ($target->isRejected()) {
            throw new RejectedSeriesTakesNoEvents();
        }

        // An edition's approval is its series' - a rejected event would become public
        if ($oldSeries === null && $event->isRejected()) {
            throw new RejectedEventNotMovable();
        }

        // An edition is online by its series (EventIsOnline) and online timing works only at an online event
        // (docs/features/online-competitions/) - an event with a round using it moves only into an online series
        if ($target->isOnline === false) {
            $roundsUsingOnlineTiming = $this->getRoundsUsingOnlineTiming->ofCompetition($event->id->toString());

            if ($roundsUsingOnlineTiming !== []) {
                throw new OnlineTimingInUse(OnlineTimingInUse::EDITION_MOVE, $roundsUsingOnlineTiming);
            }
        }

        $oldSlug = $event->slug;
        $slug = $this->slug($message, $event, $target);
        $wasVisible = $event->isPubliclyVisible();

        if ($target->isDraft || ($wasVisible && $target->isPubliclyVisible() === false)) {
            $check = $this->unpublishBlockers->forCompetition($event->id->toString());

            if ($check->allowed() === false) {
                throw new EditionNotMovableIntoDraft($check->blockers());
            }
        }

        if ($target->isOnline) {
            $this->wholeTeamRounds->endAt([$event]);
        }

        if ($oldSeries === null) {
            $event->becomeEditionOf($target, $slug);
            $this->carryFollowsOver($event, $target);

            if ($oldSlug !== null) {
                $this->eventUrlRedirects->rememberEvent($event, $oldSlug);
            }
        } else {
            // Read before the move: the old series' reconcile would take them back to series-level
            $picks = $this->puzzleSolvingTimeRepository->findSeriesPicksOfEdition($event, $oldSeries);

            $event->moveToSeries($target, $slug);

            foreach ($picks as $time) {
                $time->seriesPickMovesWithItsEdition();
            }

            if ($oldSeries->slug !== null && $oldSlug !== null) {
                $this->eventUrlRedirects->rememberEdition($event, $oldSeries->slug, $oldSlug);
            }
        }

        if ($wasVisible === false && $event->isPubliclyVisible()) {
            $this->waitingEventLinksApplier->applyFor($event);

            foreach ($this->getRoundsWithPublishedOfficialResults->ofCompetition($event->id->toString()) as $roundId) {
                $this->messageBus->dispatch(new OfficialRoundResultsPublished(Uuid::fromString($roundId)), [new DispatchAfterCurrentBusStamp()]);
            }
        }
    }

    /**
     * @throws InvalidCompetitionSlug
     * @throws CompetitionSlugTaken
     */
    private function slug(MoveEventToSeries $message, Competition $event, CompetitionSeries $target): string
    {
        if ($message->newSlug !== null && CompetitionSlugGenerator::isValid($message->newSlug) === false) {
            throw new InvalidCompetitionSlug($message->newSlug);
        }

        $slug = $message->newSlug ?? $event->slug ?? $this->slugGenerator->normalize($event->name);
        $taken = $slug === '' || $this->slugGenerator->isTaken($slug, $target->id->toString(), $event->id->toString());

        if ($taken && $message->numberTakenSlug === false) {
            throw new CompetitionSlugTaken($slug);
        }

        return $taken ? $this->slugGenerator->numberedFree($slug, $target->id->toString(), $event->id->toString()) : $slug;
    }

    /**
     * An edition is followed through its series - who follows both already keeps the series' row
     */
    private function carryFollowsOver(Competition $event, CompetitionSeries $target): void
    {
        foreach ($this->followedCompetitionRepository->listForCompetition($event) as $follow) {
            if ($this->followedCompetitionRepository->find($follow->player, FollowTarget::series($target->id->toString())) !== null) {
                $this->followedCompetitionRepository->delete($follow);

                continue;
            }

            $follow->moveToSeries($target);
        }
    }
}
