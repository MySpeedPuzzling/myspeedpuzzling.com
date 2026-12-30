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
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Value\PuzzleBoxChangeOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleBoxWentIn;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

/**
 * "Suggest a change" of a box with several puzzles (docs/features/multi-box/README.md "part 8"). Decided as a whole, but
 * the moderator may change a part or leave it out - $wentIn is what the box got.
 *
 * Neither the box nor the puzzles are foreign keys: the row outlives a box that was undone, and a puzzle merged into
 * another one meanwhile is that puzzle (PuzzleBoxChangeRequests) - nothing has to be moved by a merge or its revert.
 */
#[Entity]
#[Index(columns: ['status'])]
#[Index(columns: ['puzzle_box_id'])]
class PuzzleBoxChangeRequest
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: PuzzleReportStatus::class)]
    public PuzzleReportStatus $status = PuzzleReportStatus::Pending;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $decidedAt = null;

    // No foreign key - the answer outlives the moderator's account, the decision log has their name
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $decidedById = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $rejectionReason = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: PuzzleBoxChangeOutdatedReason::class)]
    public null|PuzzleBoxChangeOutdatedReason $outdatedReason = null;

    /**
     * Only once approved, PuzzleBoxWentIn::toArray() - read it as wentIn()
     *
     * @var null|array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $wentIn = null;

    /**
     * The other names as the player left them, the whole list - null = not suggested. Read through proposal()
     *
     * @var null|list<array{name: string, language: null|string}>
     */
    #[Immutable]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $proposedAlternativeNames;

    /**
     * @var list<array{puzzleId: string, label: null|string}>
     */
    #[Immutable]
    #[Column(type: Types::JSONB)]
    public array $puzzlesToAdd;

    /**
     * The names the player had in front of them and the number of then, for the moderator. The number may count a puzzle that
     * is still secret, so it is never shown to a player
     *
     * @var array{name: string, nameLanguage: null|string, alternativeNames: list<array{name: string, language: null|string}>, puzzlesCount: int}
     */
    #[Immutable]
    #[Column(type: Types::JSONB)]
    public array $original;

    /**
     * @param list<PuzzleBoxPlace> $puzzlesToAdd
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $submittedAt,
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $puzzleBoxId,
        // Its name when it was suggested - all there is to say once the box is gone
        #[Immutable]
        #[Column(length: PuzzleBox::NAME_MAX_LENGTH)]
        public string $boxName,
        // Null once the account is deleted: the suggestion is as good as before
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $reporter,
        PuzzleBoxNames $originalNames,
        int $originalPuzzlesCount,
        // Null = not suggested
        #[Immutable]
        #[Column(length: PuzzleBox::NAME_MAX_LENGTH, nullable: true)]
        public null|string $proposedName = null,
        null|PuzzleNames $proposedAlternativeNames = null,
        // Suggested only together with the other names; null = English or not known
        #[Immutable]
        #[Column(length: 16, nullable: true)]
        public null|string $proposedNameLanguage = null,
        // Null = not suggested
        #[Immutable]
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $proposedPuzzlesCount = null,
        array $puzzlesToAdd = [],
        /**
         * @var list<string> Lower case
         */
        #[Immutable]
        #[Column(type: Types::JSONB)]
        public array $puzzlesToRemove = [],
    ) {
        $this->proposedAlternativeNames = $proposedAlternativeNames?->toArray();
        $this->puzzlesToAdd = array_map(
            static fn (PuzzleBoxPlace $place): array => ['puzzleId' => strtolower($place->puzzleId), 'label' => $place->label],
            $puzzlesToAdd,
        );
        $this->original = [
            'name' => $originalNames->name,
            'nameLanguage' => $originalNames->language,
            'alternativeNames' => $originalNames->others->toArray(),
            'puzzlesCount' => $originalPuzzlesCount,
        ];
    }

    /**
     * As it was suggested - PuzzleBoxChangeRequests::proposalsOf() reads its puzzles through merges.
     */
    public function proposal(): PuzzleBoxProposal
    {
        return PuzzleBoxProposal::of(
            name: $this->proposedName,
            otherNames: $this->proposedAlternativeNames !== null ? PuzzleNames::fromArray($this->proposedAlternativeNames) : null,
            language: $this->proposedNameLanguage,
            original: $this->originalNames(),
            puzzlesCount: $this->proposedPuzzlesCount,
            toAdd: PuzzleBoxPlace::fromStored($this->puzzlesToAdd),
            toRemove: $this->puzzlesToRemove,
        );
    }

    public function originalNames(): PuzzleBoxNames
    {
        return new PuzzleBoxNames($this->original['name'], $this->original['nameLanguage'], PuzzleNames::fromArray($this->original['alternativeNames']));
    }

    public function wentIn(): null|PuzzleBoxWentIn
    {
        return $this->wentIn !== null ? PuzzleBoxWentIn::fromArray($this->wentIn) : null;
    }

    public function isPending(): bool
    {
        return $this->status === PuzzleReportStatus::Pending;
    }

    public function isFrom(Player $player): bool
    {
        return $this->reporter?->id->equals($player->id) === true;
    }

    /**
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     */
    public function approve(Player $moderator, DateTimeImmutable $now, PuzzleBoxWentIn $wentIn): void
    {
        $this->decide(PuzzleReportStatus::Approved, $now, $moderator);
        $this->wentIn = $wentIn->toArray();
    }

    /**
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     */
    public function decline(Player $moderator, DateTimeImmutable $now, string $reason): void
    {
        $this->decide(PuzzleReportStatus::Rejected, $now, $moderator);
        $this->rejectionReason = $reason;
    }

    /**
     * Nobody judged it: the box has all of it, it was taken back, or the box is gone.
     *
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     */
    public function close(PuzzleBoxChangeOutdatedReason $reason, DateTimeImmutable $now): void
    {
        $this->decide(PuzzleReportStatus::Outdated, $now);
        $this->outdatedReason = $reason;
    }

    private function decide(PuzzleReportStatus $status, DateTimeImmutable $now, null|Player $moderator = null): void
    {
        if ($this->isPending() === false) {
            throw new PuzzleBoxChangeRequestAlreadyDecided();
        }

        $this->status = $status;
        $this->decidedAt = $now;
        $this->decidedById = $moderator?->id;
    }
}
