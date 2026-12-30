<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Only a puzzle", kept for the player alone (docs/features/data-import/unlisted-puzzles.md "Added by hand"): an unlisted
 * puzzle with what the player typed and, when they gave one, its private picture. Nothing of it goes into the catalogue.
 *
 * What is typed here is nobody else's business: GenericObjectSerializer keeps it out of Sentry.
 */
readonly final class AddUnlistedPuzzle
{
    /**
     * @param list<string> $eans
     * @param list<string> $brandCodes
     * @param null|UnlistedCollectionPlace $place null: on "Unlisted puzzles" only
     */
    public function __construct(
        public UuidInterface $unlistedPuzzleId,
        public string $playerId,
        public string $name,
        public null|int $piecesCount = null,
        public null|string $brandText = null,
        public null|UploadedFile $picture = null,
        public null|UploadedImageMetadata $browserMetadata = null,
        public array $eans = [],
        public array $brandCodes = [],
        public null|UnlistedCollectionPlace $place = null,
    ) {
    }
}
