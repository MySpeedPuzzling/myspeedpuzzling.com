<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\ParticipantClaim\ParticipantClaimController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\GetTeamPlacesToTake;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Ann registered you" in the bell: to the page of the personal link, where the two answers are. The bell never holds the link
 * itself - it is dead once the captain takes them off. Changes nothing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TeamPlaceAskedController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly GetTeamPlacesToTake $getTeamPlacesToTake,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-registrace/{competitionId}/misto-v-tymu/{roundId}',
            'en' => '/en/my-registration/{competitionId}/team-place/{roundId}',
            'es' => '/es/my-registration/{competitionId}/team-place/{roundId}',
            'ja' => '/ja/my-registration/{competitionId}/team-place/{roundId}',
            'fr' => '/fr/my-registration/{competitionId}/team-place/{roundId}',
            'de' => '/de/my-registration/{competitionId}/team-place/{roundId}',
        ],
        name: 'team_place_asked',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT, 'roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId, string $roundId, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $token = $this->getTeamPlacesToTake->linkOfAsked(strtolower($competitionId), strtolower($roundId), $profile->playerId);
        $notPlaying = $request->query->getBoolean(ParticipantClaimController::NOT_PLAYING) ? [ParticipantClaimController::NOT_PLAYING => 1] : [];

        // Taken already, or the captain wrote down somebody else: their own page says what they have
        return ParticipantClaimController::withPrivateHeaders($token !== null
            ? $this->redirectToRoute('participant_claim', ['token' => $token] + $notPlaying)
            : $this->redirectToRoute('my_registration', ['competitionId' => $competitionId]));
    }
}
