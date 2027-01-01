<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantClaim;

use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\DeclineTeamPlace;
use SpeedPuzzling\Web\Query\GetParticipantClaimPage;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\ParticipantLinking\ClaimPageLimit;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Yes, I'm not playing" on the page of a personal link: the place in the captain's pair or team is free again (registration.md "One
 * person registers the whole pair or team"). Needs no account; somebody who took the place cannot be taken off by it.
 */
final class ParticipantClaimNotPlayingController extends AbstractController
{
    public function __construct(
        private readonly GetParticipantClaimPage $getParticipantClaimPage,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ClaimPageLimit $claimPageLimit,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/claim/{token}/not-playing',
        name: 'participant_claim_not_playing',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $token): Response
    {
        $viewerPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $pageUrl = $this->generateUrl('participant_claim', ['token' => $token]);

        if ($this->claimPageLimit->accepts($request, $viewerPlayerId) === false) {
            return $this->to($pageUrl, 'warning', 'participant_claim_link.flash.too_many');
        }

        if ($this->isCsrfTokenValid(ParticipantClaimController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->to($pageUrl, 'warning', 'participant_linking.flash.form_expired');
        }

        $page = $this->getParticipantClaimPage->byToken($token, $viewerPlayerId);

        if ($page === null || $page->removed || $page->publiclyVisible === false) {
            // The page says why
            return ParticipantClaimController::withPrivateHeaders($this->redirect($pageUrl, Response::HTTP_SEE_OTHER));
        }

        try {
            $this->messageBus->dispatch(new DeclineTeamPlace($page->competitionId, $token));
        } catch (WholeTeamRefused $refused) {
            return $this->to($pageUrl, 'warning', $refused->refusal->message());
        }

        $this->sheetLiveUpdates->changedAfterResponse($page->competitionId);

        return $this->to($this->competitionDetailUrl->of($page->competitionId), 'success', 'whole_team.done.not_playing');
    }

    private function to(string $url, string $type, string $message): Response
    {
        $this->addFlash($type, $this->translator->trans($message));

        return ParticipantClaimController::withPrivateHeaders($this->redirect($url, Response::HTTP_SEE_OTHER));
    }
}
