<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PairsAndTeams;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GuestLinkNotPossible;
use SpeedPuzzling\Web\Message\ClaimGuestPlace;
use SpeedPuzzling\Web\Query\GetGuestClaims;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Ask X to confirm": the claim goes to X as a notification (and a push); nothing changes until X says yes.
 */
final class ClaimGuestPlaceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGuestClaims $getGuestClaims,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/pairs-and-teams/find-me/{partnerId}/ask',
        name: 'guest_claim_ask',
        requirements: ['partnerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $partnerId): Response
    {
        if ($this->isCsrfTokenValid(PairsAndTeamsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $guestKey = $request->request->getString('guest');
        // The same gate as the page: a person blocked either way or private to the player is nobody here (404)
        $preview = $this->getGuestClaims->preview($player->playerId, $partnerId, $guestKey);

        try {
            $this->messageBus->dispatch(new ClaimGuestPlace(Uuid::uuid7(), $player->playerId, $partnerId, $guestKey));
            $this->addFlash('waiting', $this->translator->trans('pairs_and_teams.guest_claims.flash.asked', ['%player%' => $preview->partnerLabel]));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof GuestLinkNotPossible) {
                throw $exception;
            }

            $this->addFlash('danger', $this->translator->trans('pairs_and_teams.guest_claims.flash.not_possible'));

            return $this->redirectToRoute('guest_claim_preview', ['partnerId' => $partnerId, 'guest' => $guestKey]);
        }

        return $this->redirectToRoute('guest_claims');
    }
}
