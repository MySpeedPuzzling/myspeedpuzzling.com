<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeTeamPages;
use SpeedPuzzling\Web\Services\WholeTeamWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What somebody does with their own pair or team on "Your registration" (WholeTeamWindow)
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MyWholeTeamController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly WholeTeamPages $pages,
        private readonly WholeTeamWindow $window,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-registrace/{competitionId}/tym/{roundId}',
            'en' => '/en/my-registration/{competitionId}/team/{roundId}',
            'es' => '/es/my-registration/{competitionId}/team/{roundId}',
            'ja' => '/ja/my-registration/{competitionId}/team/{roundId}',
            'fr' => '/fr/my-registration/{competitionId}/team/{roundId}',
            'de' => '/de/my-registration/{competitionId}/team/{roundId}',
        ],
        name: 'my_whole_team',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $competitionId, string $roundId, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        return $this->window->answer($request, $this->pages->ofAccount($competitionId, $profile->playerId), $roundId);
    }
}
