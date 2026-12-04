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
 * `league_division` null = the league has no divisions. A shared round (both divisions in one room) has one row per
 * league division; the team's division decides which table an entry counts in. The round's delete cascades its rows in
 * the database; a round moved to an event outside the league's home stays and the organiser page labels it. Written only by SetLeagueWeeks / AddRoundsToLeague (category and home checked there). At most
 * League::MAX_WEEK_ROUNDS per league.
 *
 * No unique key on (week, round, division) on purpose: SetLeagueWeeks rewrites every row and Doctrine inserts before it
 * deletes, so a plain unique would trip - both handlers dedupe under LeagueLock instead (a deferrable constraint would
 * be the database-side alternative).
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
        #[Column(options: ['default' => false])]
        public bool $makeUp = false,
    ) {
    }
}
