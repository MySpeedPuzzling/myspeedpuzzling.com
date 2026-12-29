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
use SpeedPuzzling\Web\Value\OnlineLoungeChat;

/**
 * The hosts' switches of a lounge (docs/features/online-competitions/venue-parts.md §4 "Moderation", block 5) - one per
 * event day, `scope` = the day's hall (LiveVideoScope::hall()). Made on the first switch; a lounge without a row is open,
 * chat open, hands free. Changed under LoungeLock only (ChangeOnlineLounge).
 *
 * - `chat`: open / slow / closed (OnlineLoungeChat);
 * - `handsForced`: "Hands only" - nobody opens a microphone without a host;
 * - `closedAt`: "Close the lounge" - nobody gets in or writes until a host opens it again;
 * - `keptOpen`: "Keep it open" (reopened by a host) - it stays open past its 2 hours, until the venue's window ends
 *   (LoungeDay).
 */
#[Entity]
class OnlineLounge
{
    #[Column(length: 16, enumType: OnlineLoungeChat::class)]
    public OnlineLoungeChat $chat = OnlineLoungeChat::Open;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $handsForced = false;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $closedAt = null;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $keptOpen = false;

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
        #[Column(length: 120, unique: true)]
        public string $scope,
    ) {
    }

    /**
     * The switches for the same day of a duplicated event (DuplicateCompetition) - null = nothing was switched away from what a
     * lounge without a row has. "Keep it open" is about the one evening and stays behind; whether the closed lounge comes
     * along says LoungeDay::wasClosedBeforehand().
     */
    public function copyTo(UuidInterface $id, Competition $competition, string $scope, bool $closed, DateTimeImmutable $now): null|self
    {
        if ($closed === false && $this->chat === OnlineLoungeChat::Open && $this->handsForced === false) {
            return null;
        }

        $copy = new self($id, $competition, $scope);
        $copy->chat = $this->chat;
        $copy->handsForced = $this->handsForced;

        if ($closed) {
            $copy->close($now);
        }

        return $copy;
    }

    public function close(DateTimeImmutable $now): void
    {
        $this->closedAt = $now;
        $this->keptOpen = false;
    }

    /**
     * `$keepOpen` false: it never opened yet (closed ahead of the day's first start), so its hours stay the usual ones
     */
    public function reopen(bool $keepOpen = true): void
    {
        $this->closedAt = null;
        $this->keptOpen = $keepOpen;
    }
}
