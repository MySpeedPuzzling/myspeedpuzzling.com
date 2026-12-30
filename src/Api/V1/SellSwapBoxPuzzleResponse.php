<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

final class SellSwapBoxPuzzleResponse
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public null|string $manufacturerName,
        public int $piecesCount,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $imageUrl,
    ) {
    }
}
