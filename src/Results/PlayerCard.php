<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\SkillTier;

/**
 * The numbers and facts of the player card on the Players page (docs/features/players-page/README.md): one row of
 * community_player_stats with the player's skill tier and two counts that have a page behind them. Who the player is comes
 * from GetPlayerProfile, which also decides whether the viewer may see them.
 */
readonly final class PlayerCard
{
    /**
     * @param null|list<int> $monthlySolves 12 calendar months, oldest first, the current month last - loaded for
     *                                      members only (null otherwise)
     */
    public function __construct(
        public int $solvedTotal,
        public int $piecesTotal,
        // The two best times are for the partner request e-mail (SendPartnerRequestEmailHandler), the card shows none
        public null|int $best500Seconds,
        public null|int $best1000Seconds,
        public null|DateTimeImmutable $lastSolvedAt,
        public null|array $monthlySolves,
        public bool $rankingOptedOut,
        // Skill tier on 500 pieces; null when none yet or opted out of rankings - shown to members only
        public null|SkillTier $skillTier,
        // Puzzles the viewer and the player have both solved alone with a time; 0 for a guest and on one's own card
        public int $bothSolvedCount,
        // Rows of the player's sell/swap list; 0 for a seller banned from the marketplace
        public int $forSaleCount,
    ) {
    }

    /**
     * @param array{
     *     solved_total: int|string,
     *     pieces_total: int|string,
     *     best500_seconds: null|int|string,
     *     best1000_seconds: null|int|string,
     *     last_solved_at: null|string,
     *     monthly_solves: null|string,
     *     ranking_opted_out: bool,
     *     skill_tier: null|int|string,
     *     both_solved: int|string,
     *     for_sale: int|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $monthly = null;

        if ($row['monthly_solves'] !== null) {
            /** @var mixed $decoded */
            $decoded = json_decode($row['monthly_solves'], true);
            $monthly = is_array($decoded)
                ? array_values(array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $decoded))
                : [];
        }

        return new self(
            solvedTotal: (int) $row['solved_total'],
            piecesTotal: (int) $row['pieces_total'],
            best500Seconds: $row['best500_seconds'] === null ? null : (int) $row['best500_seconds'],
            best1000Seconds: $row['best1000_seconds'] === null ? null : (int) $row['best1000_seconds'],
            lastSolvedAt: $row['last_solved_at'] === null ? null : new DateTimeImmutable($row['last_solved_at']),
            monthlySolves: $monthly,
            rankingOptedOut: $row['ranking_opted_out'],
            skillTier: $row['skill_tier'] === null ? null : SkillTier::tryFrom((int) $row['skill_tier']),
            bothSolvedCount: (int) $row['both_solved'],
            forSaleCount: (int) $row['for_sale'],
        );
    }

    /**
     * The busiest month of the activity strip, so the bars scale to it (at least 1, an empty year draws flat bars).
     */
    public function busiestMonth(): int
    {
        return max([1, ...($this->monthlySolves ?? [])]);
    }

    /**
     * The strip's bars with their months: the stats cron runs every 15 minutes, so its last month is the current one.
     *
     * @return list<array{month: DateTimeImmutable, solved: int}> oldest first
     */
    public function activity(DateTimeImmutable $now): array
    {
        $monthlySolves = $this->monthlySolves ?? [];
        // The 15th at noon: the month stays the same whichever timezone formats it
        $currentMonth = $now->modify('first day of this month')->setTime(12, 0)->modify('+14 days');
        $count = count($monthlySolves);
        $bars = [];

        foreach ($monthlySolves as $index => $solved) {
            $bars[] = [
                'month' => $currentMonth->modify(sprintf('-%d months', $count - 1 - $index)),
                'solved' => $solved,
            ];
        }

        return $bars;
    }
}
