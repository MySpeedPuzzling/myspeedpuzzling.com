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
use SpeedPuzzling\Web\Value\PuzzleQaDeletedBy;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\PuzzleQaText;

/**
 * A question about a puzzle, an answer under one, or a player's tip on it (docs/features/home-feed/phase-5-puzzle-qa.md
 * "Data"). An answer carries its question's puzzle too (denormalised for reads - a merge moves one column, the revert
 * moves every answer with its question). Every delete is soft: hidden at once, the text kept 30 days for moderation
 * only, then erased by the daily prune (a question with live answers stays as an empty tombstone). `player` is null only
 * for a deleted account's question that keeps other people's answers.
 */
#[Entity]
#[Index(name: 'puzzle_qa_entry_puzzle_kind_created', columns: ['puzzle_id', 'kind', 'created_at'])]
#[Index(name: 'puzzle_qa_entry_question_created', columns: ['question_id', 'created_at'])]
#[Index(name: 'puzzle_qa_entry_player_created', columns: ['player_id', 'created_at'])]
class PuzzleQaEntry
{
    public const int ANSWER_EDIT_WINDOW_MINUTES = 15;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $editedAt = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $deletedAt = null;

    #[Column(length: 10, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|PuzzleQaDeletedBy $deletedBy = null;

    // Questions only: when the first routing wave ran (also with nobody to ask) - the asker's state line
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $routedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Column(length: 10)]
        #[Immutable]
        public PuzzleQaKind $kind,
        // Moved by a puzzle merge (ApprovePuzzleMergeRequestHandler, a bulk statement) and back by its revert
        // (movedBackTo())
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public Puzzle $puzzle,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Player $player,
        #[Column(length: 2)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public string $language,
        #[Column(type: Types::TEXT)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public string $content,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $createdAt,
        // Answers only
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleQaEntry $question = null,
    ) {
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    public function isWrittenBy(string $playerId): bool
    {
        return $this->player !== null && $this->player->id->toString() === strtolower($playerId);
    }

    /**
     * A question until its first answer shown to the asker (the caller knows that), an answer for 15 minutes, a tip any
     * time - and never once deleted
     */
    public function isEditableAt(DateTimeImmutable $now, bool $questionHasAnswer): bool
    {
        if ($this->deletedAt !== null) {
            return false;
        }

        return match ($this->kind) {
            PuzzleQaKind::Question => $questionHasAnswer === false,
            PuzzleQaKind::Answer => $now < $this->createdAt->modify('+' . self::ANSWER_EDIT_WINDOW_MINUTES . ' minutes'),
            PuzzleQaKind::Tip => true,
        };
    }

    public function edit(PuzzleQaText $text, null|string $language, DateTimeImmutable $now): void
    {
        $languageChanged = $language !== null && $this->kind !== PuzzleQaKind::Answer && $language !== $this->language;

        if ($text->value === $this->content && $languageChanged === false) {
            return;
        }

        $this->content = $text->value;

        if ($languageChanged) {
            $this->language = $language;
        }

        $this->editedAt = $now;
    }

    public function delete(PuzzleQaDeletedBy $by, DateTimeImmutable $now): void
    {
        if ($this->deletedAt !== null) {
            return;
        }

        $this->deletedAt = $now;
        $this->deletedBy = $by;
    }

    /**
     * A reverted puzzle merge gives the entry back to the puzzle it was asked about (RevertPuzzleMergeRequestHandler) - a
     * question or tip by the merge's audit, an answer always with its question
     */
    public function movedBackTo(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }

    /**
     * A puzzle merge gave the player a second live tip on the survivor: this older one goes (one live tip per player and
     * puzzle - ApprovePuzzleMergeRequestHandler), and the merge's revert brings it back (restoredAfterMergeRevert())
     */
    public function droppedAsMergeDuplicate(DateTimeImmutable $now): void
    {
        $this->delete(PuzzleQaDeletedBy::Merge, $now);
    }

    /**
     * The revert of the merge that dropped this tip - only while nobody else deleted it meanwhile. True when restored
     */
    public function restoredAfterMergeRevert(): bool
    {
        if ($this->deletedBy !== PuzzleQaDeletedBy::Merge) {
            return false;
        }

        $this->deletedAt = null;
        $this->deletedBy = null;

        return true;
    }

    public function routed(DateTimeImmutable $now): void
    {
        $this->routedAt ??= $now;
    }

    /**
     * The author deleted their account and others answered this question: the question stays as an empty tombstone, so
     * their answers keep their place under "Question deleted" (docs/features/home-feed/phase-5-puzzle-qa.md "Account
     * deletion")
     */
    public function eraseForDeletedAccount(DateTimeImmutable $now): void
    {
        $this->content = '';
        $this->player = null;
        $this->deletedAt ??= $now;
        $this->deletedBy = PuzzleQaDeletedBy::Account;
    }
}
