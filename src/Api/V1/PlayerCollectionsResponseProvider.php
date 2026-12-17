<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\Api\PuzzleLibraryVisibility;

/**
 * Another player's custom collections: the public ones, and the ones shared with the token's player
 * ("Only people I choose", reported as "private" to anybody but the owner - PuzzleLibraryVisibility).
 *
 * @implements ProviderInterface<PlayerCollectionsResponse>
 */
final readonly class PlayerCollectionsResponseProvider implements ProviderInterface
{
    public function __construct(
        private GetPlayerCollections $getPlayerCollections,
        private GetPlayerProfile $getPlayerProfile,
        private PuzzleLibraryVisibility $libraryVisibility,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PlayerCollectionsResponse
    {
        /** @var string $playerId */
        $playerId = $uriVariables['playerId'];

        $profile = $this->getPlayerProfile->byId($playerId);

        if ($profile->isPrivate) {
            return new PlayerCollectionsResponse(
                playerId: $playerId,
                count: 0,
                collections: [],
            );
        }

        $collections = $this->getPlayerCollections->byPlayerIdForViewer($profile->playerId);

        $responses = array_map(
            fn($collection) => new CollectionResponse(
                collectionId: $collection->collectionId ?? 'default',
                name: $collection->name,
                description: $collection->description,
                visibility: $this->libraryVisibility->reportedCollectionVisibility($profile, $collection->visibility),
                collectionType: $collection->type,
                look: $collection->look(),
            ),
            $collections,
        );

        return new PlayerCollectionsResponse(
            playerId: $playerId,
            count: count($responses),
            collections: $responses,
        );
    }
}
