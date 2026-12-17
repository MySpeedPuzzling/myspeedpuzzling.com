<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use SpeedPuzzling\Web\Query\GetEventsToCopy;
use SpeedPuzzling\Web\Query\GetManagedLeagues;
use SpeedPuzzling\Web\Query\GetManagedSeries;
use SpeedPuzzling\Web\Query\GetUnfinishedEvents;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Results\UnfinishedWizard;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\Organizations\OrganizationSelectChoices;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardEntryChoice;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardPath;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStructureTemplate;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The event creation wizard's entry, "What are you organizing?" (W-creation-wizard-research.md §3.1) - where every "Add
 * event" leads (the classic create form was retired 2026-11-18: its old URL redirects here, AddCompetitionController).
 * The answer comes back to this page as `?kind=` (a GET
 * form - nothing is saved here) and is sent on by target(), the one place that knows where each answer goes. The
 * organization picker is here, only for a player on an organization's team (preselected from `?organization=`, kept
 * on every link). What was left half way through a wizard comes first (unfinished()); who runs a series gets "New dates for one of your series?" first - a date created as an event of its own
 * has to be moved later (creation-wizard.md "Your series first"); "Copy one of your events" lists the player's 5 most recent events with a link to their Duplicate
 * form (W4: GET `duplicate_competition` asks the new date and name).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardEntryController extends AbstractController
{
    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly OrganizationSelectChoices $organizationSelectChoices,
        private readonly GetEventsToCopy $getEventsToCopy,
        private readonly GetManagedLeagues $getManagedLeagues,
        private readonly GetManagedSeries $getManagedSeries,
        private readonly GetUnfinishedEvents $getUnfinishedEvents,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event',
        name: 'event_wizard',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->access->player();

        $organizationChoices = $this->organizationSelectChoices->forPlayer($player->playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS));
        $organizationId = OrganizationSelectChoices::pick($organizationChoices, $request->query->getString('organization'));

        $choice = EventWizardEntryChoice::tryFrom($request->query->getString('kind'));

        if ($choice !== null) {
            return $this->redirect($this->target($choice, $organizationId, EventWizardStructureTemplate::tryFrom($request->query->getString('structure'))));
        }

        $series = $this->getManagedSeries->forPlayer($player->playerId, $organizationId);

        return $this->render('event_wizard/entry.html.twig', [
            'unfinished' => $this->unfinished($player->playerId, $series),
            'choices' => EventWizardEntryChoice::cases(),
            'structure_templates' => EventWizardStructureTemplate::cases(),
            'organization_choices' => $organizationChoices,
            'organization_id' => $organizationId,
            // "New dates for one of your series?" - before the question, for whom runs a series already
            'managed_series' => array_values(array_filter($series, static fn (ManagedSeries $one): bool => self::isUnfinished($one) === false)),
            'events_to_copy' => $this->getEventsToCopy->forPlayer($player->playerId),
        ]);
    }

    /**
     * "Continue where you left off" (creation-wizard.md "Unfinished first"): draft events, series without a date yet and
     * leagues not published, the one started last first - each opens the step it was left at. Their ids are UUIDv7: the
     * order of the ids is the order they were started in.
     *
     * @param list<ManagedSeries> $series
     *
     * @return list<UnfinishedWizard>
     */
    private function unfinished(string $playerId, array $series): array
    {
        $unfinished = $this->getUnfinishedEvents->forPlayer($playerId);
        $leagueHomes = [];

        foreach ($this->getManagedLeagues->forPlayer($playerId, false) as $league) {
            if ($league->published === false) {
                $unfinished[] = new UnfinishedWizard(UnfinishedWizard::LEAGUE, $league->id, $league->name);
                $leagueHomes[] = $league->homeId;
            }
        }

        foreach ($series as $one) {
            // The page an unfinished league made for itself is that league's work, not a second one
            if (self::isUnfinished($one) && in_array($one->id, $leagueHomes, true) === false) {
                $unfinished[] = new UnfinishedWizard(UnfinishedWizard::SERIES, $one->id, $one->name);
            }
        }

        usort($unfinished, static fn (UnfinishedWizard $one, UnfinishedWizard $other): int => $other->id <=> $one->id);

        return $unfinished;
    }

    /**
     * A draft with dates already was kept as one on purpose: it stays among the series to add the next dates to
     */
    private static function isUnfinished(ManagedSeries $series): bool
    {
        return $series->isDraft && $series->datesCount === 0;
    }

    /**
     * Where an answer leads: every path opens its first step (the series path its own Basics, W3; the backfill path its
     * event page; one round, several rounds and "Something else" (the calendar path) the event's Basics). Several rounds
     * (W5) carries the follow-up answer ("Do competitors qualify for later rounds?") to its Structure step as `structure`.
     */
    private function target(EventWizardEntryChoice $choice, null|string $organizationId, null|EventWizardStructureTemplate $structure = null): string
    {
        $path = $choice->path();

        if ($path === EventWizardPath::Backfill) {
            return $this->generateUrl('event_wizard_past', array_filter(['organization' => $organizationId]));
        }

        if ($path === EventWizardPath::League) {
            return $this->generateUrl('league_wizard_basics', array_filter(['organization' => $organizationId]));
        }

        if ($path === EventWizardPath::Series) {
            return $this->generateUrl('event_wizard_series_basics', array_filter(['organization' => $organizationId]));
        }

        return $this->generateUrl('event_wizard_basics', array_filter([
            'path' => $path === EventWizardPath::OneRound ? null : $path->value,
            'structure' => $path === EventWizardPath::SeveralRounds ? ($structure ?? EventWizardStructureTemplate::Qualification)->value : null,
            'organization' => $organizationId,
        ]));
    }
}
