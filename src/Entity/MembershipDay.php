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
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\BillingSource;

/**
 * One row per player per UTC day on which they were a member at some moment (docs/features/membership-days.md).
 * `membership` keeps only the current dates, so without these rows nobody could say later who was a member during a
 * past period (seasons, perks earned "as a member"). Raw facts only - what made them a member that day - never a
 * decision such as "eligible": the rules reading them are not settled and may differ per feature.
 *
 * Written once a day for the day before by RecordMembershipDaysHandler; never changed, kept for good.
 */
#[Entity]
#[Table(name: 'membership_day')]
#[UniqueConstraint(columns: ['player_id', 'day'])]
#[Index(columns: ['day'])]
class MembershipDay
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // Deleting the player takes their membership trail with it
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $day,
        // A subscription ran (Stripe or an app store - the subscription columns of `membership`)
        #[Immutable]
        #[Column]
        public bool $paid,
        // The free trial ran
        #[Immutable]
        #[Column]
        public bool $trial,
        // Time given without a subscription beyond the trial: a gift voucher, a referral reward, an admin grant
        #[Immutable]
        #[Column]
        public bool $granted,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $recordedAt,
        // Who billed the paid day: Stripe or an app store (never BillingSource::None). Null = not paid, a store's test
        // purchase (TestFlight, App Review, license testers - no money), or a day recorded before 2026-12-13
        #[Immutable]
        #[Column(length: 16, nullable: true, enumType: BillingSource::class)]
        public null|BillingSource $billedBy = null,
    ) {
    }
}
