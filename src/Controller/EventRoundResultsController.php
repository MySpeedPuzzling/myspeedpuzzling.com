<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetEventUrlRedirect;
use SpeedPuzzling\Web\Results\DraftState;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundResults\OwnOfficialTimes;
use SpeedPuzzling\Web\Services\RoundResults\RoundResultsPageBuilder;
use SpeedPuzzling\Web\Value\EventUrlPath;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EventRoundResultsController extends AbstractController
{
    public function __construct(
        readonly private GetEventUrlRedirect $getEventUrlRedirect,
        readonly private RoundResultsPageBuilder $roundResultsPageBuilder,
        readonly private OwnOfficialTimes $ownOfficialTimes,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/eventy/{slug}/vysledky/{roundSlug}',
            'en' => '/en/events/{slug}/results/{roundSlug}',
            'es' => '/es/eventos/{slug}/resultados/{roundSlug}',
            'ja' => '/ja/イベント/{slug}/results/{roundSlug}',
            'fr' => '/fr/evenements/{slug}/resultats/{roundSlug}',
            'de' => '/de/veranstaltungen/{slug}/ergebnisse/{roundSlug}',
        ],
        name: 'event_round_results',
    )]
    public function __invoke(
        // An edition's slug is unique only within its series - a standalone event holding the slug wins
        #[MapEntity(expr: 'repository.findOneBy({"slug": slug}, {"series": "DESC"})')] Competition $competition,
        string $roundSlug,
        Request $request,
    ): Response {
        // A draft exists only for its team and admins - not even the redirect of an edition's results, which would tell
        // the draft's series URL (docs/features/organizations/README.md "Drafts", P5). Its team previews the results page
        // with the draft banner (nobody else gets past this line)
        if ($competition->isHiddenAsDraft() && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competition->id->toString()) === false) {
            throw new DraftNotVisible();
        }

        // A series edition's slug is only unique within its series - its results live under the series URL
        if ($competition->series !== null && $competition->series->slug !== null && $competition->slug !== null) {
            // An event of this address that moved into a series wins over another series' edition of the same slug
            $moved = $this->getEventUrlRedirect->target(EventUrlPath::eventRound($competition->slug, $roundSlug));

            if ($moved !== null) {
                return $this->redirectToRoute($moved['route'], $moved['params'], Response::HTTP_MOVED_PERMANENTLY);
            }

            return $this->redirectToRoute('edition_round_results', [
                'seriesSlug' => $competition->series->slug,
                'editionSlug' => $competition->slug,
                'roundSlug' => $roundSlug,
            ], Response::HTTP_MOVED_PERMANENTLY);
        }

        $page = $this->roundResultsPageBuilder->build($competition->id->toString(), $roundSlug, $competition->series?->name, $request->query->getString('challenge'), $request->query->getString('division'), draftPreview: $competition->isHiddenAsDraft());

        return $this->render('round_results.html.twig', [
            'page' => $page,
            // The viewer's own results to add, above the puzzles. EventIsOnline reads flags that are loaded already
            'own_offers' => $this->ownOfficialTimes->onRoundPage($page, EventIsOnline::of($competition), $this->retrieveLoggedUserProfile->getProfile()?->playerId),
            'draft_state' => $competition->isHiddenAsDraft()
                ? new DraftState(
                    kind: DraftState::KIND_COMPETITION,
                    id: $competition->id->toString(),
                    name: $competition->name,
                    isDraft: $competition->isDraft,
                    seriesId: $competition->series?->isDraft === true ? $competition->series->id->toString() : null,
                    seriesName: $competition->series?->isDraft === true ? $competition->series->name : null,
                )
                : null,
            'event_url' => $this->generateUrl('event_detail', ['slug' => $competition->slug]),
            'round_route' => 'event_round_results',
            'round_route_params' => ['slug' => $competition->slug],
        ]);
    }
}
