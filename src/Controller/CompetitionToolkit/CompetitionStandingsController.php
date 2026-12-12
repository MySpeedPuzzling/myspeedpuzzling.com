<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CompetitionToolkit;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\CreateCompetitionStanding;
use SpeedPuzzling\Web\Query\GetCompetitionDivisions;
use SpeedPuzzling\Web\Controller\Standings\StandingEmbedController;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Query\GetStandingResults;
use SpeedPuzzling\Web\Results\CompetitionStandingOverview;
use SpeedPuzzling\Web\Security\CompetitionToolkitVoter;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingsPerCategory;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The standings of an event (competition toolkit A6, A-round-formats.md §3.6 `competition_standings_manage`): each with
 * its live preview over every round, published or not, labelled provisional; New standing, "One per category", edit,
 * delete. Only for whom COMPETITION_TOOLKIT_MANAGE grants.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CompetitionStandingsController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly GetStandingResults $getStandingResults,
        private readonly GetCompetitionDivisions $getCompetitionDivisions,
        private readonly StandingsPerCategory $standingsPerCategory,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/poradi-udalosti/{competitionId}',
            'en' => '/en/manage-event-standings/{competitionId}',
            'es' => '/es/manage-event-standings/{competitionId}',
            'ja' => '/ja/manage-event-standings/{competitionId}',
            'fr' => '/fr/manage-event-standings/{competitionId}',
            'de' => '/de/manage-event-standings/{competitionId}',
        ],
        name: 'competition_standings_manage',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $competitionId);

        $rounds = $this->getCompetitionRoundsForManagement->ofCompetition($competitionId);
        $standings = $this->getCompetitionStandings->ofCompetition($competitionId);

        // "One per category": the categories that have rounds and no overall standing yet
        $covered = StandingsPerCategory::coveredCategories($standings);
        $missingCategories = [];

        foreach (RoundCategory::cases() as $category) {
            foreach ($rounds as $round) {
                if ($round->category === $category && !in_array($category, $covered, true)) {
                    $missingCategories[] = $category;

                    break;
                }
            }
        }

        // Real events L2a: "… per category and division" - the standings it would create (an event with divisions only)
        $divisions = $this->getCompetitionDivisions->ofCompetition($competitionId);
        $missingDivisionStandings = [];

        if ($divisions !== []) {
            /** @var array<string, list<string>> $roundIdsByCategory */
            $roundIdsByCategory = [];
            foreach ($rounds as $round) {
                $roundIdsByCategory[$round->category->value][] = $round->id;
            }

            $missingDivisionStandings = array_map(
                static fn (CreateCompetitionStanding $message): string => $message->name,
                $this->standingsPerCategory->perDivision($competitionId, $roundIdsByCategory, $divisions, StandingsPerCategory::coveredDivisions($standings)),
            );
        }

        // The public page of each published standing (A7) - the event's reference only when one is published
        $publicUrls = [];
        $embedUrls = [];
        $reference = array_any($standings, static fn (CompetitionStandingOverview $standing): bool => $standing->publishedAt !== null)
            ? $this->getCompetitionEvents->referenceById($competitionId)
            : null;

        foreach ($standings as $standing) {
            if ($reference === null || $standing->publishedAt === null) {
                continue;
            }

            $url = match ($reference->routeName()) {
                'event_detail' => $this->generateUrl('event_standing', ['slug' => (string) $reference->slug, 'standingSlug' => $standing->slug]),
                'edition_detail' => $this->generateUrl('edition_standing', ['seriesSlug' => (string) $reference->seriesSlug, 'editionSlug' => (string) $reference->slug, 'standingSlug' => $standing->slug]),
                default => null,
            };

            if ($url !== null) {
                $publicUrls[$standing->id] = $url;
                // Real events L3: the <iframe> page for the organiser's own website, in the organiser's language
                $embedUrls[$standing->id] = $this->generateUrl(StandingEmbedController::ROUTE, ['standingId' => strtolower($standing->id)], UrlGeneratorInterface::ABSOLUTE_URL);
            }
        }

        $response = $this->render('competition_toolkit/standings.html.twig', [
            'public_urls' => $publicUrls,
            'embed_urls' => $embedUrls,
            'competition' => $competition,
            'rounds' => $rounds,
            'tables' => array_map(fn (CompetitionStandingOverview $standing) => $this->getStandingResults->organiserView($standing), $standings),
            'missing_categories' => $missingCategories,
            'missing_division_standings' => $missingDivisionStandings,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
