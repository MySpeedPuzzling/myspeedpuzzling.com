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

/**
 * A player's year in puzzles, "Puzzled 2026" (docs/features/puzzled-2026.md): the raw facts of the year as
 * GetYearRecapFacts computed them - ids and numbers only, never a name and nothing that depends on who looks - plus the
 * player's own choice to open a public page of it. The read model (GetYearRecap) resolves names, pictures and people
 * at read time, for the viewer. Recomputed on demand by ComputePlayerYearRecapHandler while stale (RecapFreshness);
 * goes with the player.
 *
 * NEVER READ `payload` ANYWHERE BUT GetYearRecap. It holds raw ids of the people the player puzzled with - blocked and
 * private players included, unmasked - and facts the read model still filters (secret puzzles, unpublished events,
 * the owner's opt-outs). The public page, share cards, exports, the API and e-mails all go through GetYearRecap (or
 * a read model built on it), never through this property or a `SELECT payload`.
 */
#[Entity]
#[UniqueConstraint(columns: ['player_id', 'year'])]
class PlayerYearRecap
{
    /** @var array<string, mixed> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['jsonb' => true])]
    public array $payload;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column]
    public int $factsVersion;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $computedAt;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $publicPageEnabled = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $publicPageEnabledAt = null;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $year,
        array $payload,
        int $factsVersion,
        DateTimeImmutable $computedAt,
    ) {
        $this->payload = $payload;
        $this->factsVersion = $factsVersion;
        $this->computedAt = $computedAt;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function recompute(array $payload, int $factsVersion, DateTimeImmutable $now): void
    {
        $this->payload = $payload;
        $this->factsVersion = $factsVersion;
        $this->computedAt = $now;
    }

    /**
     * The player opens the public page of their year (off by default). Turning it on again keeps the moment
     * it was first turned on.
     */
    public function enablePublicPage(DateTimeImmutable $now): void
    {
        if ($this->publicPageEnabled === true) {
            return;
        }

        $this->publicPageEnabled = true;
        $this->publicPageEnabledAt = $now;
    }

    public function disablePublicPage(): void
    {
        $this->publicPageEnabled = false;
        $this->publicPageEnabledAt = null;
    }
}
