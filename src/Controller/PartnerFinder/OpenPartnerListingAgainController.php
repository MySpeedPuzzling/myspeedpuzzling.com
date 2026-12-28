<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PartnerFinder;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\OpenPartnerListingAgain;
use SpeedPuzzling\Web\Repository\PartnerListingRepository;
use SpeedPuzzling\Web\Services\PartnerFinder\PartnerFinderUrls;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Undo in the message after the player closed their listing (docs/features/undo.md). Somebody else's listing is a 404.
 */
final class OpenPartnerListingAgainController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PartnerListingRepository $partnerListingRepository,
        readonly private PartnerFinderUrls $partnerFinderUrls,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/partners/listing/{listingId}/open-again',
        name: 'partner_listing_open_again',
        requirements: ['listingId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $listingId, Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if (
            $viewer === null
            || UndoOffer::isFor($request, $viewer->playerId) === false
            || $this->isCsrfTokenValid(ClosePartnerListingController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
        ) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $competition = $this->partnerListingRepository->get($listingId)->competition;

        try {
            $this->messageBus->dispatch(new OpenPartnerListingAgain($listingId, $competition->id->toString(), $viewer->playerId));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $this->addFlash('success', $this->translator->trans('partner_finder.listing.flash_open_again'));

        return $this->redirect(
            ReturnUrl::tryFrom($request->request->getString('return'))->path ?? $this->partnerFinderUrls->finder($competition),
            Response::HTTP_SEE_OTHER,
        );
    }
}
