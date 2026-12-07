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
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;

/**
 * A player's "Report" on a profile, a result or a marketplace listing (docs/features/content-reports.md).
 *
 * No foreign key to the reported thing: a listing goes when it is sold, a result can be deleted - the admin still needs
 * to see what was reported, so the report keeps a plain-text copy of it (`contentSnapshot`) taken when it was sent.
 */
#[Entity]
#[Index(columns: ['status'])]
#[Index(columns: ['reported_at'])]
#[Index(columns: ['reporter_id', 'subject_type', 'subject_id'])]
class ContentReport
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $resolvedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true)]
    public null|Player $resolvedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $adminNote = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::STRING, length: 20, enumType: ReportedContentType::class)]
        public ReportedContentType $subjectType,
        #[Immutable]
        #[Column(type: Types::STRING, length: 36)]
        public string $subjectId,
        // Whose content it is - null once that account is deleted (DeletePlayerHandler), or for a result nobody tracked
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $reportedPlayer,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $reporter,
        #[Immutable]
        #[Column(type: Types::STRING, length: 30, enumType: ContentReportReason::class)]
        public ContentReportReason $reason,
        #[Immutable]
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $details,
        #[Immutable]
        #[Column(type: Types::TEXT)]
        public string $contentSnapshot,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, enumType: ReportStatus::class)]
        public ReportStatus $status,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $reportedAt,
        // "Report photo" in the photo viewer (docs/features/result-photos.md §5): the stored path of the photo of the
        // result that was reported, as it was then - the result's photos can be rearranged later
        #[Immutable]
        #[Column(type: Types::STRING, length: 255, nullable: true)]
        public null|string $photoPath = null,
    ) {
    }

    public function resolve(Player $admin, ReportStatus $status, null|string $note, DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->resolvedAt = $now;
        $this->resolvedBy = $admin;
        $this->adminNote = $note;
    }
}
