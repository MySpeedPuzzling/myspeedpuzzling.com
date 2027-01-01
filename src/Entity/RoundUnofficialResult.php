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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use SpeedPuzzling\Web\Value\UnofficialResultStatus;

/**
 * A time of somebody who did not take part in the round live (docs/features/online-competitions/venue-parts.md §5):
 * for the record, beside the ranking and never in it. **Its own table on purpose** - every reader of official results
 * (ranking, standings, leagues, displays, API, statistics, profiles) stays exactly as it is.
 *
 * - `source` host = added on the results desk (accepted at once); sent = "Send your time" on the venue's page (waits
 *   for a host, who accepts, refuses or corrects it; the sender changes it until it is accepted).
 * - `names`: who solved it, the first one the sender (a pair or a team sends one result with all names). `player` is the
 *   signed-in sender, or the account of the participant a host picked from the list - never an account found by a typed
 *   name. `participant`: the one participant of the event whose name the first name is exactly (`onTheList`), the host's
 *   information only.
 * - A time (`seconds`) or "not finished" with the pieces placed (`piecesPlaced`); `missingPieces` only by a host.
 * - `note` and `photoPath` (a private object, PrivateUnofficialResultPhotos) are for the hosts only - never in a public
 *   read.
 * - `senderKeyHash`: sha256 of the secret the sending browser keeps (UnofficialResultSenderCookie) - how a guest finds
 *   and changes theirs; a signed-in sender is known by `player`.
 *
 * Changed only through its methods. Account deletion deletes what the player sent and unlinks the rest
 * (DeletePlayerHandler). Retention (PruneUnofficialResults): never accepted = deleted 90 days after the window closed;
 * accepted = kept, without note, photo and browser key from then on (keepOnlyWhatIsPublic()).
 */
#[Entity]
#[Table(name: 'round_unofficial_result')]
#[Index(name: 'round_unofficial_result_round', columns: ['round_id', 'status'])]
#[Index(name: 'round_unofficial_result_sender', columns: ['sender_key_hash'])]
class RoundUnofficialResult
{
    public const int MAX_NAME_LENGTH = 100;
    public const int MAX_NOTE_LENGTH = 500;
    public const int MAX_NAMES = 8;
    // Nobody spends a day on one puzzle in a round
    public const int MAX_SECONDS = 86_399;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $decidedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $decidedBy = null;

    /**
     * @param list<string> $names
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
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $participant,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $names,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|int $seconds,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|int $piecesPlaced,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $missingPieces,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::MAX_NOTE_LENGTH, nullable: true)]
        public null|string $note,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $photoPath,
        #[Immutable]
        #[Column(length: 8, enumType: UnofficialResultSource::class)]
        public UnofficialResultSource $source,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 16, enumType: UnofficialResultStatus::class)]
        public UnofficialResultStatus $status,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $onTheList,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 64, nullable: true)]
        public null|string $senderKeyHash,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * The sender changed theirs (venue-parts.md §5 "Steps": until it is accepted) - it waits for a host again. The photo
     * stays unless a new one came ($photoPath null = keep).
     *
     * @param list<string> $names
     */
    public function changeBySender(
        array $names,
        null|CompetitionParticipant $participant,
        bool $onTheList,
        null|int $seconds,
        null|int $piecesPlaced,
        null|string $note,
        null|string $photoPath,
        DateTimeImmutable $now,
    ): void {
        $this->names = $names;
        $this->participant = $participant;
        $this->onTheList = $onTheList;
        $this->seconds = $seconds;
        $this->piecesPlaced = $piecesPlaced;
        $this->note = $note;

        if ($photoPath !== null) {
            $this->photoPath = $photoPath;
        }

        $this->status = UnofficialResultStatus::Waiting;
        $this->decidedAt = null;
        $this->decidedBy = null;
        $this->updatedAt = $now;
    }

    public function accept(Player $host, DateTimeImmutable $now): void
    {
        $this->decide(UnofficialResultStatus::Accepted, $host, $now);
    }

    /**
     * A refused row keeps no photo (venue-parts.md §5 "Retention") - the caller deletes the object after the commit
     */
    public function refuse(Player $host, DateTimeImmutable $now): void
    {
        $this->photoPath = null;
        $this->decide(UnofficialResultStatus::Refused, $host, $now);
    }

    /**
     * A host's correction of the result (and of the names) - it is accepted so
     *
     * @param list<string> $names
     */
    public function correct(array $names, null|int $seconds, null|int $piecesPlaced, null|int $missingPieces, Player $host, DateTimeImmutable $now): void
    {
        $this->names = $names;
        $this->seconds = $seconds;
        $this->piecesPlaced = $piecesPlaced;
        $this->missingPieces = $missingPieces;
        $this->decide(UnofficialResultStatus::Accepted, $host, $now);
    }

    /**
     * A guest's row sent again from the same browser, now signed in (RecordUnofficialResultHandler): it is the account's
     * from now on - the answer reaches the bell, account deletion takes it
     */
    public function becomeTheSendersOwn(Player $player): void
    {
        $this->player = $player;
    }

    /**
     * The account went (DeletePlayerHandler) - a host's row stays with the names the host gave it
     */
    public function forgetPlayer(): void
    {
        $this->player = null;
    }

    /**
     * A person's name was deleted for good (hidden-names.md "Deleting a name") - the result stays
     *
     * @param \Closure(string): string $withoutName the text with the name replaced
     */
    public function deleteName(\Closure $withoutName): void
    {
        $this->names = array_map($withoutName, $this->names);
        $this->note = null;
    }

    /**
     * An accepted row past its 90 days (venue-parts.md §5 "Retention", Jan 2026-12-20): it stays like an official result
     * with what the public results show - names, result, the account it links to - and loses what only the hosts or the
     * sending browser ever had: the note, the photo, the hash of the browser's key. Answers the photo's object key, which
     * the caller deletes after the commit.
     */
    public function keepOnlyWhatIsPublic(): null|string
    {
        $photoPath = $this->photoPath;
        $this->note = null;
        $this->photoPath = null;
        $this->senderKeyHash = null;

        return $photoPath;
    }

    public function isAccepted(): bool
    {
        return $this->status === UnofficialResultStatus::Accepted;
    }

    private function decide(UnofficialResultStatus $status, Player $host, DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->decidedBy = $host;
        $this->decidedAt = $now;
        $this->updatedAt = $now;
    }
}
