<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Who is behind a fold: everybody once, and up to two of them the reader may see
 */
final readonly class NotificationFoldPeople
{
    /**
     * @param int $count everybody, the named ones too
     * @param int $puzzles on how many puzzles they were faster, 0 for applause
     * @param list<array{id: string, name: string, avatar: null|string, country: null|CountryCode}> $named the newest first
     */
    public function __construct(
        public int $count,
        public int $puzzles = 0,
        public array $named = [],
    ) {
    }

    /**
     * @param array{unnamed: bool, player_id: string, player_name: null|string, player_code: string, player_avatar: null|string, player_country: null|string, ...} $row
     */
    public function with(array $row): self
    {
        if ($row['unnamed']) {
            return $this;
        }

        return new self($this->count, $this->puzzles, [...$this->named, [
            'id' => $row['player_id'],
            'name' => PlayerDisplayName::of($row['player_name'], $row['player_code']),
            'avatar' => $row['player_avatar'],
            'country' => CountryCode::fromCode($row['player_country']),
        ]]);
    }

    public function others(): int
    {
        return $this->count - count($this->named);
    }
}
