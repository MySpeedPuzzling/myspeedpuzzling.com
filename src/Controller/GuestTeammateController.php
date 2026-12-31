<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\ParticipantClaim\ParticipantClaimController;
use SpeedPuzzling\Web\Query\GetGuestRegistration;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimPageLimit;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimTokenMemo;
use SpeedPuzzling\Web\Services\TeammateWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * MyTeammateController for somebody without an account, by their personal link. What is wrong with a link its own page says.
 */
final class GuestTeammateController extends AbstractController
{
    public function __construct(
        private readonly GetGuestRegistration $getGuestRegistration,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly ClaimPageLimit $pageLimit,
        private readonly ClaimTokenMemo $tokenMemo,
        private readonly TeammateWindow $window,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/registrace/{token}/spoluhrac/{roundId}',
            'en' => '/en/registration/{token}/teammate/{roundId}',
            'es' => '/es/registration/{token}/teammate/{roundId}',
            'ja' => '/ja/registration/{token}/teammate/{roundId}',
            'fr' => '/fr/registration/{token}/teammate/{roundId}',
            'de' => '/de/registration/{token}/teammate/{roundId}',
        ],
        name: 'guest_teammate',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $token, string $roundId, Request $request): Response
    {
        $url = $this->generateUrl('guest_registration_link', ['token' => $token]);
        $view = $this->pageLimit->accepts($request, null) && $this->tokenMemo->isUnknown($token) === false
            ? $this->getGuestRegistration->byToken($token)
            : null;

        if (
            $view === null
            || $view->isTheOrganisers
            || $view->state($this->clock->now()) !== 'registered'
            || $this->isCompetitionPubliclyVisible->check($view->competitionId) === false
        ) {
            return ParticipantClaimController::withPrivateHeaders($this->redirect($url, $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND));
        }

        return ParticipantClaimController::withPrivateHeaders($this->window->answer(
            $request,
            $view->competitionId,
            strtolower($roundId),
            playerId: null,
            guestRegistrationId: $view->id,
            participantId: $view->participantId,
            url: $this->generateUrl('guest_teammate', ['token' => $token, 'roundId' => $roundId]),
            backUrl: $url,
            csrfId: GuestRegistrationLinkController::CSRF_TOKEN_ID,
        ));
    }
}
