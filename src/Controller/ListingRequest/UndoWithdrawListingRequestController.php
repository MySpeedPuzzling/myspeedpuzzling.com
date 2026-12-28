<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ListingRequest;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\PutListingRequestBack;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Undo in the message after a request without an answer was withdrawn (docs/features/undo.md).
 */
final class UndoWithdrawListingRequestController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/sell-swap-requests/{requestId}/withdraw/undo',
        name: 'listing_request_withdraw_undo',
        requirements: ['requestId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $requestId, Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if (
            $viewer === null
            || UndoOffer::isFor($request, $viewer->playerId) === false
            || $this->isCsrfTokenValid(SendListingRequestsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
        ) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        try {
            $this->messageBus->dispatch(new PutListingRequestBack(
                $requestId,
                $viewer->playerId,
                array_values(array_filter($request->request->all('items'), is_string(...))),
            ));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $this->addFlash('success', $this->translator->trans('listing_request.flash.open_again'));

        return $this->redirectToRoute('listing_request_detail', ['requestId' => $requestId], Response::HTTP_SEE_OTHER);
    }
}
