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
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A person of a ranking over time (docs/features/leagues/ranking.md "People"): one per player account and league, or a
 * person known by name only - which lines are whose is RankingWhoIsWho's. `name` is the organiser's - the participant's name of
 * the newest result, else the imported one - never the profile's: a private player keeps it, and nothing else of them is
 * shown. `shownName` = the organiser's own words for the public page (two people of one name: "Anna K., Brno"). Written
 * only under LeagueLock.
 */
#[Entity]
#[UniqueConstraint(name: 'league_ranking_person_player_unique', columns: ['league_id', 'player_id'])]
class LeagueRankingPerson
{
    public const int NAME_MAX_LENGTH = 200;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH)]
        public string $name,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH, nullable: true)]
        public null|string $shownName = null,
        // The organiser connected the account; otherwise it came with a line and goes with it
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $accountByOrganiser = false,
    ) {
        $this->name = self::cut($name);
    }

    public function rename(string $name): void
    {
        $this->name = self::cut($name);
    }

    /**
     * The person's name was deleted for good (hidden-names.md "Deleting a name") - also the one the organiser chose to show
     */
    public function deleteName(string $deletedName): void
    {
        $this->name = $deletedName;
        $this->shownName = null;
        $this->unlinkAccount();
    }

    public function linkAccount(Player $player, bool $byOrganiser = false): void
    {
        $this->player = $player;
        $this->accountByOrganiser = $byOrganiser;
    }

    /**
     * The account is being deleted, or no line carries it any more - what the organiser wrote stays, by name.
     */
    public function unlinkAccount(): void
    {
        $this->player = null;
        $this->accountByOrganiser = false;
    }

    /**
     * @param null|string $shownName null = the name as it is recorded
     */
    public function showAs(null|string $shownName): void
    {
        $shownName = $shownName !== null ? self::cut($shownName) : null;
        $this->shownName = $shownName !== '' ? $shownName : null;
    }

    private static function cut(string $name): string
    {
        return mb_substr(trim($name), 0, self::NAME_MAX_LENGTH);
    }
}
