<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;

#[ApiResource(
    shortName: 'LeagueList',
    operations: [
        new Get(
            uriTemplate: '/v1/leagues',
            openapi: new OpenApiOperation(
                tags: ['Competitions'],
                summary: 'Published leagues',
                description: 'The published leagues whose home (a series or an organization) is publicly visible, by name. A league collects weekly nights of one or more events into one table; its detail is GET /api/v1/leagues/{id}.',
                parameters: [
                    new Parameter(
                        name: 'series',
                        in: 'query',
                        description: 'Only the leagues of this series (an id from GET /api/v1/series).',
                        required: false,
                        schema: ['type' => 'string', 'format' => 'uuid'],
                    ),
                    new Parameter(
                        name: 'organization',
                        in: 'query',
                        description: 'Only the leagues of this organization.',
                        required: false,
                        schema: ['type' => 'string', 'format' => 'uuid'],
                    ),
                ],
            ),
            security: "is_granted('IS_AUTHENTICATED_FULLY')",
            provider: LeagueListResponseProvider::class,
        ),
    ],
)]
final class LeagueListResponse
{
    /** @var array<LeagueListItemResponse> */
    public array $leagues;

    /**
     * @param array<LeagueListItemResponse> $leagues
     */
    public function __construct(
        public int $count,
        array $leagues,
    ) {
        $this->leagues = $leagues;
    }
}
