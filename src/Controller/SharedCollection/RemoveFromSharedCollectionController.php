<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SharedCollection;

use SpeedPuzzling\Web\Exceptions\CollectionChangeNotAllowed;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OnlyOwnerRemovesPuzzle;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSharedCollection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPuzzlesOnSharedCollection;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * A chosen person takes a puzzle off a collection shared with them - RemovePuzzleFromSharedCollectionHandler decides. The
 * adding page and the puzzle's window (`row`) get their one button back, the collection's page loses the card.
 */
final class RemoveFromSharedCollectionController extends AbstractController
{
    public function __construct(
        private readonly CollectionRepository $collectionRepository,
        private readonly GetCollectionItems $getCollectionItems,
        private readonly GetPuzzlesOnSharedCollection $getPuzzlesOnSharedCollection,
        private readonly CollectionAccess $collectionAccess,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/shared-collection/{collectionId}/remove',
        name: 'shared_collection_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        if ($this->isCsrfTokenValid(AddToSharedCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $puzzleId = strtolower($request->request->getString('puzzleId'));
        $refusal = null;

        try {
            $this->messageBus->dispatch(new RemovePuzzleFromSharedCollection($player->playerId, $collectionId, $puzzleId));
        } catch (CollectionNotFound | CollectionChangeNotAllowed) {
            $refusal = $this->translator->trans('shared_collection.not_allowed');
        } catch (OnlyOwnerRemovesPuzzle) {
            // Thrown only to somebody who sees the collection, so its owner is no secret to them - the holder of an
            // organization's collection is, outside its team (organization-collections.md O13)
            $collection = $this->collectionRepository->get($collectionId);
            $organization = $collection->organization;
            $refusal = $organization === null || $this->collectionAccess->isTeam($organization->id->toString())
                ? $this->translator->trans('shared_collection.only_owner_removes', ['%name%' => PlayerDisplayName::of($collection->player->name, $collection->player->code)])
                : $this->translator->trans('shared_collection.only_team_removes', ['%organization%' => $organization->name]);
        }

        $status = $refusal !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            if ($request->request->getBoolean('row')) {
                return $this->render('shared_collection/_row_stream.html.twig', [
                    'collection_id' => $collectionId,
                    'puzzle_id' => $puzzleId,
                    'on_list' => null,
                    'added_count' => $refusal === null ? $this->getPuzzlesOnSharedCollection->countAddedBy($player->playerId, $collectionId) : null,
                    'refusal' => $refusal,
                    'search' => '',
                ], new Response(status: $status));
            }

            return $this->render('shared_collection/_removed_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'remaining_count' => $refusal === null
                    ? $this->getCollectionItems->countByCollectionAndPlayer($collectionId, $this->collectionRepository->get($collectionId)->player->id->toString())
                    : null,
                'refusal' => $refusal,
            ], new Response(status: $status));
        }

        $this->addFlash($refusal !== null ? 'warning' : 'success', $refusal ?? $this->translator->trans('event_collection.removed'));

        return $request->request->getBoolean('row')
            ? $this->redirectToRoute('shared_collection_add', ['collectionId' => $collectionId], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('collection_detail', ['collectionId' => $collectionId], Response::HTTP_SEE_OTHER);
    }
}
