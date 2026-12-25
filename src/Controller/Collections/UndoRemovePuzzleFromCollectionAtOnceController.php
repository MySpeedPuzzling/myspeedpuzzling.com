<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\PutCollectionItemBack;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Services\CollectionRemovalResponder;
use SpeedPuzzling\Web\Services\PuzzleTogglesResponder;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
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
 * "Undo" of RemovePuzzleFromCollectionAtOnceController.
 */
final class UndoRemovePuzzleFromCollectionAtOnceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private PuzzleTogglesResponder $responder,
        readonly private CollectionRemovalResponder $removalResponder,
        readonly private GetPuzzleCollections $getPuzzleCollections,
        readonly private RemovalWords $words,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{puzzleId}/odebrat-hned/zpet',
            'en' => '/en/collections/{puzzleId}/remove-at-once/undo',
            'es' => '/es/colecciones/{puzzleId}/eliminar-ahora/deshacer',
            'ja' => '/ja/collections/{puzzleId}/remove-at-once/undo',
            'fr' => '/fr/collections/{puzzleId}/retirer-de-suite/annuler',
            'de' => '/de/sammlungen/{puzzleId}/sofort-entfernen/rueckgaengig',
        ],
        name: 'collection_remove_at_once_undo',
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

        $itemId = $request->request->getString('itemId');
        $collectionId = $request->request->getString('collectionId');
        $collectionId = $collectionId === '' ? null : $collectionId;
        // From a ⋯ list, which is drawn anew by its page
        $fromItsLine = $request->request->has('context') && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT;

        try {
            $this->messageBus->dispatch(new PutCollectionItemBack(
                playerId: $player->playerId,
                puzzleId: $puzzleId,
                collectionItemId: $itemId,
                collectionId: $collectionId,
                addedAt: UndoneAt::tryFrom($request->request->getString('addedAt')) ?? $this->clock->now(),
                openSince: UndoneAt::tryFrom($request->request->getString('openSince')),
            ));
        } catch (CollectionNotFound) {
            $gone = $this->translator->trans('collections.flash.collection_unavailable');

            return $fromItsLine
                ? $this->removalResponder->answer($request, $player->playerId, $puzzleId, $collectionId, $gone, 'warning')
                : $this->responder->answer($request, $player->playerId, $puzzleId, $gone, 'warning');
        }

        if ($fromItsLine === false) {
            return $this->responder->answer($request, $player->playerId, $puzzleId);
        }

        $item = $this->getPuzzleCollections->onList($player->playerId, $puzzleId, $collectionId);

        return $this->removalResponder->answer(
            $request,
            $player->playerId,
            $puzzleId,
            $collectionId,
            $this->words->backInCollection($puzzleId, $item?->storedCollectionName()),
            backAsItemId: $itemId,
        );
    }
}
