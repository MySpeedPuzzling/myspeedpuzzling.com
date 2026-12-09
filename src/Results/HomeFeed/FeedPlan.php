<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The planned All chip of one 24-hour window, block by block (FeedPlanner, docs/features/home-feed/ranking.md). A page
 * takes whole 2-hour blocks until it holds about 25 cards and ends at a block's start - a time edge, never a page
 * number - so a later change (a photo made public, a new follow) can move a row between its own card and its block's
 * group, never to another page: no row repeats or goes missing.
 */
readonly final class FeedPlan
{
    // The rows a page reads and renders in full: a group card inlines its rows, so rows are the page's weight. 400 made
    // a 614 KB first page on production (2026-12-09, ~100 ms of Twig); 150 keeps the first page light - the next one
    // is asked for 1.5 screens ahead
    public const int MAX_ROWS_PER_PAGE = 150;

    /**
     * @param array<int, list<FeedPlannedCard>> $blocks block start (unix) => its cards, newest block first
     */
    public function __construct(
        public array $blocks,
    ) {
    }

    /**
     * The blocks under `$edge` (all of them when null) until the page holds at least `$minCards` cards or `$maxRows`
     * rows (a busy evening's groups inline every leftover row - the page stays light), at least one block, in reading
     * order. `bottom` = where the page ends (the next page's edge), `more` = blocks are left under it.
     *
     * @return array{cards: list<FeedPlannedCard>, bottom: null|DateTimeImmutable, more: bool}
     */
    public function page(null|DateTimeImmutable $edge, int $minCards, int $maxRows = self::MAX_ROWS_PER_PAGE): array
    {
        $edgeAt = $edge?->getTimestamp();
        $cards = [];
        $rows = 0;
        $bottom = null;
        $more = false;

        foreach ($this->blocks as $blockStart => $blockCards) {
            if ($edgeAt !== null && $blockStart >= $edgeAt) {
                continue;
            }

            if ($cards !== [] && (count($cards) >= $minCards || $rows >= $maxRows)) {
                $more = true;

                break;
            }

            foreach ($blockCards as $card) {
                // An edge inside a block (a cursor of the feed before planning): only what lies under it
                if ($edgeAt === null || $card->at->getTimestamp() < $edgeAt) {
                    $cards[] = $card;
                    $rows += count($card->rowIds);
                }
            }

            $bottom = (new DateTimeImmutable('@' . $blockStart))->setTimezone(new DateTimeZone('UTC'));
        }

        return ['cards' => self::order($cards), 'bottom' => $bottom, 'more' => $more];
    }

    /**
     * Every card of the plan, in reading order
     *
     * @return list<FeedPlannedCard>
     */
    public function all(): array
    {
        return self::order(array_merge([], ...array_values($this->blocks)));
    }

    public function cardCount(): int
    {
        return array_sum(array_map('count', $this->blocks));
    }

    /**
     * Split first, then rank: the cards new since the seen mark, then the ones seen before; each part by moment + lift
     * (ties: newer, a finish before a group, the row id), then the diversity pass. A lift never crosses the part.
     *
     * @param list<FeedPlannedCard> $cards
     * @return list<FeedPlannedCard>
     */
    public static function order(array $cards): array
    {
        $new = array_values(array_filter($cards, static fn (FeedPlannedCard $card): bool => $card->isNew));
        $seen = array_values(array_filter($cards, static fn (FeedPlannedCard $card): bool => $card->isNew === false));

        return [...self::diversify(self::sorted($new)), ...self::diversify(self::sorted($seen))];
    }

    /**
     * @param list<FeedPlannedCard> $cards
     * @return list<FeedPlannedCard>
     */
    public static function sorted(array $cards): array
    {
        usort($cards, static fn (FeedPlannedCard $a, FeedPlannedCard $b): int => [$b->sortKey(), $b->at, self::typeRank($a), $b->firstRowId()]
            <=> [$a->sortKey(), $a->at, self::typeRank($b), $a->firstRowId()]);

        return $cards;
    }

    /**
     * Never three cards of one player in a row, never two cards of one puzzle side by side: swap with the next card that
     * fits, at most 3 places down
     *
     * @param list<FeedPlannedCard> $cards
     * @return list<FeedPlannedCard>
     */
    public static function diversify(array $cards): array
    {
        $count = count($cards);

        for ($i = 1; $i < $count; $i++) {
            $actor = $cards[$i]->actorId;
            $puzzle = $cards[$i]->puzzleId;
            $run = $i >= 2 && $actor !== null && $actor === $cards[$i - 1]->actorId && $actor === $cards[$i - 2]->actorId;
            $twin = $puzzle !== null && $puzzle === $cards[$i - 1]->puzzleId;

            if ($run === false && $twin === false) {
                continue;
            }

            for ($j = $i + 1; $j < min($i + 4, $count); $j++) {
                $candidate = $cards[$j];

                if (
                    ($candidate->actorId === null || $candidate->actorId !== $cards[$i - 1]->actorId)
                    && ($candidate->puzzleId === null || $candidate->puzzleId !== $cards[$i - 1]->puzzleId)
                ) {
                    [$cards[$i], $cards[$j]] = [$cards[$j], $cards[$i]];

                    break;
                }
            }
        }

        return array_values($cards);
    }

    private static function typeRank(FeedPlannedCard $card): int
    {
        return match ($card->type) {
            FeedCard::BUSY, FeedCard::PUZZLE_GROUP => 1,
            FeedCard::MORE => 2,
            default => 0,
        };
    }
}
