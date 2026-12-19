<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Symfony\Component\Serializer\Attribute\Context;

#[ApiResource(
    shortName: 'LeagueDetail',
    operations: [
        new Get(
            uriTemplate: '/v1/leagues/{id}',
            openapi: new OpenApiOperation(
                tags: ['Competitions'],
                summary: 'A league and its tables',
                description: 'A published league of a publicly visible home - the same tables as its public page: one per division, with each team\'s weeks, the sides and the award lines. Only nights whose results are published count. Every value comes raw in its table\'s format (seconds, points, basis_points, count, hundredths) and as text. 404 for an unpublished league or a hidden home.',
            ),
            // A strategy without params is `{}`, never `[]` (LeagueRuleChoiceResponse::$params)
            normalizationContext: ['preserve_empty_objects' => true],
            security: "is_granted('IS_AUTHENTICATED_FULLY')",
            provider: LeagueDetailResponseProvider::class,
        ),
    ],
)]
final class LeagueDetailResponse
{
    /** @var array<LeagueWeekResponse> */
    public array $weeks;

    /** @var array<LeagueTableResponse> */
    public array $tables;

    /** @var array<LeagueSideTableResponse> */
    public array $sideTables;

    /** @var array<LeagueAwardResponse> */
    public array $awards;

    // The table across the divisions (moving-divisions.md Part 3) - left out when the league has none
    #[Context(normalizationContext: ['skip_null_values' => true])]
    public null|LeagueOverallResponse $overall;

    /**
     * @param array<LeagueWeekResponse> $weeks
     * @param array<LeagueTableResponse> $tables
     * @param array<LeagueSideTableResponse> $sideTables
     * @param array<LeagueAwardResponse> $awards
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $category,
        public null|string $description,
        public LeagueHomeResponse $home,
        public LeagueRulesResponse $rules,
        array $weeks,
        array $tables,
        array $sideTables,
        array $awards,
        null|LeagueOverallResponse $overall = null,
    ) {
        $this->weeks = $weeks;
        $this->tables = $tables;
        $this->sideTables = $sideTables;
        $this->awards = $awards;
        $this->overall = $overall;
    }
}
