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
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A league (docs/features/leagues/README.md): the same teams come back week after week and their results add up. It
 * collects rounds of one or many events of its home into weeks (LeagueWeek, LeagueWeekRound) and has its own teams
 * (LeagueEntrant) linked to the events' participants (LeagueEntrantLink). Nothing of an event is written by a league.
 *
 * Exactly one home - a series or an organization; the constructor and moveHome() refuse anything else (a generated
 * migration carries no CHECK). The home's foreign keys have no ON DELETE: a home with a league is not deleted
 * (DeleteOrganizationHandler, DeleteCompetitionSeriesHandler refuse it). The slug is unique over the site, generated on
 * create and kept on rename. `rules` is LeagueRules::toArray(), read whole through rules().
 */
#[Entity]
class League
{
    public const int NAME_MAX_LENGTH = 80;
    public const int DESCRIPTION_MAX_LENGTH = 2000;
    public const int MAX_DIVISIONS = 12;
    public const int MAX_GROUPS = 12;
    public const int MAX_WEEKS = 60;
    /** The rounds of a league - one shared by several divisions counts once */
    public const int MAX_WEEK_ROUNDS = 400;
    public const int MAX_ENTRANTS = 2000;

    /**
     * @var array<mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB)]
    public array $rules;

    // The public page's "Puzzles this season" shows the fastest teams of each puzzle under it (league-division-puzzles,
    // default on) - a page setting, not scoring, so never inside `rules`. Changed only through showPuzzleTopTimes()
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => true])]
    public bool $puzzleTopTimes = true;

    // Who sees the puzzle plan (docs/features/leagues/puzzle-plan.md) - the organisers alone unless they choose otherwise.
    // Changed only through showPlanTo()
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: LeaguePlanVisibility::class, options: ['default' => 'organisers'])]
    public LeaguePlanVisibility $planVisibility = LeaguePlanVisibility::Organisers;

    // A season of weeks, or a ranking of people over time (docs/features/leagues/ranking.md) - chosen when the league is
    // made (ranking()), never changed
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: LeagueKind::class, options: ['default' => 'season'])]
    public LeagueKind $kind = LeagueKind::Season;

    // A ranking only: when its lines of points last changed - the page says it, and it keys the guests' cache
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $rankingChangedAt = null;

    /**
     * @throws LeagueHomeInvalid
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH)]
        public string $name,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 100, unique: true)]
        public string $slug,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|CompetitionSeries $series,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Organization $organization,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 16, enumType: RoundCategory::class)]
        public RoundCategory $category,
        LeagueRules $rules,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $createdByPlayer = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $description = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $publishedAt = null,
    ) {
        self::checkHome($series, $organization);
        $this->rules = $rules->toArray();
    }

    /**
     * A ranking of people over time instead of a season: solo, with rules of its own in the same column.
     *
     * @throws LeagueHomeInvalid
     */
    public static function ranking(
        UuidInterface $id,
        string $name,
        string $slug,
        null|CompetitionSeries $series,
        null|Organization $organization,
        RankingRules $rules,
        DateTimeImmutable $createdAt,
        null|Player $createdByPlayer = null,
        null|string $description = null,
    ): self {
        $league = new self($id, $name, $slug, $series, $organization, RoundCategory::Solo, new LeagueRules(), $createdAt, $createdByPlayer, $description);
        $league->kind = LeagueKind::Rolling;
        $league->rules = $rules->toArray();

        return $league;
    }

    /**
     * The organiser's name, trimmed, control characters as spaces.
     *
     * @throws LeagueInputRefused for an empty or too long one
     */
    public static function cleanName(string $name, string $field = 'name', int $maxLength = self::NAME_MAX_LENGTH): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));

        if ($name === '') {
            throw new LeagueInputRefused($field, LeagueInputRefused::EMPTY);
        }

        if (mb_strlen($name) > $maxLength) {
            throw new LeagueInputRefused($field, LeagueInputRefused::TOO_LONG);
        }

        return $name;
    }

    /**
     * @throws LeagueInputRefused for a too long one
     */
    public static function cleanDescription(null|string $description): null|string
    {
        $description = trim(str_replace("\r\n", "\n", (string) $description));

        if ($description === '') {
            return null;
        }

        if (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new LeagueInputRefused('description', LeagueInputRefused::TOO_LONG);
        }

        return $description;
    }

    public function rules(): LeagueRules
    {
        return LeagueRules::fromArray($this->rules);
    }

    /**
     * Divisions from the event (moving-divisions.md Part 1) - read from the stored value alone, never a refusal.
     */
    public function divisionsFromEvent(): bool
    {
        return $this->isRanking() === false && ($this->rules[LeagueRules::DIVISIONS_FROM] ?? null) === LeagueDivisionsFrom::Event->value;
    }

    /**
     * The league's rules with other plain settings of divisions (SetLeagueDivisionSettings).
     */
    public function changeRules(LeagueRules $rules): void
    {
        $this->rules = $rules->toArray();
    }

    public function edit(string $name, null|string $description, RoundCategory $category, LeagueRules $rules): void
    {
        $this->name = $name;
        $this->description = $description;
        $this->category = $category;
        $this->rules = $rules->toArray();
    }

    /**
     * Its series' or its organization's
     */
    public function homeName(): string
    {
        return $this->series->name ?? $this->organization->name ?? '';
    }

    public function isRanking(): bool
    {
        return $this->kind === LeagueKind::Rolling;
    }

    public function rankingRules(): RankingRules
    {
        return RankingRules::fromArray($this->rules);
    }

    public function editRanking(string $name, null|string $description, RankingRules $rules): void
    {
        $this->name = $name;
        $this->description = $description;
        $this->rules = $rules->toArray();
    }

    public function rankingChanged(DateTimeImmutable $now): void
    {
        $this->rankingChangedAt = $now;
    }

    /**
     * Only when the organiser sets one - a rename keeps the address.
     */
    public function changeSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    /**
     * @throws LeagueHomeInvalid
     */
    public function moveHome(null|CompetitionSeries $series, null|Organization $organization): void
    {
        self::checkHome($series, $organization);
        $this->series = $series;
        $this->organization = $organization;
    }

    /**
     * Publishing again keeps the first moment.
     */
    public function publish(DateTimeImmutable $now): void
    {
        $this->publishedAt ??= $now;
    }

    public function unpublish(): void
    {
        $this->publishedAt = null;
    }

    public function showPuzzleTopTimes(bool $show): void
    {
        $this->puzzleTopTimes = $show;
    }

    public function showPlanTo(LeaguePlanVisibility $visibility): void
    {
        $this->planVisibility = $visibility;
    }

    public function isPublished(): bool
    {
        return $this->publishedAt !== null;
    }

    /**
     * @throws LeagueHomeInvalid
     */
    private static function checkHome(null|CompetitionSeries $series, null|Organization $organization): void
    {
        if (($series === null) === ($organization === null)) {
            throw new LeagueHomeInvalid();
        }
    }
}
