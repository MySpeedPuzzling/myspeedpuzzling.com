<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionTeamNameTooLong;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * A pair/team of one round - the round entry of a duo/team round, carrying its official result (HasOfficialResult).
 */
#[Entity]
class CompetitionTeam
{
    use HasOfficialResult;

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

    public function entryRef(): RoundEntryRef
    {
        return RoundEntryRef::team($this->id->toString());
    }

    /**
     * The member row that holds the team's online entry now (docs/features/online-competitions/join-link.md §3.3) - null
     * while there is none, or the captain is no longer one of the team (taken out of it, moved to another team, the person
     * removed from the event or put on its waitlist - OnlineTeamEntrants reads the same rule in SQL): then the next member
     * whose phone makes contact becomes the captain.
     */
    public function onlineCaptain(): null|CompetitionParticipantRound
    {
        $captain = $this->onlineCaptainRound;

        if ($captain === null || $captain->team !== $this || $captain->participant->isGoing() === false) {
            return null;
        }

        return $captain;
    }

    /**
     * The member becomes the team's online captain - only while the team has none (onlineCaptain()), so a captain is set
     * once and never replaced by another member (ClaimOnlineTeamCaptain, the joiner in stream C). Under the event's
     * participants lock, so two members' first contacts never make two captains.
     *
     * @return bool the member is the captain now (false: another member already is)
     */
    public function claimOnlineCaptain(CompetitionParticipantRound $memberRound): bool
    {
        if ($memberRound->team !== $this) {
            throw new \LogicException('Only a member of the team can become its online captain.');
        }

        $captain = $this->onlineCaptain();

        if ($captain !== null) {
            return $captain === $memberRound;
        }

        $this->onlineCaptainRound = $memberRound;

        return true;
    }

    public function changeDivision(null|CompetitionDivision $division): void
    {
        $this->division = $division;
    }

    /**
     * Free text typed by an organizer: single spaces, empty means no name.
     */
    public static function cleanName(null|string $name): null|string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name ?? ''));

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
