<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use SpeedPuzzling\Web\Results\PlayerConnection;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

/**
 * A player on the token owner's favorites or followers list. A private player
 * is masked as everywhere in the API - the website's "Secret puzzler #CODE".
 */
final class PlayerConnectionResponse
{
    public function __construct(
        public string $id,
        public null|string $name,
        public string $code,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $avatar,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $avatarUrl,
        public null|string $country,
        public bool $isPrivate,
        public bool $isMutual,
    ) {
    }

    public static function fromConnection(PlayerConnection $connection, ApiImageUrl $imageUrl): self
    {
        $avatar = $connection->isPrivate ? null : $connection->playerAvatar;

        return new self(
            id: $connection->playerId,
            name: $connection->isPrivate ? null : $connection->playerName,
            code: $connection->playerCode,
            avatar: $avatar,
            avatarUrl: $imageUrl->of($avatar),
            country: $connection->isPrivate ? null : $connection->playerCountry,
            isPrivate: $connection->isPrivateProfile,
            isMutual: $connection->isMutual,
        );
    }
}
