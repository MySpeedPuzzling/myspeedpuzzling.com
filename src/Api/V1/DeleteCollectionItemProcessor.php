<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Message\RemoveCollectionItem;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSharedCollection;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<DeleteCollectionItemInput, void>
 */
final readonly class DeleteCollectionItemProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private CollectionItemRepository $collectionItemRepository,
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * @param DeleteCollectionItemInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        $playerId = $user->getPlayer()->id->toString();

        /** @var string $collectionId */
        $collectionId = $uriVariables['collectionId'];

        /** @var string $itemId */
        $itemId = $uriVariables['itemId'];

        // Validate here so an invalid/unknown id surfaces as 404 instead of a wrapped 500 from the handler
        $item = $this->collectionItemRepository->get($itemId);

        $dbCollectionId = $collectionId === 'default' ? null : $collectionId;

        if ($item->collection?->id->toString() !== $dbCollectionId) {
            throw new CollectionItemNotFound();
        }

        if ($item->player->id->toString() !== $playerId) {
            $this->removeFromShared($item, $playerId);

            return;
        }

        $this->messageBus->dispatch(
            new RemoveCollectionItem(
                collectionItemId: $itemId,
                playerId: $playerId,
            ),
        );
    }

    /**
     * Somebody else's collection: 403 when it is not shared with the token's player or their level does not allow it, 409
     * when only the owner can remove the puzzle. One the owner has under Done is "not found", like one that is not there.
     */
    private function removeFromShared(CollectionItem $item, string $playerId): void
    {
        $level = $item->collection !== null ? $this->collectionAccess->levelNow($item->collection->id->toString(), $playerId) : null;

        if ($item->collection === null || $level === null) {
            throw new AccessDeniedHttpException('You can only delete your own collection items.');
        }

        if ($item->isOpen() === false) {
            throw new CollectionItemNotFound();
        }

        $this->messageBus->dispatch(new RemovePuzzleFromSharedCollection(
            playerId: $playerId,
            collectionId: $item->collection->id->toString(),
            puzzleId: $item->puzzle->id->toString(),
        ));
    }
}
