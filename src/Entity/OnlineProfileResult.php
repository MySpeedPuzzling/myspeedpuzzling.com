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
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;

/**
 * The link between an online round's official result and the result it put on a player's profile
 * (docs/features/online-competitions/venue-parts.md §1 "The result goes to the profile", "Data, messages, files"): one
 * row per official entry of a round - a solo row or a pair's/team's (`entryRef`, RoundEntryRef) - so a team's result goes
 * to one profile only, whoever's message comes first.
 *
 * `seconds` / `piecesPlaced` / `firstTry` / `photoPath` are what WE wrote, `fingerprint` is the result as it stood after
 * our last write (OnlineProfileFingerprint: tracker, time, pieces, comment, day, unboxed, team, event link, photos, own
 * fields - null = never ours to follow): while the result still has it, nobody touched it, and the profile follows the
 * official result (a correction, "Keep puzzling", the switch turned off, the first-try answer, Remove). Touched by
 * anybody: it is theirs and stays. `photosPublic` is the window's "Show to others" answer last applied (null = the
 * player's default was): the switch is set again only when the answer changes, never over a choice on the result page.
 *
 * Written only by RecordOnlineProfileResult (its own transaction, under the entry's lock); read by
 * AddOnlineResultToProfileHandler and the window after Done (GetOnlineProfileResult). Cascades with the round and the
 * player (account deletion).
 */
#[Entity]
#[UniqueConstraint(name: 'online_profile_result_entry', columns: ['round_id', 'entry_ref'])]
class OnlineProfileResult
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        // RoundEntryRef::toString() of the official entry: `participant_round:<id>` / `team:<id>`
        #[Immutable]
        #[Column(length: 64)]
        public string $entryRef,
        // Whose profile: the adder (a team's captain, else its first linked member who has the switch on)
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        // The result's id (also a hidden result's, which becomes the result's)
        #[Column(type: UuidType::NAME)]
        public UuidInterface $timeId,
        #[Column(length: 16, enumType: OnlineProfileResultStatus::class)]
        public OnlineProfileResultStatus $status,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
        // What the add refused with (`refused`) - a short code for the window and the logs
        #[Column(length: 64, nullable: true)]
        public null|string $reason = null,
        #[Column(nullable: true)]
        public null|int $seconds = null,
        #[Column(nullable: true)]
        public null|int $piecesPlaced = null,
        #[Column]
        public bool $firstTry = false,
        // The cover photo we gave the result (its stored path) - Remove takes only this one off
        #[Column(nullable: true)]
        public null|string $photoPath = null,
        // A hidden result: when the puzzle is out (null = when the organiser reveals it)
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $revealsAt = null,
        #[Column(length: 40, nullable: true)]
        public null|string $fingerprint = null,
        #[Column(nullable: true)]
        public null|bool $photosPublic = null,
    ) {
    }

    /**
     * The one rule for every answer a pair or team shares (the window after Done, solving in advance): what stands on a profile
     * - added, hidden, refused, deleted there meanwhile - is that player's own matter. The others of the entry are told only
     * that it went to a teammate's profile, and change nothing of it. `removed` is nobody's: the next one may be theirs.
     */
    public function isTeammatesOf(null|Player $player): bool
    {
        return $this->status !== OnlineProfileResultStatus::Removed && ($player === null || $this->player->id->equals($player->id) === false);
    }

    public function record(
        Player $player,
        UuidInterface $timeId,
        OnlineProfileResultStatus $status,
        DateTimeImmutable $at,
        null|string $reason,
        null|int $seconds,
        null|int $piecesPlaced,
        bool $firstTry,
        null|string $photoPath,
        null|DateTimeImmutable $revealsAt,
        null|string $fingerprint,
        null|bool $photosPublic,
    ): void {
        $this->player = $player;
        $this->timeId = $timeId;
        $this->status = $status;
        $this->updatedAt = $at;
        $this->reason = $reason;
        $this->seconds = $seconds;
        $this->piecesPlaced = $piecesPlaced;
        $this->firstTry = $firstTry;
        $this->photoPath = $photoPath;
        $this->revealsAt = $revealsAt;
        $this->fingerprint = $fingerprint;
        $this->photosPublic = $photosPublic;
    }
}
