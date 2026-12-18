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
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineMessageReportAnswer;

/**
 * "Report" on somebody else's lounge message (docs/features/online-competitions/venue-parts.md §4 "Chat", "Reports and
 * the app stores"): the hosts see it on the moderation page and answer Delete / Keep / Remove the person. `text` is a
 * copy of the message as it was reported (the message may be deleted meanwhile). A signed-in reporter's report also
 * became a `content_report` at once (`contentReportId`); a guest's goes there when no host answered within a day
 * (`escalatedAt`, EscalateOnlineMessageReports). One per message and reporter. Goes with its message (30 days).
 */
#[Entity]
#[UniqueConstraint(name: 'online_message_report_once', columns: ['message_id', 'reporter_id'])]
class OnlineMessageReport
{
    #[Column(length: 16, nullable: true, enumType: OnlineMessageReportAnswer::class)]
    public null|OnlineMessageReportAnswer $answer = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answeredAt = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $answeredBy = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $escalatedAt = null;

    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $contentReportId = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineMessage $message,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $reporter,
        #[Immutable]
        #[Column(length: OnlineMessage::LOUNGE_MAX_TEXT_LENGTH)]
        public string $text,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $reportedAt,
    ) {
    }

    public function answer(OnlineMessageReportAnswer $answer, Player $host, DateTimeImmutable $now): void
    {
        $this->answer = $answer;
        $this->answeredAt = $now;
        $this->answeredBy = $host;
    }

    public function escalated(UuidInterface $contentReportId, DateTimeImmutable $now): void
    {
        $this->contentReportId = $contentReportId;
        $this->escalatedAt = $now;
    }
}
