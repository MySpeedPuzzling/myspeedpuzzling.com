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
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * The organiser's override for ONE entry of a league round (docs/features/leagues/README.md "Who is which team"): it
 * beats every participant-level rule. `entrant` = the team this entry counts for (a one-off substitute for another team
 * of the same division, a team row without people); null = "this entry is not in the league". `week` = the week a
 * make-up entry counts for (null = its round's week; SET NULL when the week goes). Exactly one of `participantRound`
 * (a solo entry, `participant_round:<id>`) and `team` (a pair/team entry, `team:<id>`) is set; the entry's delete
 * cascades it. An entry moved to another round keeps its override, which is ignored while that round is not in the
 * league. One per entry per league.
 */
#[Entity]
#[UniqueConstraint(name: 'league_entry_link_participant_round_unique', columns: ['league_id', 'participant_round_id'])]
#[UniqueConstraint(name: 'league_entry_link_team_unique', columns: ['league_id', 'team_id'])]
class LeagueEntryLink
{
    /**
     * @throws LogicException unless exactly one entry is given
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionParticipantRound $participantRound,
        // Changed only by regroupedInto() - the pair/team was regrouped into another team of the same round
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionTeam $team,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|LeagueEntrant $entrant,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $substitute = false,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|LeagueWeek $week = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $createdByPlayer = null,
    ) {
        if (($participantRound === null) === ($team === null)) {
            throw new LogicException('A league entry link names exactly one entry: a participant round or a team.');
        }

        // Only an entry that counts for a team can be a substitute for it
        $this->substitute = $entrant !== null && $substitute;
    }

    /**
     * The organiser changed the override - as a fresh write.
     */
    public function change(null|LeagueEntrant $entrant, bool $substitute, null|LeagueWeek $week, DateTimeImmutable $now, null|Player $by): void
    {
        $this->entrant = $entrant;
        $this->substitute = $entrant !== null && $substitute;
        $this->week = $week;
        $this->createdAt = $now;
        $this->createdByPlayer = $by;
    }

    /**
     * MergeLeagueEntrants: the override moves with the team merged into another one.
     */
    public function mergedInto(LeagueEntrant $entrant): void
    {
        $this->entrant = $entrant;
    }

    /**
     * The participants import / sheet regrouped the team: its people now form another team of the same round, which
     * keeps the organiser's override (ParticipantImportApplier) - a team link only.
     */
    public function regroupedInto(CompetitionTeam $team): void
    {
        if ($this->team === null) {
            throw new LogicException('Only a team entry is regrouped.');
        }

        $this->team = $team;
    }

    public function entryRef(): RoundEntryRef
    {
        if ($this->participantRound !== null) {
            return $this->participantRound->entryRef();
        }

        assert($this->team !== null);

        return $this->team->entryRef();
    }
}
