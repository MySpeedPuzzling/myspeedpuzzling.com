<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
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
            parameters: [
                'table' => new QueryParameter(
                    key: 'table',
                    schema: ['type' => 'string'],
                    description: 'Only for a league shown in parts ("parts" in the answer - each side ranked on its own, a table of everybody): the key of the part to answer. Left out or unknown = the first part.',
                ),
                'round' => new QueryParameter(
                    key: 'round',
                    schema: ['type' => 'integer', 'minimum' => 1],
                    description: 'With the part "everybody": the position of a week - adds "round_ranking", everybody of that week in one ranking. Ignored elsewhere, and for a week without published results.',
                ),
            ],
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

    /** @var null|array<LeaguePartResponse> */
    #[Context(normalizationContext: ['skip_null_values' => true])]
    public null|array $parts;

    /**
     * @param array<LeagueWeekResponse> $weeks
     * @param array<LeagueTableResponse> $tables
     * @param array<LeagueSideTableResponse> $sideTables
     * @param array<LeagueAwardResponse> $awards
     * @param null|array<LeaguePartResponse> $parts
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
        // The table across the divisions (moving-divisions.md Part 3) - left out when the league has none
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|LeagueOverallResponse $overall = null,
        // A league shown in parts (side-tables.md): the part this answer is of and all of them - left out otherwise
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|string $part = null,
        null|array $parts = null,
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|LeagueRoundRankingResponse $roundRanking = null,
    ) {
        $this->parts = $parts;
        $this->weeks = $weeks;
        $this->tables = $tables;
        $this->sideTables = $sideTables;
        $this->awards = $awards;
    }
}
