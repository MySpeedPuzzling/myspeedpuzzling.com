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

/**
 * A round of an event counted in a league week (J7: a week holds 1..n rounds per division - nights, venues, make-ups).
 * `league_division` null = the league has no divisions; `competition_division` limits it to the entries of one division
 * of the round's event (one round serving two league divisions, "two leagues, one room"), null = every entry. The
 * round's delete cascades its rows in the database; a round moved to an event outside the league's home stays and the
 * organiser page warns. Written only by SetLeagueWeeks / AddRoundsToLeague (category and home checked there). At most
 * League::MAX_WEEK_ROUNDS per league.
 */
#[Entity]
class LeagueWeekRound
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LeagueWeek $week,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|LeagueDivision $leagueDivision = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionDivision $competitionDivision = null,
        #[Immutable]
        #[Column(options: ['default' => false])]
        public bool $makeUp = false,
    ) {
    }
}
