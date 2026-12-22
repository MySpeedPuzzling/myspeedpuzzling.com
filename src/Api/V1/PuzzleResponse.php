<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

/**
 * The puzzle card: catalog list item and the base of the puzzle detail.
 *
 * The three trailing insight objects are always present in the JSON: null
 * means "not available to this token" (difficulty: not a member / machine
 * token; prediction: not a member, opted out, machine token or no results:read;
 * solves: machine token or no results:read), never an error - one client code
 * path works for every kind of token. See docs/features/api/README.md, Puzzles.
 */
final class PuzzleResponse
{
    /**
     * @param null|string $alternativeName one of the other names, kept for existing clients: the first Czech one, else the first
     * @param list<PuzzleNameResponse> $alternativeNames every other name of the puzzle (the titles of its other boxes), in order
     * @param list<PuzzleArtistResponse> $artists the artists of its picture in order (added 2026-12; empty for none and for a secret puzzle)
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $alternativeName,
        public array $alternativeNames,
        public PuzzleManufacturerResponse $manufacturer,
        public int $piecesCount,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $image,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $imageUrl,
        public null|string $ean,
        public null|string $identificationNumber,
        public bool $isAvailable,
        public bool $isApproved,
        public PuzzleStatisticsResponse $statistics,
        public null|PuzzleDifficultyResponse $difficulty,
        public null|TimePredictionResponse $prediction,
        public null|PlayerSolvesResponse $solves,
        public array $artists = [],
    ) {
    }
}
