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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\HiddenResultFailure;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenResultStatus;
use SpeedPuzzling\Web\Value\HiddenUntil;

/**
 * A result its owner asked not to show yet (docs/features/hidden-results.md): it is NOT a result - nothing is in
 * `puzzle_solving_time` until the release saves it through the normal, unchanged add message with this row's id, so
 * every reader of results stays as it is and every side effect (feed, push, stats, XP, badges) happens at the release.
 *
 * Only the owner surfaces, the release and the lifecycle code read this table (HiddenResultCoverageTest). It stays
 * small (tens of rows, at most a few hundred - HiddenResultLimits), so the due rows are found without an index of
 * their own.
 */
#[Entity]
class HiddenResult
{
    /**
     * The future result's id (the add form's `time_id`): the release saves with it, so a retry answers
     * SolvingTimeAlreadySaved.
     */
    #[Id]
    #[Immutable]
    #[Column(type: UuidType::NAME, unique: true)]
    public UuidInterface $id;

    /** The tracker - the only one who manages it */
    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Player $player;

    /** A real foreign key: a merge repoints it, a puzzle with a waiting row is in use (IsPuzzleInUse) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: false)]
    public Puzzle $puzzle;

    /**
     * Registered co-puzzlers (lower-case player ids) - they see it read-only in their own "Hidden for now" block (D2)
     *
     * @var list<string>
     */
    #[Immutable]
    #[Column(type: Types::JSON, options: ['jsonb' => true])]
    public array $memberPlayerIds;

    #[Immutable]
    #[Column(enumType: HiddenResultKind::class)]
    public HiddenResultKind $kind;

    /**
     * HiddenResultPayload::toArray() - read it through payload()
     *
     * @var array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['jsonb' => true])]
    public array $payload;

    /**
     * The chosen instant (UTC, whole seconds) - or the round's start when a round was picked, kept as the fallback for
     * a round deleted meanwhile, and moved with the round by the delayed release message: always the instant the
     * row's live ReleaseHiddenResultWhenDue is queued for
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $releaseAt;

    /** "When an event starts": the release follows the round's start live (ON DELETE SET NULL) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|CompetitionRound $releaseRound;

    /** The zone the time was typed in (display + Change time) - null for a round anchor */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 64, nullable: true)]
    public null|string $timezone;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(enumType: HiddenResultStatus::class)]
    public HiddenResultStatus $status = HiddenResultStatus::Waiting;

    /** Why the last release was refused - null while waiting */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true, enumType: HiddenResultFailure::class)]
    public null|HiddenResultFailure $failure = null;

    #[Immutable]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $createdAt;

    /**
     * The add form created the puzzle secret with this row (docs/features/hidden-results.md §18): the row owns that
     * secrecy - the puzzle's far-future hide dates while it waits, revealed by its release. Never inferred from the
     * puzzle (a competition puzzle removed from its round looks the same).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $keepsPuzzleSecret = false;

    /**
     * @param list<string> $memberPlayerIds
     */
    public function __construct(
        UuidInterface $id,
        Player $player,
        Puzzle $puzzle,
        array $memberPlayerIds,
        HiddenResultPayload $payload,
        HiddenUntil $hiddenUntil,
        null|CompetitionRound $releaseRound,
        DateTimeImmutable $createdAt,
    ) {
        $this->id = $id;
        $this->player = $player;
        $this->puzzle = $puzzle;
        $this->memberPlayerIds = array_values(array_unique(array_map(strtolower(...), $memberPlayerIds)));
        $this->kind = $payload->kind;
        $this->payload = $payload->toArray();
        $this->releaseAt = $hiddenUntil->releaseAt;
        $this->releaseRound = $releaseRound;
        $this->timezone = $hiddenUntil->timezone;
        $this->createdAt = $createdAt;
    }

    /**
     * @throws \Throwable a stored form this code can not read (an unknown version)
     */
    public function payload(): HiddenResultPayload
    {
        return HiddenResultPayload::fromArray($this->payload);
    }

    /**
     * The payload, or null when it can not be read - for the readers that must keep working past one bad row (the add
     * form's checks, Delete); the release parks such a row for its owner.
     */
    public function readablePayload(): null|HiddenResultPayload
    {
        try {
            return $this->payload();
        } catch (\Throwable) {
            return null;
        }
    }

    public function isTrackedBy(string $playerId): bool
    {
        return $this->player->id->toString() === strtolower($playerId);
    }

    /**
     * Change time (and a fix of a refused release): a new moment, waiting again.
     */
    public function changeRelease(HiddenUntil $hiddenUntil, null|CompetitionRound $releaseRound): void
    {
        $this->releaseAt = $hiddenUntil->releaseAt;
        $this->releaseRound = $releaseRound;
        $this->timezone = $hiddenUntil->timezone;
        $this->status = HiddenResultStatus::Waiting;
        $this->failure = null;
    }

    /**
     * This row owns its puzzle's secrecy (the save of a puzzle the form just created secret, or handed over by a
     * deleted row of the same puzzle) - §18.
     */
    public function takeOverPuzzleSecrecy(): void
    {
        $this->keepsPuzzleSecret = true;
    }

    /**
     * The row goes without being shown (deleted, or its player's account deleted) while it owns its new puzzle's
     * secrecy (§18): the puzzle stays secret to the later of the row's moment and the longest wait it could have had,
     * then it is a normal unapproved puzzle.
     */
    public function letGoOfPuzzleSecrecy(bool $roundKeepsPuzzleSecret): void
    {
        if ($this->keepsPuzzleSecret === false) {
            return;
        }

        // The puzzle was put into a round meanwhile: its dates are the round's (a manual reveal looks like the far
        // future too) - never touched here
        if ($roundKeepsPuzzleSecret) {
            $this->keepsPuzzleSecret = false;

            return;
        }

        $moment = $this->releaseRound !== null ? $this->releaseRound->startsAt : $this->releaseAt;
        $this->puzzle->keepSecretAfterHiddenResultUntil(max($moment, HiddenUntil::latestAllowed($this->createdAt)));
        $this->keepsPuzzleSecret = false;
    }

    /**
     * Another waiting row of the player on the same puzzle is shown first and takes the ownership over (§18).
     */
    public function giveUpPuzzleSecrecy(): void
    {
        $this->keepsPuzzleSecret = false;
    }

    /**
     * The round moved later: the delayed release follows it - the instant its new message is queued for.
     */
    public function followRoundTo(DateTimeImmutable $startsAt): void
    {
        $this->releaseAt = HiddenUntil::utcSeconds($startsAt);
    }

    /**
     * "Show it as not a first try" - the payload without the tag, waiting again.
     */
    public function dropFirstTry(): void
    {
        $this->payload = $this->payload()->withoutFirstTry()->toArray();
        $this->status = HiddenResultStatus::Waiting;
        $this->failure = null;
    }

    /**
     * "Edit" (docs/features/hidden-results.md §17): the tracker's new values, checked by EditHiddenResultHandler like a
     * save. The moment, the status, the people and the photos stay - a row needing attention keeps its note until
     * Change time, Show now or "not a first try" (the fixes that try the release again).
     */
    public function changeValues(HiddenResultPayload $payload): void
    {
        $this->payload = $payload->toArray();
    }

    /**
     * @return bool whether it was waiting until now (the owner is told only then)
     */
    public function needsAttention(HiddenResultFailure $failure): bool
    {
        $wasWaiting = $this->status === HiddenResultStatus::Waiting;
        $this->status = HiddenResultStatus::NeedsAttention;
        $this->failure = $failure;

        return $wasWaiting;
    }

    public function puzzleMergedInto(Puzzle $survivor): void
    {
        $this->puzzle = $survivor;
    }
}
