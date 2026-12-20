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
use SpeedPuzzling\Web\Exceptions\CompetitionTeamNameTooLong;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * A pair/team of one round - the round entry of a duo/team round, carrying its official result (HasOfficialResult).
 */
#[Entity]
class CompetitionTeam
{
    use HasOfficialResult {
        recordResult as private recordOfficialResult;
    }

    public const int NAME_MAX_LENGTH = 255;

    // The pair's/team's division (shared-puzzles-and-divisions.md §3, D1) - the entry is what is ranked. Lazy, never
    // fetch-joined (RecordRoundResultsStatementPinTest)
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|CompetitionDivision $division = null;

    // The member row that holds the team's online entry in an online round (docs/features/online-competitions/
    // join-link.md §2, §3.3) - the joiner, or the first member who opens a link; null = none yet. Lazy, never fetch-joined
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|CompetitionParticipantRound $onlineCaptainRound = null;

    // Who played the result (official-results.md "Who played"): null = everyone of the pair/team, else somebody was
    // missing or a substitute played. Only next to a result somebody played (finished or not) - recordResult() drops it
    // with a cleared or did-not-start one
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, nullable: true, enumType: RoundEntryLineUp::class)]
    public null|RoundEntryLineUp $resultLineUp = null;

    /**
     * @throws CompetitionTeamNameTooLong
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public CompetitionRound $round,
        #[Column(length: self::NAME_MAX_LENGTH, nullable: true)]
        public null|string $name = null,
    ) {
        $this->name = self::checkedName($name);
    }

    /**
     * HasOfficialResult's, and who played goes with a result nobody played (cleared, did not start)
     */
    public function recordResult(RoundEntryResult $result, null|Player $enteredBy, DateTimeImmutable $enteredAt): void
    {
        $this->recordOfficialResult($result, $enteredBy, $enteredAt);
        $this->resultLineUp = self::lineUpKept($result, $this->resultLineUp);
    }

    /**
     * Checked by RecordRoundResultsHandler (a pair/team with a result somebody played) - never here.
     */
    public function recordLineUp(null|RoundEntryLineUp $lineUp): void
    {
        $this->resultLineUp = $lineUp;
    }

    /**
     * Who played stays only next to a result somebody played - the one rule, also of RecordRoundResultsHandler's plan
     */
    public static function lineUpKept(RoundEntryResult $result, null|RoundEntryLineUp $lineUp): null|RoundEntryLineUp
    {
        return $result->isFinished() || $result->isUnfinished() ? $lineUp : null;
    }

    public function entryRef(): RoundEntryRef
    {
        return RoundEntryRef::team($this->id->toString());
    }

    /**
     * The member row the team's online entry hangs on (docs/features/online-competitions/join-link.md §3.3) - the row
     * that was set as the captain, **whatever has become of it since** (taken out of the team, moved, its person removed
     * or waitlisted): what was recorded on it is the team's evidence and stays readable to the review, the control room
     * and every member's link. Null only before the first claim, or when the row was deleted (`ON DELETE SET NULL`; its
     * online entry went with it). OnlineTeamEntrants reads the same column in SQL.
     */
    public function onlineEntryRow(): null|CompetitionParticipantRound
    {
        return $this->onlineCaptainRound;
    }

    /**
     * The captain is still one of the team and going
     */
    public function hasValidOnlineCaptain(): bool
    {
        $captain = $this->onlineCaptainRound;

        return $captain !== null && $captain->team === $this && $captain->participant->isGoing();
    }

    /**
     * Another member may become the captain: there is none, or the one set is no longer one of the team and nothing was
     * recorded on their row (`$captainHoldsAnEntry` - an online entry exists on it). A captain whose row holds the team's
     * evidence stays the anchor: the evidence is never stranded.
     */
    public function needsOnlineCaptain(bool $captainHoldsAnEntry): bool
    {
        if ($this->onlineCaptainRound === null) {
            return true;
        }

        return $this->hasValidOnlineCaptain() === false && $captainHoldsAnEntry === false;
    }

    /**
     * The member becomes the team's online captain - only while the team needs one (needsOnlineCaptain()), so a captain
     * is never replaced while its row anchors the team's evidence (ClaimOnlineTeamCaptain, the joiner in stream C). Under
     * the event's participants lock, so two members' first contacts never make two captains. The caller makes sure the
     * member's row holds no online entry of its own and anchors no other team (a row holds one online entry).
     *
     * @return bool the member is the captain now (false: another member is)
     */
    public function claimOnlineCaptain(CompetitionParticipantRound $memberRound, bool $captainHoldsAnEntry = false): bool
    {
        if ($memberRound->team !== $this) {
            throw new \LogicException('Only a member of the team can become its online captain.');
        }

        if ($this->needsOnlineCaptain($captainHoldsAnEntry) === false) {
            return $this->onlineCaptainRound === $memberRound;
        }

        $this->onlineCaptainRound = $memberRound;

        return true;
    }

    /**
     * The captain leaves for another pair/team and nothing was recorded on their row (the caller makes sure): the row is free
     * to be another one's captain, and the next member whose phone writes becomes this team's (ClaimOnlineTeamCaptain)
     */
    public function letGoOfOnlineCaptain(CompetitionParticipantRound $memberRound): void
    {
        if ($this->onlineCaptainRound === $memberRound) {
            $this->onlineCaptainRound = null;
        }
    }

    public function changeDivision(null|CompetitionDivision $division): void
    {
        $this->division = $division;
    }

    /**
     * Free text somebody typed: single spaces, no control characters (a null byte no database takes), empty means no name.
     */
    public static function cleanName(null|string $name): null|string
    {
        $name = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $name ?? ''));

        return $name === '' ? null : $name;
    }

    /**
     * @throws CompetitionTeamNameTooLong
     */
    public function rename(null|string $name): void
    {
        $this->name = self::checkedName($name);
    }

    /**
     * @throws CompetitionTeamNameTooLong
     */
    private static function checkedName(null|string $name): null|string
    {
        $name = self::cleanName($name);

        if ($name !== null && mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new CompetitionTeamNameTooLong();
        }

        return $name;
    }
}
