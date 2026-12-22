<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PairsAndTeams;

use SpeedPuzzling\Web\Query\GetGuestClaims;
use SpeedPuzzling\Web\Repository\GuestLinkRequestRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * One guest of one person: the results it is about, the solves the player saved too, and "Ask X to confirm".
 */
final class GuestClaimPreviewController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGuestClaims $getGuestClaims,
        readonly private GuestLinkRequestRepository $guestLinkRequestRepository,
    ) {
    }

    #[Route(
        path: '/{_locale}/pairs-and-teams/find-me/{partnerId}',
        name: 'guest_claim_preview',
        requirements: ['partnerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $partnerId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $guestKey = $request->query->getString('guest');
        // Throws not found also for a person blocked either way or private to the player
        $preview = $this->getGuestClaims->preview($player->playerId, $partnerId, $guestKey);

        // They asked the player already - the answer is one tap there, no second question
        $question = $this->guestLinkRequestRepository->openQuestionOfMember($partnerId, $guestKey, $player->playerId);

        if ($question !== null) {
            return $this->redirectToRoute('pairs_and_teams_guest_link', ['requestId' => $question->id->toString()]);
        }

        return $this->render('pairs_and_teams/guest_claim_preview.html.twig', [
            'preview' => $preview,
        ]);
    }
}
