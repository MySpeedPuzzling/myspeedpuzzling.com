<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * A maintainer of an artist page as the page shows them - "On MySpeedPuzzling: <player>" (docs/features/artists/
 * README.md "P6"): public profiles the viewer may see only (GetArtistMaintainers::onPage()).
 */
readonly final class ArtistPageMaintainer
{
    public function __construct(
        public string $playerId,
        public null|string $name,
        public string $code,
        public null|string $avatar,
        public null|CountryCode $country,
    ) {
    }
}
