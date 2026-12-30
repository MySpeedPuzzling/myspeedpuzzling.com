<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How far a list was opened when its page was left (assets/kept_rows.js): which list, how many rows from its top and, on a
 * board, around the viewer's own row. Only a size: which rows come is the list's own query, as on any other request.
 *
 * And the filters that are private, so never in the address (docs/design-system/filters.md "Back brings them again"): a
 * collection's id, the own fields as codes (OwnFieldFilter). The list checks them as it checks a tap.
 */
final readonly class KeptRows
{
    /**
     * Measured 2026-12-25 on real-sized lists, a slow phone's processor: 500 results or times are on the screen after more
     * than 2 s, 200 after 1.3, the first page after 0.8. A list opened further comes back at its last row (back_in_place.js)
     */
    public const int UP_TO = 200;

    public function __construct(
        /** The list's own key (its filters and order): another list starts from its top */
        public string $list,
        public int $rows,
        public int $above = 0,
        public int $below = 0,
        public null|string $collection = null,
        /** @var array<string, string> field id => spec */
        public array $ownFields = [],
        /** It stood with the line "Opened with your filters from last time." */
        public bool $asLastTime = false,
    ) {
    }

    /**
     * @param array<string, string> $ownFields
     */
    public static function capped(string $list, int $rows, int $above, int $below, null|string $collection = null, array $ownFields = [], bool $asLastTime = false): self
    {
        $rows = max(0, min($rows, self::UP_TO));
        $below = max(0, min($below, self::UP_TO - $rows));
        $above = max(0, min($above, self::UP_TO - $rows - $below));

        return new self($list, $rows, $above, $below, $collection, $ownFields, $asLastTime);
    }

    /**
     * A leaderboard's window as it stands, null while nothing was opened
     */
    public static function ofBoard(string $list, LeaderboardWindow $window): null|self
    {
        $opened = $window->limit() > LeaderboardWindow::BOARD_TOP_ROWS
            || $window->aboveOwnRow() > LeaderboardWindow::NEIGHBOURS
            || $window->belowOwnRow() > LeaderboardWindow::NEIGHBOURS;

        return $opened ? new self($list, $window->limit(), $window->aboveOwnRow(), $window->belowOwnRow()) : null;
    }

    /**
     * For the attribute `data-kept-rows` of the list that is $name
     */
    public function attribute(string $name): string
    {
        $kept = ['of' => $name, 'list' => $this->list, 'rows' => $this->rows, 'above' => $this->above, 'below' => $this->below];

        if ($this->collection !== null) {
            $kept['collection'] = $this->collection;
        }

        if ($this->ownFields !== []) {
            $kept['own'] = $this->ownFields;
        }

        if ($this->asLastTime) {
            $kept['asLastTime'] = true;
        }

        return json_encode(
            $kept,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
