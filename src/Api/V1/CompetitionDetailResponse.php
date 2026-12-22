<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

#[ApiResource(
    shortName: 'CompetitionDetail',
    operations: [
        new Get(
            uriTemplate: '/v1/competitions/{id}',
            openapi: new OpenApiOperation(tags: ['Competitions']),
            security: "is_granted('IS_AUTHENTICATED_FULLY')",
            provider: CompetitionDetailResponseProvider::class,
        ),
    ],
)]
final class CompetitionDetailResponse
{
    /** @var array<CompetitionRoundResponse> */
    public array $rounds;

    /**
     * @param array<CompetitionRoundResponse> $rounds
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $shortcut,
        public null|string $slug,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $logo,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $logoUrl,
        public null|string $description,
        public null|string $location,
        public null|string $countryCode,
        public bool $isOnline,
        public null|string $dateFrom,
        public null|string $dateTo,
        public null|string $link,
        public null|string $registrationLink,
        public null|string $resultsLink,
        array $rounds,
        public null|CompetitionSeriesSummaryResponse $series = null,
        // The logo the website shows for it: `logo` (its own), else its series', else its publicly visible organization's
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $effectiveLogo = null,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $effectiveLogoUrl = null,
    ) {
        $this->rounds = $rounds;
    }
}
