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
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPointFacts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;

/**
 * One line of points of a ranking (docs/features/leagues/ranking.md): from an official result of a round (`round` +
 * `entry`, made again at every change of the results - RankingRounds), or from a file (`import`). `person` null = it waits
 * for the organiser in "Who is who?" (`waitsBecause`, the likely person) and counts for nobody. The points are hundredths
 * - of a point, or of a percent. `day` is the event's day in its own zone; whether the line still counts (the period, the
 * best N, the round still published and public) is decided when the ranking is read. A deleted round, entry or import
 * takes its lines along in the database.
 */
#[Entity]
#[UniqueConstraint(name: 'league_ranking_point_entry_unique', columns: ['league_id', 'entry_id'])]
class LeagueRankingPoint
{
    public const int EVENT_NAME_MAX_LENGTH = 200;
    public const int NOTE_MAX_LENGTH = 300;
    public const int POINTS_MAX = 100_000_000;
    public const int EVENTS_MAX = 100;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|LeagueRankingPerson $person = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: RankingMatch::class)]
    public null|RankingMatch $matchedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: RankingWait::class)]
    public null|RankingWait $waitsBecause = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|LeagueRankingPerson $likelyPerson = null;

    // Lines of one person with the same key are one event from two sources (RankingDoubles): the lowest rank of those that
    // may be seen counts
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 80, nullable: true)]
    public null|string $doubleKey = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, options: ['default' => 0])]
    public int $doubleRank = 0;

    private function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        // The name as the event or the file has it, and its key (ParticipantNameKey) - another name asks again whose it is
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: LeagueRankingPerson::NAME_MAX_LENGTH)]
        public string $name,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: LeagueRankingSharedName::NAME_KEY_MAX_LENGTH)]
        public string $nameKey,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $day,
        // Hundredths
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public int $points,
        // How many events the line stands for (imported ones only)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT, options: ['default' => 1])]
        public int $events = 1,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|int $place = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|int $fieldSize = null,
        // The puzzle was not finished - the sentence says why a percentage is 0
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $unfinished = false,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionRound $round = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionParticipantRound $entry = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|LeagueRankingImport $import = null,
        // The event as the file names it; a round's event is read with it
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::EVENT_NAME_MAX_LENGTH, nullable: true)]
        public null|string $eventName = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NOTE_MAX_LENGTH, nullable: true)]
        public null|string $note = null,
        // What the file says of the person: the country, and the scope the organiser's answers are kept under
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 2, nullable: true)]
        public null|string $country = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 80, nullable: true)]
        public null|string $importScope = null,
        // The account the file's code names
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $importedPlayer = null,
    ) {
        $this->name = mb_substr($name, 0, LeagueRankingPerson::NAME_MAX_LENGTH);
        $this->nameKey = mb_substr($nameKey, 0, LeagueRankingSharedName::NAME_KEY_MAX_LENGTH);
    }

    public static function ofRound(UuidInterface $id, League $league, CompetitionRound $round, CompetitionParticipantRound $entry, string $name, string $nameKey, DateTimeImmutable $day, RankingPointFacts $facts): self
    {
        return new self($id, $league, $name, $nameKey, $day, $facts->points, 1, $facts->place, $facts->fieldSize, $facts->unfinished, round: $round, entry: $entry);
    }

    public static function imported(UuidInterface $id, LeagueRankingImport $import, RankingImportedLine $line, null|Player $player): self
    {
        return new self(
            $id,
            $import->league,
            $line->name,
            $line->nameKey,
            new DateTimeImmutable($line->day),
            $line->points,
            $line->events,
            $line->place,
            $line->fieldSize,
            import: $import,
            eventName: mb_substr($line->eventName, 0, self::EVENT_NAME_MAX_LENGTH),
            note: $line->note !== null ? mb_substr($line->note, 0, self::NOTE_MAX_LENGTH) : null,
            country: $line->country,
            importScope: $line->scope(),
            importedPlayer: $player,
        );
    }

    /**
     * The round was counted again.
     *
     * @return bool whether anything differs
     */
    public function countedAgain(string $name, string $nameKey, DateTimeImmutable $day, RankingPointFacts $facts): bool
    {
        $name = mb_substr($name, 0, LeagueRankingPerson::NAME_MAX_LENGTH);

        if (
            $this->name === $name
            && $this->day->format('Y-m-d') === $day->format('Y-m-d')
            && $this->points === $facts->points
            && $this->place === $facts->place
            && $this->fieldSize === $facts->fieldSize
            && $this->unfinished === $facts->unfinished
        ) {
            return false;
        }

        $this->name = $name;
        $this->nameKey = mb_substr($nameKey, 0, LeagueRankingSharedName::NAME_KEY_MAX_LENGTH);
        $this->day = $day;
        $this->points = $facts->points;
        $this->place = $facts->place;
        $this->fieldSize = $facts->fieldSize;
        $this->unfinished = $facts->unfinished;

        return true;
    }

    /**
     * The person's name was deleted for good (hidden-names.md "Deleting a name"): the points stay, and the same list
     * brought again leaves the line as it is (RankingListComparison).
     */
    public function deleteName(string $deletedName, string $nameKey): void
    {
        $this->name = $deletedName;
        $this->nameKey = $nameKey;
        $this->country = null;
        $this->importedPlayer = null;
    }

    /**
     * The same row of the list when it is brought again: the line stays and takes what the list says now.
     */
    public function importedAgain(RankingImportedLine $line, null|Player $player): void
    {
        $this->name = mb_substr($line->name, 0, LeagueRankingPerson::NAME_MAX_LENGTH);
        $this->nameKey = mb_substr($line->nameKey, 0, LeagueRankingSharedName::NAME_KEY_MAX_LENGTH);
        $this->points = $line->points;
        $this->events = $line->events;
        $this->place = $line->place;
        $this->fieldSize = $line->fieldSize;
        $this->eventName = mb_substr($line->eventName, 0, self::EVENT_NAME_MAX_LENGTH);
        $this->note = $line->note !== null ? mb_substr($line->note, 0, self::NOTE_MAX_LENGTH) : null;
        $this->country = $line->country;
        $this->importScope = $line->scope();
        $this->importedPlayer = $player;

        if ($this->day->format('Y-m-d') !== $line->day) {
            $this->day = new DateTimeImmutable($line->day);
        }
    }

    /**
     * Whether the row says just what the line has.
     */
    public function says(RankingImportedLine $line, null|string $playerId): bool
    {
        return [$this->name, $this->day->format('Y-m-d'), $this->points, $this->events, $this->place, $this->fieldSize, $this->eventName, $this->note, $this->country, $this->importedPlayer?->id->toString()]
            === [$line->name, $line->day, $line->points, $line->events, $line->place, $line->fieldSize, $line->eventName, $line->note, $line->country, $playerId];
    }

    /**
     * Which event the line is of - one key for every round of it.
     */
    public function importedEventKey(): string
    {
        return RankingImportedLine::eventKeyOf((string) $this->eventName, $this->day->format('Y-m-d'));
    }

    /**
     * @return bool whether anything differs
     */
    public function isDouble(null|string $key, int $rank): bool
    {
        if ($this->doubleKey === $key && $this->doubleRank === $rank) {
            return false;
        }

        $this->doubleKey = $key;
        $this->doubleRank = $rank;

        return true;
    }

    /**
     * @param null|LeagueRankingPerson $maybeToo who else of the ranking the same human may be - asked on "Who is who?"
     */
    public function maybeAlso(null|LeagueRankingPerson $maybeToo): void
    {
        $this->likelyPerson = $maybeToo;
    }

    public function belongsTo(LeagueRankingPerson $person, RankingMatch $match): void
    {
        $this->person = $person;
        $this->matchedBy = $match;
        $this->waitsBecause = null;
        $this->likelyPerson = null;
    }

    public function waits(RankingWait $reason, null|LeagueRankingPerson $likely): void
    {
        $this->person = null;
        $this->matchedBy = null;
        $this->waitsBecause = $reason;
        $this->likelyPerson = $likely;
    }
}
