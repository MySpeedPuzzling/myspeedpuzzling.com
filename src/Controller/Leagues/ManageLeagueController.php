<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueUnlinkedPartner;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamsOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A league's organiser page (plan v2 ORG `league_manage`): the preview of its tables as the organiser sees them
 * (LeagueReader::organiserView() - CORE computes every number, this page only shows them), the warnings, the publish
 * switch with the J17 explainer ("keep the last night unpublished until your awards night") and the way to every
 * setting. Organiser-only: noindex, never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueController extends AbstractController
{
    public function __construct(
        private readonly LeagueReader $leagueReader,
        private readonly LeagueTeamsOverview $leagueTeamsOverview,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}',
            'en' => '/en/manage-league/{leagueId}',
            'es' => '/es/manage-league/{leagueId}',
            'ja' => '/ja/manage-league/{leagueId}',
            'fr' => '/fr/manage-league/{leagueId}',
            'de' => '/de/manage-league/{leagueId}',
        ],
        name: 'league_manage',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $view = $this->leagueReader->organiserView($leagueId, $playerId);
        $partners = [];

        // Counted as people, the way the teams page offers them - read only when somebody is not linked
        if (array_any($view->result->warnings, static fn (LeagueWarning $warning): bool => $warning->kind === LeagueWarningKind::PartnerNotLinked)) {
            $partners = array_filter($this->leagueTeamsOverview->of($view, $playerId)->partners, static fn (LeagueUnlinkedPartner $partner): bool => $partner->canBeLinked());
        }

        $response = $this->render('league_manage/manage.html.twig', [
            'league' => $view,
            'partners_to_link' => count($partners),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
