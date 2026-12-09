<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * The All chip's cards of one 24-hour window, most recent first (FeedPlanner, docs/features/home-feed/ranking.md). A
 * page is a keyset over the planned cards - (moment, first row id) of the last card - so pages of one reading (one page
 * mark) never repeat or skip a card, whatever groups the rows form.
 */
readonly final class FeedPlan
{
    // The rows a page reads and renders in full: a group card inlines its rows (400 made a 614 KB first page)
    public const int MAX_ROWS_PER_PAGE = 150;

    /**
     * @param list<FeedPlannedCard> $cards most recent first
     */
    public function __construct(
        public array $cards,
    ) {
    }

    /**
     * The cards under the keyset (all of them when null) until `$maxCards` cards or `$maxRows` rows (at least one card).
     * `last` = the page's last card (the next page's keyset), `more` = cards are left under it.
     *
     * @return array{cards: list<FeedPlannedCard>, last: null|FeedPlannedCard, more: bool}
     */
    public function page(null|DateTimeImmutable $afterAt, null|string $afterId, int $maxCards, int $maxRows = self::MAX_ROWS_PER_PAGE): array
    {
        $cards = [];
        $rows = 0;
        $more = false;

        foreach ($this->cards as $card) {
            if ($afterAt !== null && $afterId !== null && $card->isBelow($afterAt, $afterId) === false) {
                continue;
            }

            if ($cards !== [] && (count($cards) >= $maxCards || $rows + count($card->rowIds) > $maxRows)) {
                $more = true;

                break;
            }

            $cards[] = $card;
            $rows += count($card->rowIds);
        }

        return ['cards' => $cards, 'last' => $cards[count($cards) - 1] ?? null, 'more' => $more];
    }

    /**
     * Most recent first: the newest row's moment, then the first row id (both descending)
     *
     * @param list<FeedPlannedCard> $cards
     * @return list<FeedPlannedCard>
     */
    public static function sorted(array $cards): array
    {
        usort($cards, static fn (FeedPlannedCard $a, FeedPlannedCard $b): int => [$b->at, $b->firstRowId()] <=> [$a->at, $a->firstRowId()]);

        return $cards;
    }

    public function cardCount(): int
    {
        return count($this->cards);
    }
}
