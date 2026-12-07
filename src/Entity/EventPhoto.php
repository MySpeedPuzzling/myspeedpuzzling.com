<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * A photo uploaded to an event's Photos page (docs/features/galleries.md §2.2) - it belongs to the event, not to a
 * result, so it has its own row and path (EventPhotoLimits: no player id in it). Exactly one uploader column is set:
 * - `community`: `community_uploader_id` (CASCADE - a community photo never outlives its uploader; DeletePlayerHandler
 *   deletes the rows and their objects first, the prune catches a missed object);
 * - `official`: `official_uploader_id` (SET NULL - an audit trail only: official photos carry no player credit and
 *   stay with the event when the organiser deletes their account).
 *
 * `held_for_reveal`: uploaded while a round of the event kept a puzzle's picture back (EventPhotosHold) - seen by the
 * organiser team and the uploader only while that still holds (§3.3, D16).
 */
#[Entity]
#[Index(columns: ['competition_id', 'kind', 'created_at'])]
#[Index(columns: ['community_uploader_id'])]
#[Index(columns: ['official_uploader_id'])]
class EventPhoto
{
    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|Player $communityUploader = null;

    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $officialUploader = null;

    /** @var null|array<mixed> */
    #[Immutable]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $uploadMetadata;

    /** The official photos' order (renumbered 1..n by the organiser); community photos go by `created_at` */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, nullable: true)]
    public null|int $sort = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $hiddenAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $hiddenBy = null;

    /** The uploader deleted it while a pending report names it: gone for everyone, the object kept as evidence */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $removedByUploaderAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[Column(type: Types::STRING, length: 20, enumType: EventPhotoKind::class)]
        public EventPhotoKind $kind,
        Player $uploader,
        #[Immutable]
        #[Column(type: Types::STRING, length: 255, unique: true)]
        public string $path,
        null|UploadedImageMetadata $uploadMetadata,
        /** When the uploader ticked "I may publish these photos" (§4.4) - evidence kept with the row */
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $rightsConfirmedAt,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[Column(type: Types::BOOLEAN, options: ['default' => false])]
        public bool $heldForReveal = false,
        null|int $sort = null,
    ) {
        if (EventPhotoLimits::isEventPhotoPath($path) === false || str_starts_with($path, 'competitions/' . strtolower($competition->id->toString()) . '/') === false) {
            throw new \InvalidArgumentException('An event photo is stored under its own event\'s photo directory.');
        }

        if ($kind === EventPhotoKind::Community) {
            $this->communityUploader = $uploader;
        } else {
            $this->officialUploader = $uploader;
            $this->sort = $sort;
        }

        $this->uploadMetadata = $uploadMetadata?->toArray();
    }

    public function hideFromEvent(Player $organiser, DateTimeImmutable $now): void
    {
        if ($this->kind !== EventPhotoKind::Community) {
            throw new \LogicException('Only community photos are hidden - official ones are removed by the team.');
        }

        $this->hiddenAt = $now;
        $this->hiddenBy = $organiser;
    }

    public function showOnEventAgain(): void
    {
        $this->hiddenAt = null;
        $this->hiddenBy = null;
    }

    public function moveTo(int $sort): void
    {
        if ($this->kind !== EventPhotoKind::Official) {
            throw new \LogicException('Only official photos are arranged - community photos go by their time.');
        }

        $this->sort = $sort;
    }

    public function removedByUploaderPendingReport(DateTimeImmutable $now): void
    {
        $this->removedByUploaderAt ??= $now;
    }

    public function uploadMetadata(): null|UploadedImageMetadata
    {
        return UploadedImageMetadata::fromArray($this->uploadMetadata);
    }
}
