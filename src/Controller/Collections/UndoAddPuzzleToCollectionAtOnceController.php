<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;
use SpeedPuzzling\Web\Message\UndoPuzzleAddedToCollection;
use SpeedPuzzling\Web\Services\PuzzleTogglesResponder;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Undo" of AddPuzzleToCollectionAtOnceController.
 */
final class UndoAddPuzzleToCollectionAtOnceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private PuzzleTogglesResponder $responder,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{puzzleId}/pridat-hned/zpet',
            'en' => '/en/collections/{puzzleId}/add-at-once/undo',
            'es' => '/es/colecciones/{puzzleId}/agregar-ahora/deshacer',
            'ja' => '/ja/collections/{puzzleId}/add-at-once/undo',
            'fr' => '/fr/collections/{puzzleId}/ajouter-de-suite/annuler',
            'de' => '/de/sammlungen/{puzzleId}/sofort-hinzufuegen/rueckgaengig',
        ],
        name: 'collection_add_at_once_undo',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $this->secretPuzzleAccess->assertWritableByViewer($puzzleId);

        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        if (UndoOffer::isFor($request, $player->playerId) === false) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        try {
            $this->messageBus->dispatch(new UndoPuzzleAddedToCollection(
                playerId: $player->playerId,
                puzzleId: $puzzleId,
                collectionItemId: $request->request->getString('itemId'),
                awaitedItemIds: array_values(array_filter(
                    $request->request->all('awaited'),
                    static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id),
                )),
                wishedAt: UndoneAt::tryFrom($request->request->getString('wishedAt')),
                wishListItemId: $request->request->getString('wishId'),
            ));
        } catch (CollectionItemHoldsMore) {
            return $this->responder->answer($request, $player->playerId, $puzzleId, $this->translator->trans('puzzle_toggles.kept'), 'warning');
        }

        return $this->responder->answer($request, $player->playerId, $puzzleId);
    }
}
