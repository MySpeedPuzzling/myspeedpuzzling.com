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
use SpeedPuzzling\Web\Services\WholeTeamPages;
use SpeedPuzzling\Web\Services\WholeTeamWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What somebody without an account does with their own pair or team, by their personal link (WholeTeamWindow)
 */
final class GuestWholeTeamController extends AbstractController
{
    public function __construct(
        private readonly GetGuestRegistration $getGuestRegistration,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly ClaimPageLimit $pageLimit,
        private readonly ClaimTokenMemo $tokenMemo,
        private readonly WholeTeamPages $pages,
        private readonly WholeTeamWindow $window,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/registrace/{token}/tym/{roundId}',
            'en' => '/en/registration/{token}/team/{roundId}',
            'es' => '/es/registration/{token}/team/{roundId}',
            'ja' => '/ja/registration/{token}/team/{roundId}',
            'fr' => '/fr/registration/{token}/team/{roundId}',
            'de' => '/de/registration/{token}/team/{roundId}',
        ],
        name: 'guest_registration_link_team',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $token, string $roundId, Request $request): Response
    {
        $view = $this->pageLimit->accepts($request, null) && $this->tokenMemo->isUnknown($token) === false
            ? $this->getGuestRegistration->byToken($token)
            : null;

        if (
            $view === null
            || $view->isTheOrganisers
            || $view->state($this->clock->now()) !== 'registered'
            || $this->isCompetitionPubliclyVisible->check($view->competitionId) === false
        ) {
            return ParticipantClaimController::withPrivateHeaders($this->redirectToRoute('guest_registration_link', ['token' => $token], $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND));
        }

        return ParticipantClaimController::withPrivateHeaders($this->window->answer($request, $this->pages->ofLink($view, $token), $roundId));
    }
}
