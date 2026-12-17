<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Message\OpenCollectionItemAgain;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Open again" in the owner's Done section: the puzzle is back on the list, in its place among the others - so the page
 * is loaded again rather than patched.
 */
final class OpenCollectionItemAgainController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionItemRepository $collectionItemRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/polozka/{itemId}/znovu',
            'en' => '/en/collections/item/{itemId}/open-again',
            'es' => '/es/colecciones/elemento/{itemId}/reabrir',
            'ja' => '/ja/collections/item/{itemId}/open-again',
            'fr' => '/fr/collections/element/{itemId}/rouvrir',
            'de' => '/de/sammlungen/eintrag/{itemId}/wieder-oeffnen',
        ],
        name: 'collection_item_open_again',
        requirements: ['itemId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $itemId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        if ($this->isCsrfTokenValid(PuzzleSelection::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $this->messageBus->dispatch(new OpenCollectionItemAgain($itemId, $player->playerId));

        $item = $this->collectionItemRepository->get($itemId);
        assert($item->collection !== null);

        $this->addFlash('success', $this->translator->trans('collections.done.opened'));

        return $this->redirectToRoute('collection_detail', ['collectionId' => $item->collection->id->toString()], Response::HTTP_SEE_OTHER);
    }
}
