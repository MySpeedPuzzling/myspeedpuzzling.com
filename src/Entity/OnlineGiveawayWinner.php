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
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineGiveawayChoice;

/**
 * One draw of a giveaway (docs/features/online-competitions/venue-parts.md §6 "Steps" 3-4) - its record, never
 * deleted while the giveaway is (a replaced winner stays, marked):
 *
 * - **The draw** (DrawOnlineGiveawayHandler, under the event's participants lock): `pool` = the participant ids that
 *   could win at that moment, in the order OnlineGiveawayPoolRule built them (sorted by id), `poolSize` its length,
 *   `pick` = `random_int(0, poolSize - 1)` and `participant` = `pool[pick]`. isDrawnFromItsPool() shows that the
 *   stored pool, pick and winner agree - not that the pick was random: the randomness is `random_int` (a CSPRNG) under
 *   the lock, and nothing stored can prove it. `drawOrder` 1, 2, 3… in the giveaway, `drawnAt`/`drawnBy`.
 * - **Whose turn** (OnlineGiveawayTurns): `turn` - winners choose in the order of the draw; a replacement takes the turn
 *   of the one it replaces (`replaces`). Skipped (`skippedAt`) = a host let the next ones choose first; the skipped one
 *   can still choose among what is left.
 * - **The prize**: `prize` + `chosenAt` + `choice` (draw / winner / host) + `chosenBy` (the host who chose for them).
 * - **Replaced** (`replacedAt`/`replacedBy`): "Draw another one instead" - a prize they had chosen stays here and goes
 *   back to the others, the replacement is a draw of its own.
 */
#[Entity]
#[Index(name: 'online_giveaway_winner_participant', columns: ['participant_id'])]
#[UniqueConstraint(name: 'online_giveaway_winner_order', columns: ['giveaway_id', 'draw_order'])]
class OnlineGiveawayWinner
{
    #[ManyToOne]
    #[JoinColumn(nullable: true)]
    public null|OnlineGiveawayPrize $prize = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $chosenAt = null;

    #[Column(length: 16, nullable: true, enumType: OnlineGiveawayChoice::class)]
    public null|OnlineGiveawayChoice $choice = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $chosenBy = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $skippedAt = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $replacedAt = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $replacedBy = null;

    /**
     * @param list<string> $pool
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineGiveaway $giveaway,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[Column]
        public int $drawOrder,
        #[Immutable]
        #[Column]
        public int $turn,
        #[Immutable]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $pool,
        #[Immutable]
        #[Column]
        public int $poolSize,
        #[Immutable]
        #[Column]
        public int $pick,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $drawnAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $drawnBy,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|OnlineGiveawayWinner $replaces = null,
    ) {
    }

    /**
     * The stored pool holds the winner at the stored pick (the record agrees with itself - no proof of randomness)
     */
    public function isDrawnFromItsPool(): bool
    {
        return count($this->pool) === $this->poolSize
            && ($this->pool[$this->pick] ?? null) === strtolower($this->participant->id->toString());
    }

    public function isReplaced(): bool
    {
        return $this->replacedAt !== null;
    }

    public function hasChosen(): bool
    {
        return $this->prize !== null;
    }

    public function choose(OnlineGiveawayPrize $prize, OnlineGiveawayChoice $choice, null|Player $host, DateTimeImmutable $now): void
    {
        $this->prize = $prize;
        $this->choice = $choice;
        $this->chosenBy = $host;
        $this->chosenAt = $now;
    }

    public function skip(DateTimeImmutable $now): void
    {
        $this->skippedAt ??= $now;
    }

    /**
     * Replaced by another draw - a prize they had chosen stays in the history and goes back (only winners not replaced
     * hold a piece, OnlineGiveawayTurns::piecesLeft())
     */
    public function replace(null|Player $host, DateTimeImmutable $now): void
    {
        $this->replacedAt ??= $now;
        $this->replacedBy ??= $host;
    }
}
