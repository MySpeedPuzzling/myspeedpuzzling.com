<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;
use SpeedPuzzling\Web\Message\RemoveCollectionItemAtOnce;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Results\PuzzleCollectionOverview;
use SpeedPuzzling\Web\Services\PuzzleTogglesResponder;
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
 * One tap on the puzzle page's "In collection": out without a question, with Undo - only while nothing is lost with it
 * (BareCollectionItem, decided by the handler). Everything else: collection_remove, which the page asks about first.
 */
final class RemovePuzzleFromCollectionAtOnceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleCollections $getPuzzleCollections,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private PuzzleTogglesResponder $responder,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{puzzleId}/odebrat-hned',
            'en' => '/en/collections/{puzzleId}/remove-at-once',
            'es' => '/es/colecciones/{puzzleId}/eliminar-ahora',
            'ja' => '/ja/collections/{puzzleId}/remove-at-once',
            'fr' => '/fr/collections/{puzzleId}/retirer-de-suite',
            'de' => '/de/sammlungen/{puzzleId}/sofort-entfernen',
        ],
        name: 'collection_remove_at_once',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $item = array_find(
            $this->getPuzzleCollections->byPlayerAndPuzzle($player->playerId, $puzzleId),
            static fn (PuzzleCollectionOverview $item): bool => $item->isOwned,
        );

        // The page is older than what is stored (another tab): the switch is only drawn off
        if ($item === null) {
            return $this->responder->answer($request, $player->playerId, $puzzleId);
        }

        try {
            $this->messageBus->dispatch(new RemoveCollectionItemAtOnce(
                playerId: $player->playerId,
                puzzleId: $puzzleId,
                collectionItemId: $item->collectionItemId,
            ));
        } catch (CollectionItemHoldsMore) {
            return $this->responder->answer($request, $player->playerId, $puzzleId, $this->translator->trans('puzzle_toggles.kept'), 'warning');
        }

        return $this->responder->answer(
            $request,
            $player->playerId,
            $puzzleId,
            $this->translator->trans('collections.flash.puzzle_removed'),
            undo: new UndoOffer(
                'collection',
                $this->generateUrl('collection_remove_at_once_undo', ['puzzleId' => $puzzleId]),
                [
                    'itemId' => $item->collectionItemId,
                    'collectionId' => $item->collectionId ?? '',
                    'addedAt' => $item->addedAt->format(UndoneAt::FORMAT),
                ],
            ),
        );
    }
}
