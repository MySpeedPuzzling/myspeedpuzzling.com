<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

final class CompetitionListItemResponse
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $shortcut,
        public null|string $slug,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $logo,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $logoUrl,
        public null|string $location,
        public null|string $countryCode,
        public bool $isOnline,
        public null|string $dateFrom,
        public null|string $dateTo,
        public null|string $status,
        public null|string $link,
        public null|string $registrationLink,
        public null|string $resultsLink,
        // The logo the website shows for it: `logo` (its own), else its publicly visible organization's
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $effectiveLogo = null,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $effectiveLogoUrl = null,
    ) {
    }
}
