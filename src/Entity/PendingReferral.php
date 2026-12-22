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
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ReferralSource;

/**
 * Who sent a player here, until they become a member (docs/features/referral-program.md "Remembered on the account"):
 * one row per player, so a link opened on the web counts in the apps too. Becoming a member turns it into a Referral.
 */
#[Entity]
class PendingReferral
{
    public const int LIFETIME_DAYS = 30;

    /** Null = the player removed it: an older link must not bring it back */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|Player $affiliatePlayer = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: ReferralSource::class)]
    public ReferralSource $source;

    /** When the link was opened or the code typed */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $rememberedAt;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        null|Player $affiliatePlayer,
        ReferralSource $source,
        DateTimeImmutable $rememberedAt,
    ) {
        $this->remember($affiliatePlayer, $source, $rememberedAt);
    }

    public function remember(null|Player $affiliatePlayer, ReferralSource $source, DateTimeImmutable $at): void
    {
        $this->affiliatePlayer = $affiliatePlayer;
        $this->source = $source;
        $this->rememberedAt = $at;
    }

    public function isAlive(DateTimeImmutable $now): bool
    {
        return $this->affiliatePlayer !== null && self::isWithinLifetime($this->rememberedAt, $now);
    }

    public static function isWithinLifetime(DateTimeImmutable $at, DateTimeImmutable $now): bool
    {
        return $at > $now->modify('-' . self::LIFETIME_DAYS . ' days');
    }
}
