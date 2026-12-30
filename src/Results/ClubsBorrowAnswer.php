<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Who on an organization's team answered an ask, and when (docs/features/collections/organization-collections.md O25).
 * Without a name: answered before that was kept, the account is gone, or the person is private to whoever reads it. A librarian
 * reads the organization's name in place of anybody else's (O30).
 */
final readonly class ClubsBorrowAnswer
{
    public function __construct(
        public DateTimeImmutable $at,
        public bool $isViewer,
        private null|string $playerName,
        private null|string $playerCode,
        private null|string $organizationName = null,
    ) {
    }

    public function displayName(): null|string
    {
        return $this->playerCode === null ? $this->organizationName : PlayerDisplayName::of($this->playerName, $this->playerCode);
    }
}
