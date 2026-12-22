<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetEventGetReadyFacts;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\WizardNextThing;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\JudgesItem;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\RoundsAndPuzzlesItem;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\VenueAddressItem;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "All set" - where publishing an event or keeping it as a draft ends (creation-wizard.md "All set"): whether players see
 * it, said in one sentence, and the two things really missing (its puzzles, judges - the rows of "Get ready"), the last of
 * them sharing its page once it is public, or publishing it while it is a draft. Everything is read from the event, so the
 * address can be opened again any time.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardDoneController extends AbstractController
{
    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly GetEventGetReadyFacts $getEventGetReadyFacts,
        private readonly RoundsAndPuzzlesItem $roundsAndPuzzlesItem,
        private readonly JudgesItem $judgesItem,
        private readonly VenueAddressItem $venueAddressItem,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/{competitionId}/done',
        name: 'event_wizard_done',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $this->access->state($competitionId);
        $competition = $this->competitionRepository->get($competitionId);
        $isPublic = $competition->isPubliclyVisible();
        $eventUrl = $this->competitionDetailUrl->of($competitionId);

        $facts = $this->getEventGetReadyFacts->of($competitionId, false);
        $missing = [];
        $rounds = $this->roundsAndPuzzlesItem->row($facts);

        if ($rounds !== null && $rounds->done === false && $rounds->route !== null) {
            $missing[] = $facts->rounds === []
                ? new WizardNextThing('rounds', 'bi-list-ol', 'event_wizard.done.rounds', 'event_wizard.done.rounds_help', 'event_wizard.get_ready.link.add_round', $rounds->route, $rounds->routeParameters)
                : new WizardNextThing('puzzles', 'bi-grid-3x3-gap', 'event_wizard.done.puzzles', 'event_wizard.done.puzzles_help', 'event_wizard.get_ready.link.add_puzzle', $rounds->route, $rounds->routeParameters);
        }

        $judges = $this->judgesItem->row($facts);

        if ($judges !== null && $judges->done === null && $judges->route !== null) {
            $missing[] = new WizardNextThing('judges', 'bi-person-check', 'event_wizard.done.judges', 'event_wizard.done.judges_help', 'event_wizard.get_ready.link.add_judges', $judges->route, $judges->routeParameters);
        }

        $last = match (true) {
            $isPublic => WizardNextThing::share($request->getSchemeAndHttpHost() . $eventUrl),
            // A draft date of a series has no wizard any more: it is published on its own page
            $competition->isDraft => WizardNextThing::publish(
                $competition->series === null ? EventWizardStep::Review->route() : 'manage_competition',
                ['competitionId' => $competitionId],
            ),
            default => null,
        };

        return $this->render('event_wizard/done.html.twig', [
            'name' => $competition->series !== null ? $competition->series->name . ' · ' . $competition->name : $competition->name,
            'is_public' => $isPublic,
            'status_key' => match (true) {
                $competition->isDraft => 'organizer_tools.flash.saved_as_draft',
                $isPublic => 'drafts_core.flash.published',
                $competition->series !== null => 'event_wizard.review.flash_series_not_public',
                default => 'drafts_core.flash.published_waiting',
            },
            'things' => WizardNextThing::two($missing, $last),
            'venue' => $this->venueAddressItem->row($facts),
            'manage_url' => $this->generateUrl('manage_competition', ['competitionId' => $competitionId]),
            'manage_key' => 'event_wizard.done.manage_event',
            'page_url' => $eventUrl,
            // An event with online timing: its rounds' links, test run and Start timer are on "Online timing"
            'online_timing_url' => $facts->firstOnlineRound() !== null ? $this->generateUrl('online_links', ['competitionId' => $competitionId]) : null,
            'online_timing_key' => 'online_rounds.links.title',
        ]);
    }
}
