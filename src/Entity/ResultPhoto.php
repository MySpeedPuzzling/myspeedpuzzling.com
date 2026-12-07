<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * Photo 2-5 of a result (docs/features/result-photos.md §2). Photo 1, the cover, stays where it always was
 * (`puzzle_solving_time.finished_puzzle_photo`) - this table holds only the others, so the hot table gets no column.
 *
 * The file was optimised and stripped exactly like the cover (ImageOptimizer: no GPS, no serials), and `uploadMetadata`
 * is the same privacy-safe summary the cover keeps (UploadedImageMetadata). Goes with the result (the foreign key
 * cascades); the stored object lives under the tracker's `players/<id>/` prefix like the cover, so deleting the account
 * deletes it (DeletePlayerStoredFilesHandler - GetStoredFileReferences knows this table).
 */
#[Entity]
class ResultPhoto
{
    // Photo 1 is the cover on the result itself
    public const int FIRST_POSITION = 2;
    public const int MAX_PHOTOS = 5;

    /** @var null|array<mixed> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $uploadMetadata;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleSolvingTime $puzzleSolvingTime,
        #[Immutable]
        #[Column]
        public string $path,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        null|UploadedImageMetadata $uploadMetadata,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
        $this->uploadMetadata = $uploadMetadata?->toArray();
    }

    /**
     * The player put the photos in another order (or one before it was removed, or made the cover)
     */
    public function moveTo(int $position): void
    {
        $this->position = $position;
    }

    /**
     * The result went to another member when the uploader deleted their account (PuzzleSolvingTime::transferOwnership()):
     * the photo stays for the others, what its file told about the deleted player's device does not
     */
    public function forgetUploadMetadata(): void
    {
        $this->uploadMetadata = null;
    }

    public function uploadMetadata(): null|UploadedImageMetadata
    {
        return UploadedImageMetadata::fromArray($this->uploadMetadata);
    }
}
