<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetEventsToCopy;
use SpeedPuzzling\Web\Query\GetManagedSeries;
use SpeedPuzzling\Web\Query\GetOnlineEvenings;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\UnfinishedWizards;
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
 * The event creation wizard's entry, "What do you want to add?" (W-creation-wizard-research.md §3.1) - where every "Add
 * event" leads (the classic create form was retired 2026-11-18: its old URL redirects here, AddCompetitionController).
 * Every answer is a link to its first step: target() is the one place that knows where each one goes. An address that names
 * the answer (`?kind=`, how it was sent until 2026-12-30) is sent on there. Nothing else is asked here: an organization named
 * by the address is kept on every link, anybody else is asked on the first step.
 *
 * What was left half way through a wizard comes first (UnfinishedWizards), then "New dates for one of your series?" - a
 * date created as an event of its own has to be moved later (creation-wizard.md "Your series first"); "Copy one of your
 * events" lists the player's 5 most recent events with a link to their Duplicate form (W4: GET `duplicate_competition`
 * asks the new date and name).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardEntryController extends AbstractController
{
    private const string DRAFT = 'draft';

    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly OrganizationSelectChoices $organizationSelectChoices,
        private readonly GetEventsToCopy $getEventsToCopy,
        private readonly GetManagedSeries $getManagedSeries,
        private readonly UnfinishedWizards $unfinishedWizards,
        private readonly GetOnlineEvenings $getOnlineEvenings,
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

        $ways = [];

        foreach (EventWizardEntryChoice::cases() as $way) {
            $ways[$way->value] = $this->target($way, $organizationId);
        }

        [$unfinished, $series] = $this->unfinishedWizards->split($player->playerId, $this->getManagedSeries->forPlayer($player->playerId, $organizationId));

        return $this->render('event_wizard/entry.html.twig', [
            'unfinished' => $unfinished,
            'ways' => $ways,
            // "An online evening" - one card per organisation with an online venue whose team the player is on
            'online_evenings' => $this->getOnlineEvenings->organizationsOf($player->playerId),
            // "New dates for one of your series?" - before the question, for whom runs a series already
            'managed_series' => $series,
            'events_to_copy' => $this->getEventsToCopy->forPlayer($player->playerId),
        ]);
    }

    /**
     * Where an answer leads: every path opens its first step (the series path its own Basics, W3; the backfill path its
     * event page; one round, several rounds and "Something else" (the calendar path) the event's Basics). "Do competitors
     * qualify for later rounds?" is asked on the Structure step; a link that answers it already (`?structure=`) keeps its
     * answer on the way there.
     *
     * The first step of an event or a series carries the id its draft will have (`?draft=`): once it is saved, the same
     * address shows that draft. Without it, Back after the first step was an empty page, and saving it made a second draft.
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
            return $this->generateUrl('event_wizard_series_basics', array_filter(['organization' => $organizationId, self::DRAFT => Uuid::uuid7()->toString()]));
        }

        return $this->generateUrl('event_wizard_basics', array_filter([
            'path' => $path === EventWizardPath::OneRound ? null : $path->value,
            'structure' => $path === EventWizardPath::SeveralRounds ? $structure?->value : null,
            'organization' => $organizationId,
            self::DRAFT => Uuid::uuid7()->toString(),
        ]));
    }

    /**
     * The id a first step's address carries for its draft - null for an address without one, or with something else in it.
     */
    public static function draftIdOf(Request $request): null|string
    {
        $id = $request->query->getString(self::DRAFT);

        return Uuid::isValid($id) ? strtolower($id) : null;
    }
}
