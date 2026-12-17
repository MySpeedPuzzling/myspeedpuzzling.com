<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Message\MarkCollectionItemDone;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Services\DoneItemResponder;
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
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Mark as done" in the card's menu on the owner's To do list (docs/features/collections/types-and-look.md "Done (To do,
 * Ordered)"). The owner's own list - no membership asked: a lapsed member still has it.
 */
final class MarkCollectionItemDoneController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionItemRepository $collectionItemRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private DoneItemResponder $doneItemResponder,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/polozka/{itemId}/hotovo',
            'en' => '/en/collections/item/{itemId}/done',
            'es' => '/es/colecciones/elemento/{itemId}/hecho',
            'ja' => '/ja/collections/item/{itemId}/done',
            'fr' => '/fr/collections/element/{itemId}/fait',
            'de' => '/de/sammlungen/eintrag/{itemId}/erledigt',
        ],
        name: 'collection_item_done',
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

        $this->messageBus->dispatch(new MarkCollectionItemDone($itemId, $player->playerId));

        $item = $this->collectionItemRepository->get($itemId);
        assert($item->collection !== null);
        $message = $this->translator->trans('collections.done.marked');

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->doneItemResponder->finished($item->collection, $item->puzzle->id->toString(), $message);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('collection_detail', ['collectionId' => $item->collection->id->toString()], Response::HTTP_SEE_OTHER);
    }
}
