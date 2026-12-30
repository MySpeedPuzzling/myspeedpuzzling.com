<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Results\DraftState;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundResults\OwnOfficialTimes;
use SpeedPuzzling\Web\Services\RoundResults\RoundResultsPageBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EditionRoundResultsController extends AbstractController
{
    public function __construct(
        readonly private CompetitionRepository $competitionRepository,
        readonly private RoundResultsPageBuilder $roundResultsPageBuilder,
        readonly private OwnOfficialTimes $ownOfficialTimes,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/serie/{seriesSlug}/{editionSlug}/vysledky/{roundSlug}',
            'en' => '/en/series/{seriesSlug}/{editionSlug}/results/{roundSlug}',
            'es' => '/es/series/{seriesSlug}/{editionSlug}/resultados/{roundSlug}',
            'ja' => '/ja/series/{seriesSlug}/{editionSlug}/results/{roundSlug}',
            'fr' => '/fr/series/{seriesSlug}/{editionSlug}/resultats/{roundSlug}',
            'de' => '/de/series/{seriesSlug}/{editionSlug}/ergebnisse/{roundSlug}',
        ],
        name: 'edition_round_results',
    )]
    public function __invoke(Request $request, string $seriesSlug, string $editionSlug, string $roundSlug): Response
    {
        $competition = $this->competitionRepository->getBySeriesAndEditionSlug($seriesSlug, $editionSlug);

        // A draft edition, or an edition of a draft series, exists only for its team and admins
        // (docs/features/organizations/README.md "Drafts", P5). Its team previews the results page with the draft banner
        // (nobody else gets past this line)
        if ($competition->isHiddenAsDraft() && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competition->id->toString()) === false) {
            throw new DraftNotVisible();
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
            'event_url' => $this->generateUrl('edition_detail', ['seriesSlug' => $seriesSlug, 'editionSlug' => $editionSlug]),
            'round_route' => 'edition_round_results',
            'round_route_params' => ['seriesSlug' => $seriesSlug, 'editionSlug' => $editionSlug],
        ]);
    }
}
