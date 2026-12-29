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
use SpeedPuzzling\Web\Value\OnlineGiveawayPool;

/**
 * A giveaway of an event (docs/features/online-competitions/venue-parts.md §6 "Part I - giveaways"): its title, who can
 * win (`pool`, `excludedParticipantIds` = single names a host took out), whether somebody who already won in the event
 * may win here too (`repeatWinners`, off by default), whether people who only solved offline may win (`includeOffline`,
 * off by default - OnlineGiveawayPoolRule). Its prizes are OnlineGiveawayPrize, its draws OnlineGiveawayWinner.
 *
 * Kept with the event (deleted with it): the draws are the audit, so a giveaway that drew is never deleted - "Remove"
 * only takes it off every page (`removedAt`), the hosts keep it in the history. A giveaway that never drew is deleted.
 * Every write runs under the event's participants lock (CompetitionParticipantsLock): the pool reads the participants.
 */
#[Entity]
#[Index(name: 'online_giveaway_competition', columns: ['competition_id'])]
class OnlineGiveaway
{
    public const int TITLE_MAX_LENGTH = 120;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $removedAt = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $removedBy = null;

    /**
     * @param list<string> $excludedParticipantIds
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Column(length: self::TITLE_MAX_LENGTH)]
        public string $title,
        #[Column(length: 16, enumType: OnlineGiveawayPool::class)]
        public OnlineGiveawayPool $pool,
        #[Column(options: ['default' => false])]
        public bool $repeatWinners,
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $excludedParticipantIds,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $createdBy,
        #[Column(options: ['default' => false])]
        public bool $includeOffline = false,
    ) {
    }

    /**
     * @param list<string> $excludedParticipantIds
     */
    public function change(string $title, OnlineGiveawayPool $pool, bool $repeatWinners, array $excludedParticipantIds, bool $includeOffline): void
    {
        $this->title = $title;
        $this->pool = $pool;
        $this->repeatWinners = $repeatWinners;
        $this->excludedParticipantIds = $excludedParticipantIds;
        $this->includeOffline = $includeOffline;
    }

    public function remove(null|Player $host, DateTimeImmutable $now): void
    {
        if ($this->removedAt !== null) {
            return;
        }

        $this->removedAt = $now;
        $this->removedBy = $host;
    }

    public function isRemoved(): bool
    {
        return $this->removedAt !== null;
    }
}
