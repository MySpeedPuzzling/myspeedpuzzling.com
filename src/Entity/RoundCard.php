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
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\RoundCardClock;
use SpeedPuzzling\Web\Value\RoundCardPhase;

/**
 * What the lock screens were told of a competition round last (docs/features/mobile-apps/lock-screen.md "A round"): the counter
 * the cards carry as `rev`, and when the round is looked at again. Made with the first reminder or the start of the round.
 */
#[Entity]
#[Index(columns: ['next_look_at'])]
class RoundCard
{
    // Goes up with everything that is told and never back, also when the round's stopwatch is set back
    #[Column]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public int $revision = 0;

    // Null = no card was sent yet, the round is only watched for its start
    #[Column(enumType: RoundCardPhase::class, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|RoundCardPhase $saidPhase = null;

    // RoundCardClock::key()
    #[Column(length: 64, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|string $saidClock = null;

    // Of everything the cards say: counts, tables, names, own results
    #[Column(length: 40, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|string $saidHash = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $saidAt = null;

    // Null = the card is over
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $nextLookAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public CompetitionRound $round,
    ) {
    }

    /**
     * Phones have a card of it that still changes
     */
    public function isLive(): bool
    {
        return $this->saidPhase !== null && $this->nextLookAt !== null;
    }

    public function say(RoundCardClock $clock, string $hash, DateTimeImmutable $now): void
    {
        $this->revision++;
        $this->saidPhase = $clock->phase;
        $this->saidClock = $clock->key();
        $this->saidHash = $hash;
        $this->saidAt = $now;
    }

    public function lookAgainAt(DateTimeImmutable $moment): void
    {
        $this->nextLookAt = $moment;
    }

    /**
     * Its time is up, or there is nothing left to say. The counter stays: the round may be started again
     */
    public function end(): void
    {
        if ($this->saidPhase !== null) {
            $this->revision++;
        }

        $this->saidPhase = null;
        $this->saidClock = null;
        $this->saidHash = null;
        $this->nextLookAt = null;
    }
}
