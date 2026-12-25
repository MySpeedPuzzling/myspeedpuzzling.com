<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How far a list was opened when its page was left (assets/kept_rows.js): which list, how many rows from its top and, on a
 * board, around the viewer's own row. Only a size: which rows come is the list's own query, as on any other request.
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
    ) {
    }

    public static function capped(string $list, int $rows, int $above, int $below): self
    {
        $rows = max(0, min($rows, self::UP_TO));
        $below = max(0, min($below, self::UP_TO - $rows));
        $above = max(0, min($above, self::UP_TO - $rows - $below));

        return new self($list, $rows, $above, $below);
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
        return json_encode(
            ['of' => $name, 'list' => $this->list, 'rows' => $this->rows, 'above' => $this->above, 'below' => $this->below],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
