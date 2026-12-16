<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * What the preview card and description of a profile link say (docs/features/profile-link.md). The same for every
 * viewer: it follows the player's OWN privacy setting, never who asks. A private player's facts carry nothing but the id.
 */
readonly final class ProfileCardFacts
{
    /** The median is shown only with more timed solo 500-piece solves than this */
    public const int MEDIAN_NEEDS_MORE_THAN = 5;

    public function __construct(
        public string $playerId,
        public bool $isPrivate,
        public string $code,
        public null|string $name,
        public null|string $country,
        public null|string $avatar,
        public int $puzzles,
        public int $pieces,
        public null|int $median500Seconds,
    ) {
    }

    public static function ofPrivatePlayer(string $playerId, string $code): self
    {
        return new self($playerId, true, $code, null, null, null, 0, 0, null);
    }

    public function displayName(): string
    {
        return PlayerDisplayName::of($this->name, $this->code);
    }

    public function isNewcomer(): bool
    {
        return $this->puzzles === 0;
    }
}
