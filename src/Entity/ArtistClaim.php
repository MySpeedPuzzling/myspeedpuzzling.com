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
use SpeedPuzzling\Web\Value\ArtistClaimStatus;

/**
 * A player says an artist page is theirs (docs/features/artists/README.md "P6"): "This is me" on an existing artist
 * ($artist set), or "Request your artist page" for an artist nobody has added yet ($artist null, $proposedName set -
 * the artist is made only by the approval, through ArtistResolver, so a rejected request leaves nothing behind).
 * An admin decides every claim; an approved one makes the player a maintainer (ArtistMaintainer) and points at the
 * artist it made them maintain. Goes with the player and with the artist.
 */
#[Entity]
#[Index(columns: ['player_id', 'status'])]
#[Index(columns: ['status', 'created_at'])]
class ArtistClaim
{
    public const int MAX_NOTE_LENGTH = 1000;
    public const int MAX_PROOF_URL_LENGTH = 500;
    // Waiting claims and requests of one player at a time - the queue is read by people
    public const int MAX_PENDING_PER_PLAYER = 3;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: ArtistClaimStatus::class)]
    public ArtistClaimStatus $status = ArtistClaimStatus::Pending;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $decidedAt = null;

    // The admin who decided - null while pending, or once that admin's account is gone
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(onDelete: 'SET NULL')]
    public null|Player $decidedBy = null;

    // The admin's optional words with the decision - in the player's e-mail
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $decisionNote = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        // The artist claimed - null for a request of a new page until its approval made (or found) the artist
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Artist $artist,
        // The name a new page is requested for (cleaned, ArtistName::clean()) - null for a claim of an existing artist
        #[Immutable]
        #[Column(length: Artist::MAX_NAME_LENGTH, nullable: true)]
        public null|string $proposedName,
        // Who the player is, for the admin deciding - plain text, shown escaped
        #[Immutable]
        #[Column(type: Types::TEXT)]
        public string $note,
        // A page that shows it is them (their website, a profile) - http(s) only
        #[Immutable]
        #[Column(length: self::MAX_PROOF_URL_LENGTH, nullable: true)]
        public null|string $proofUrl,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function isPending(): bool
    {
        return $this->status === ArtistClaimStatus::Pending;
    }

    /**
     * @param Artist $artist The claimed artist, or the one a new-page request made (or found by its name)
     */
    public function approve(Artist $artist, Player $decidedBy, DateTimeImmutable $now, null|string $note): void
    {
        $this->artist = $artist;
        $this->status = ArtistClaimStatus::Approved;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $now;
        $this->decisionNote = $note;
    }

    public function reject(Player $decidedBy, DateTimeImmutable $now, null|string $note): void
    {
        $this->status = ArtistClaimStatus::Rejected;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $now;
        $this->decisionNote = $note;
    }

    /**
     * The claimed artist was merged into another one (ArtistMerger) - the claim is about the survivor now.
     */
    public function artistMergedInto(Artist $survivor): void
    {
        $this->artist = $survivor;
    }
}
