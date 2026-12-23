<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetManagedLeagues;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Your leagues": the leagues the organiser may edit (GetManagedLeagues) - optionally of one home (`?series=` /
 * `?organization=`, the ⋯ menu of a series or an organization), with "New league" in that home.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueListController extends AbstractController
{
    public function __construct(
        private readonly GetManagedLeagues $getManagedLeagues,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-ligy',
            'en' => '/en/my-leagues',
            'es' => '/es/my-leagues',
            'ja' => '/ja/my-leagues',
            'fr' => '/fr/my-leagues',
            'de' => '/de/my-leagues',
        ],
        name: 'league_list',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw $this->createAccessDeniedException();
        }

        $seriesId = self::uuidOrNull($request->query->getString('series'));
        $organizationId = $seriesId === null ? self::uuidOrNull($request->query->getString('organization')) : null;

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $response = $this->render('league_manage/list.html.twig', [
            'leagues' => $this->getManagedLeagues->forPlayer($profile->playerId, $isAdmin, $seriesId, $organizationId, withRankings: true, withManaged: true),
            'is_admin' => $isAdmin,
            'series_id' => $seriesId,
            'organization_id' => $organizationId,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private static function uuidOrNull(string $value): null|string
    {
        return preg_match('/^' . FirstTryConflictsController::ID_REQUIREMENT . '$/', $value) === 1 ? strtolower($value) : null;
    }
}
