<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Services\Api\PuzzleResponseFactory;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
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

        if ($dbCollectionId !== null) {
            $collection = $this->collectionRepository->get($dbCollectionId);

            if ($collection->player->id->toString() !== $playerId) {
                throw new CollectionNotFound();
            }

            $profile = $this->getPlayerProfile->byId($playerId);

            if ($profile->activeMembership === false) {
                throw new AccessDeniedHttpException('Active membership is required to add items to custom collections.');
            }
        }

        $this->messageBus->dispatch(
            new AddPuzzleToCollection(
                playerId: $playerId,
                puzzleId: $data->puzzleId,
                collectionId: $dbCollectionId,
                comment: $data->comment,
            ),
        );

        $item = $this->getCollectionItems->getByPuzzleIdAndPlayerId($data->puzzleId, $playerId, $dbCollectionId);

        if ($item === null) {
            throw new \RuntimeException('Collection item was not found after adding it to the collection.');
        }

        // The created item has the same shape as an item of GET /me/collections/{id}/items
        $insights = $this->puzzleResponseFactory->insightsFor([$item->puzzleId], solvesOfPlayerId: $playerId, includePrediction: true);

        return new CollectionItemResponse(
            collectionItemId: $item->collectionItemId,
            puzzleId: $item->puzzleId,
            puzzleName: $item->puzzleName,
            manufacturerName: $item->manufacturerName,
            piecesCount: $item->piecesCount,
            image: $item->image,
            comment: $item->comment,
            addedAt: $item->addedAt->format('c'),
            copies: $item->copies,
            statistics: $insights->statistics($item->puzzleId),
            difficulty: $insights->difficulty($item->puzzleId),
            prediction: $insights->prediction($item->puzzleId),
            solves: $insights->solves($item->puzzleId),
        );
    }
}
