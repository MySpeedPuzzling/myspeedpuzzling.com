<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPairFound;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;

/**
 * An event that seems to be in a ranking twice - in a list and as a round with published results, or in two lists
 * (docs/features/leagues/ranking.md "One event from two sources"). Found by RankingDoubles whenever lines are counted; the
 * organiser's answer is kept by the events' keys, so it holds when the lines are made again. `people` = how many have
 * points of both now; an answered pair stays with 0.
 */
#[Entity]
#[UniqueConstraint(name: 'league_ranking_event_pair_unique', columns: ['league_id', 'brought_key', 'other_key'])]
class LeagueRankingEventPair
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 10, nullable: true, enumType: RankingPairAnswer::class)]
    public null|RankingPairAnswer $answer = null;

    /**
     * @param array{name: string, day: string, list?: null|string} $brought
     * @param array{name: string, day: string, list?: null|string} $other (list = its list's id, none = published results)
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
        #[Column(length: 80)]
        public string $broughtKey,
        #[Immutable]
        #[Column(length: 80)]
        public string $otherKey,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $brought,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $other,
        // The other one is a round of the site with published results, not a list
        #[Immutable]
        #[Column]
        public bool $isResults,
        // The names are alike: it counts once until the organiser says otherwise; else both count until then
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $alike,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public int $people,
    ) {
    }

    public static function found(UuidInterface $id, League $league, RankingPairFound $pair): self
    {
        return new self($id, $league, $pair->broughtKey, $pair->otherKey, $pair->brought, $pair->other, $pair->isResults, $pair->alike, $pair->people);
    }

    public function foundAgain(RankingPairFound $pair): void
    {
        // jsonb gives the keys back in an order of its own
        if ($this->brought != $pair->brought || $this->other != $pair->other) {
            $this->brought = $pair->brought;
            $this->other = $pair->other;
        }

        $this->alike = $pair->alike;
        $this->people = $pair->people;
    }

    /**
     * Nobody has points of both now - kept for its answer.
     */
    public function gone(): void
    {
        $this->people = 0;
    }

    public function answered(RankingPairAnswer $answer): void
    {
        // Of two lists the newer one counts; there are no results to be preferred to
        $this->answer = $answer === RankingPairAnswer::Brought && $this->isResults === false ? RankingPairAnswer::Same : $answer;
    }

    /**
     * Whether it counts once as it stands.
     */
    public function countsOnce(): bool
    {
        return $this->answer !== null ? $this->answer !== RankingPairAnswer::Both : $this->alike;
    }
}
