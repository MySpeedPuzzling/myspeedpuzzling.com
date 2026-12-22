<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A team member records that a club loan came back (organization-collections.md O7) - the same message as a player's own
 * return; ReturnLentPuzzleHandler lets the organization's team and the collection's librarians record it.
 */
final class OrganizationCollectionReturnController extends AbstractController
{
    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/vraceno/{lentPuzzleId}',
            'en' => '/en/collection/{collectionId}/returned/{lentPuzzleId}',
            'es' => '/es/coleccion/{collectionId}/devuelto/{lentPuzzleId}',
            'ja' => '/ja/collection/{collectionId}/returned/{lentPuzzleId}',
            'fr' => '/fr/collection/{collectionId}/rendu/{lentPuzzleId}',
            'de' => '/de/sammlung/{collectionId}/zurueck/{lentPuzzleId}',
        ],
        name: 'organization_collection_return',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $lentPuzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);

        if ($player === null || $collection->organization === null) {
            throw new CollectionNotFound();
        }

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        try {
            // The handler checks the team and the librarians afresh
            $this->messageBus->dispatch(new ReturnLentPuzzle(lentPuzzleId: $lentPuzzleId, actingPlayerId: $player->playerId));
            $this->addFlash('success', $this->translator->trans('organization_collection.lend.returned_flash', ['%organization%' => $collection->organization->name]));
        } catch (LentPuzzleNotFound) {
            $this->addFlash('warning', $this->translator->trans('lend_borrow.flash.no_longer_available'));
        }

        return $this->redirectToRoute('collection_detail', ['collectionId' => $collection->id->toString()]);
    }
}
