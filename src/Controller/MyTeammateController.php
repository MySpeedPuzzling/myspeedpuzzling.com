<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\TeammateWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Add" on a free place of the pair or team on "Your registration" (TeammateWindow)
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MyTeammateController extends AbstractController
{
    public const string CSRF_PREFIX = 'teammate-';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly TeammateWindow $window,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-registrace/{competitionId}/spoluhrac/{roundId}',
            'en' => '/en/my-registration/{competitionId}/teammate/{roundId}',
            'es' => '/es/my-registration/{competitionId}/teammate/{roundId}',
            'ja' => '/ja/my-registration/{competitionId}/teammate/{roundId}',
            'fr' => '/fr/my-registration/{competitionId}/teammate/{roundId}',
            'de' => '/de/my-registration/{competitionId}/teammate/{roundId}',
        ],
        name: 'my_teammate',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $competitionId, string $roundId, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        return $this->window->answer(
            $request,
            $competitionId,
            strtolower($roundId),
            playerId: $profile->playerId,
            guestRegistrationId: null,
            participantId: null,
            url: $this->generateUrl('my_teammate', ['competitionId' => $competitionId, 'roundId' => $roundId]),
            backUrl: $this->generateUrl('my_registration', ['competitionId' => $competitionId]),
            csrfId: self::CSRF_PREFIX . $competitionId,
        );
    }
}
