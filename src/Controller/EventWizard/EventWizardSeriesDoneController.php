<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetEventWizardSeries;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Results\EventWizardSeriesEdition;
use SpeedPuzzling\Web\Results\WizardNextThing;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardSeriesAccess;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "All set" of a regular series (creation-wizard.md "All set") - EventWizardDoneController for the series path: its dates
 * or their puzzles when they are missing, then sharing its page or publishing it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardSeriesDoneController extends AbstractController
{
    public function __construct(
        private readonly EventWizardSeriesAccess $seriesAccess,
        private readonly CompetitionSeriesRepository $seriesRepository,
        private readonly GetEventWizardSeries $getEventWizardSeries,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/series/{seriesId}/done',
        name: 'event_wizard_series_done',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $seriesId): Response
    {
        $this->seriesAccess->state($seriesId);
        $series = $this->seriesRepository->get($seriesId);
        $isPublic = $series->isPubliclyVisible();
        $editions = $this->getEventWizardSeries->editions($seriesId);
        $withoutPuzzles = array_filter($editions, static fn (EventWizardSeriesEdition $edition): bool => $edition->roundsCount > 0 && $edition->puzzlesCount === 0);
        $missing = [];

        if ($editions === []) {
            $missing[] = new WizardNextThing('dates', 'bi-calendar-plus', 'event_wizard.done.dates', 'event_wizard.done.dates_help', 'event_wizard.entry.add_dates', EventWizardStep::Dates->route(), ['seriesId' => $seriesId]);
        } elseif ($withoutPuzzles !== []) {
            $missing[] = new WizardNextThing('puzzles', 'bi-grid-3x3-gap', 'event_wizard.done.puzzles', 'event_wizard_series.done.puzzles_help', 'event_wizard.get_ready.link.add_puzzle', 'manage_competition_series', ['seriesId' => $seriesId]);
        }

        $page = $series->slug !== null ? ['slug' => $series->slug] : null;
        $last = match (true) {
            $isPublic && $page !== null => WizardNextThing::share($this->generateUrl('competition_series_detail', $page, UrlGeneratorInterface::ABSOLUTE_URL)),
            $series->isDraft => WizardNextThing::publish(EventWizardStep::SeriesReview->route(), ['seriesId' => $seriesId]),
            default => null,
        };

        return $this->render('event_wizard/done.html.twig', [
            'name' => $series->name,
            'is_public' => $isPublic,
            'status_key' => match (true) {
                $series->isDraft => 'organizer_tools.flash.saved_as_draft',
                $isPublic => 'drafts_core.flash.published',
                default => 'drafts_core.flash.published_waiting',
            },
            'things' => WizardNextThing::two($missing, $last),
            'manage_url' => $this->generateUrl('manage_competition_series', ['seriesId' => $seriesId]),
            'manage_key' => 'event_wizard.done.manage_series',
            // Its rounds exist now: a season's online timing is turned on in one go
            'online_timing_url' => $series->isOnline && array_any($editions, static fn (EventWizardSeriesEdition $edition): bool => $edition->roundsCount > 0)
                ? $this->generateUrl('series_online_timing', ['seriesId' => $seriesId])
                : null,
            'page_url' => $page !== null ? $this->generateUrl('competition_series_detail', $page) : null,
        ]);
    }
}
