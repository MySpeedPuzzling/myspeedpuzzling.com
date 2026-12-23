<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\AddPuzzleToSharedCollection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;
use SpeedPuzzling\Web\Services\Api\PuzzleResponseFactory;
use SpeedPuzzling\Web\Services\WhoAddedPuzzles;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<AddCollectionItemInput, CollectionItemResponse>
 */
final readonly class AddCollectionItemProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private GetPlayerProfile $getPlayerProfile,
        private GetCollectionItems $getCollectionItems,
        private CollectionRepository $collectionRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleResponseFactory $puzzleResponseFactory,
        private WhoAddedPuzzles $whoAddedPuzzles,
        private ApiImageUrl $imageUrl,
    ) {
    }

    /**
     * @param AddCollectionItemInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CollectionItemResponse
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        $playerId = $user->getPlayer()->id->toString();

        /** @var string $collectionId */
        $collectionId = $uriVariables['collectionId'];
        $dbCollectionId = $collectionId === 'default' ? null : $collectionId;

        // Validate here so an invalid/unknown id surfaces as 404 instead of a wrapped 500 from the handler
        $this->puzzleRepository->get($data->puzzleId);

        // Whose list it goes on: their own, or - for a chosen person with that right - somebody else's
        $ownerId = $playerId;
        $organizationId = null;

        if ($dbCollectionId !== null) {
            $collection = $this->collectionRepository->get($dbCollectionId);
            $ownerId = $collection->player->id->toString();
            $organizationId = $collection->organization?->id->toString();
        }

        if ($dbCollectionId !== null && $ownerId !== $playerId) {
            if ($data->comment !== null && $data->comment !== '') {
                throw new UnprocessableEntityHttpException('Only the owner of a collection writes comments on its puzzles.');
            }

            // Not shared with the token's player = not found, like an unknown one; shared, but only to see = 403
            $this->messageBus->dispatch(new AddPuzzleToSharedCollection($playerId, $dbCollectionId, $data->puzzleId));
        } else {
            if ($dbCollectionId !== null && $this->getPlayerProfile->byId($playerId)->activeMembership === false) {
                throw new AccessDeniedHttpException('Active membership is required to add items to custom collections.');
            }

            $this->messageBus->dispatch(
                new AddPuzzleToCollection(
                    playerId: $playerId,
                    puzzleId: $data->puzzleId,
                    collectionId: $dbCollectionId,
                    comment: $data->comment,
                ),
            );
        }

        $item = $this->getCollectionItems->getByPuzzleIdAndPlayerId($data->puzzleId, $ownerId, $dbCollectionId);

        if ($item === null) {
            throw new \RuntimeException('Collection item was not found after adding it to the collection.');
        }

        // The created item has the same shape as an item of GET /me/collections/{id}/items (/players/{owner}/… for somebody else's)
        // An organization's collection never tells who holds it: their solves are nobody's business here (O13)
        $solvesOf = $organizationId !== null && $ownerId !== $playerId ? null : $ownerId;
        $insights = $this->puzzleResponseFactory->insightsFor([$item->puzzleId], solvesOfPlayerId: $solvesOf, includePrediction: true);
        $whoAdded = $dbCollectionId !== null && $ownerId !== $playerId
            ? $this->whoAddedPuzzles->on([$item], $ownerId, $dbCollectionId, CollectionVisibility::Shared, organizationId: $organizationId)
            : [];

        return new CollectionItemResponse(
            collectionItemId: $item->collectionItemId,
            puzzleId: $item->puzzleId,
            puzzleName: $item->puzzleName,
            manufacturerName: $item->manufacturerName,
            piecesCount: $item->piecesCount,
            image: $item->image,
            imageUrl: $this->imageUrl->ofPuzzle($item->image),
            comment: $item->comment,
            addedAt: $item->addedAt->format('c'),
            copies: $item->copies,
            statistics: $insights->statistics($item->puzzleId),
            difficulty: $insights->difficulty($item->puzzleId),
            prediction: $insights->prediction($item->puzzleId),
            solves: $insights->solves($item->puzzleId),
            addedBy: CollectionItemAddedByResponse::of($whoAdded[$item->collectionItemId] ?? null),
        );
    }
}
