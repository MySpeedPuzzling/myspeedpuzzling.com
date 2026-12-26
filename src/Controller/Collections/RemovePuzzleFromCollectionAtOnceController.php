<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;
use SpeedPuzzling\Web\Message\RemoveCollectionItemAtOnce;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Results\PuzzleCollectionOverview;
use SpeedPuzzling\Web\Services\CollectionRemovalResponder;
use SpeedPuzzling\Web\Services\PuzzleTogglesResponder;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * One tap on the puzzle page's "In collection" or on "Remove from X" in a ⋯ list: out without a question, with Undo - only
 * while nothing is lost with it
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
        readonly private CollectionRemovalResponder $removalResponder,
        readonly private RemovalWords $words,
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

        // A line "Remove from X" of a ⋯ list names its list, the puzzle page's switch means the one there is
        $fromItsLine = $request->request->has('collectionId');
        $collectionId = $request->request->getString('collectionId');
        $collectionId = in_array($collectionId, ['', Collection::SYSTEM_ID], true) ? null : $collectionId;

        $item = $fromItsLine
            ? $this->getPuzzleCollections->onList($player->playerId, $puzzleId, $collectionId)
            : array_find(
                $this->getPuzzleCollections->byPlayerAndPuzzle($player->playerId, $puzzleId),
                static fn (PuzzleCollectionOverview $item): bool => $item->isOwned,
            );

        // The page is older than what is stored (another tab): it is only drawn as it is now
        if ($item === null) {
            return $fromItsLine
                ? $this->answerItsLine($request, $player->playerId, $puzzleId, $collectionId, $this->words->leftCollection($puzzleId, null, wasThere: false))
                : $this->responder->answer($request, $player->playerId, $puzzleId);
        }

        try {
            $this->messageBus->dispatch(new RemoveCollectionItemAtOnce(
                playerId: $player->playerId,
                puzzleId: $puzzleId,
                collectionItemId: $item->collectionItemId,
                fromItsLine: $fromItsLine,
            ));
        } catch (CollectionItemHoldsMore) {
            // The line that is drawn now asks, and names what goes too
            return $fromItsLine
                ? $this->answerItsLine($request, $player->playerId, $puzzleId, $collectionId, $this->translator->trans('removal.changed_since'), 'warning')
                : $this->responder->answer($request, $player->playerId, $puzzleId, $this->translator->trans('puzzle_toggles.kept'), 'warning');
        }

        $message = $this->words->leftCollection($puzzleId, $item->storedCollectionName(), wasThere: true);
        $undo = new UndoOffer(
            $this->generateUrl('collection_remove_at_once_undo', ['puzzleId' => $puzzleId]),
            $player->playerId,
            [
                'itemId' => $item->collectionItemId,
                'collectionId' => $item->collectionId ?? '',
                'addedAt' => $item->addedAt->format(UndoneAt::FORMAT),
                'openSince' => $item->openSince?->format(UndoneAt::FORMAT) ?? '',
                ...($fromItsLine ? [
                    'context' => $request->request->getString('context', 'detail'),
                    'currentCollectionId' => $request->request->getString('currentCollectionId'),
                ] : []),
            ],
            toggle: $fromItsLine ? null : 'collection',
        );

        return $fromItsLine
            ? $this->answerItsLine($request, $player->playerId, $puzzleId, $collectionId, $message, undo: $undo)
            : $this->responder->answer($request, $player->playerId, $puzzleId, $message, undo: $undo);
    }

    private function answerItsLine(
        Request $request,
        string $playerId,
        string $puzzleId,
        null|string $collectionId,
        string $message,
        string $type = 'success',
        null|UndoOffer $undo = null,
    ): Response {
        if ($request->getPreferredFormat() !== TurboBundle::STREAM_FORMAT) {
            $this->addFlash($type, $message);

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId], Response::HTTP_SEE_OTHER);
        }

        return $this->removalResponder->answer($request, $playerId, $puzzleId, $collectionId, $message, $type, $undo);
    }
}
