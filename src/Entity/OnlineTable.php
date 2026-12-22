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

/**
 * A table of a lounge (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3"): its own video
 * meeting of at most 8 people (`table:{id}` - LiveVideoScope::table()), its own chat, open or "Knock first".
 * `scope` = the lounge's day (its hall). `number` = "Table 3", the n-th table of the day.
 *
 * When it closes is a rule of reading (LoungeTables): `closedAt` written, 2 minutes after `emptySince`, 30 s after a host's
 * "Call tables back" (`calledBackAt`), 5 minutes before a round of the event starts, or with the lounge. The rows are only
 * tidied after it (TidyOnlineTables). `name` is the opener's text (≤ 40 characters) - never sent to the video provider.
 * Written under LoungeLock only.
 */
#[Entity]
#[Index(name: 'online_table_scope', columns: ['scope'])]
#[Index(name: 'online_table_opened_at', columns: ['opened_at'])]
class OnlineTable
{
    public const int NAME_MAX = 40;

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
        #[Column(length: 120)]
        public string $scope,
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $number,
        #[Immutable]
        #[Column(length: self::NAME_MAX)]
        public string $name,
        #[Immutable]
        #[Column(options: ['default' => false])]
        public bool $knockFirst,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $openedAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $openedBy = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $emptySince = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $calledBackAt = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $closedAt = null,
    ) {
    }

    /**
     * The last person left (or nobody of the seats counts any more): it closes 2 minutes later unless somebody sits down
     */
    public function becameEmpty(DateTimeImmutable $at): void
    {
        $this->emptySince ??= $at;
    }

    public function somebodySat(): void
    {
        $this->emptySince = null;
    }

    /**
     * A host's "Call tables back": it closes 30 s later (a countdown on its pages); the first call counts
     */
    public function callBack(DateTimeImmutable $at): void
    {
        $this->calledBackAt ??= $at;
    }

    public function close(DateTimeImmutable $at): void
    {
        $this->closedAt ??= $at;
    }
}
