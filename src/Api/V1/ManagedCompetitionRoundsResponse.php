<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;

#[ApiResource(
    shortName: 'ManagedCompetitionRounds',
    operations: [
        new Get(
            uriTemplate: '/v1/competitions/{competitionId}/manage/rounds',
            cacheHeaders: ['public' => false, 'no_store' => true, 'vary' => ['Content-Type', 'Authorization', 'Origin']],
            openapi: new OpenApiOperation(
                tags: ['Competition management'],
                summary: 'The rounds of a competition you organise, with every puzzle\'s reveal state',
                description: 'For the competition\'s organisers only (whoever may edit it on the website: its creator, maintainers, the series\' and '
                    . 'the organization\'s team) - a PAT, or an OAuth2 user token with competitions:write. Lists the secret puzzles too, exactly as the '
                    . 'round puzzles page does. Each round carries its stopwatch and reveals_on_stopwatch_start: the round_puzzle_ids a stopwatch start '
                    . 'with reveal_puzzles: true would reveal right now - send them back as expected_round_puzzle_ids. Anybody else gets a 404, also for '
                    . 'a competition that does not exist.',
                responses: [
                    '200' => new OpenApiResponse(description: 'The rounds, by start.'),
                    '403' => new OpenApiResponse(description: 'Not a PAT and not a user token with competitions:write.'),
                    '404' => new OpenApiResponse(description: 'Unknown competition, or not one the token\'s player organises.'),
                ],
            ),
            security: ManagedCompetitionAccess::SECURITY,
            provider: ManagedCompetitionRoundsResponseProvider::class,
        ),
    ],
)]
final class ManagedCompetitionRoundsResponse
{
    /** @var list<ManagedRoundResponse> */
    public array $rounds;

    /**
     * @param list<ManagedRoundResponse> $rounds
     */
    public function __construct(
        public string $competitionId,
        array $rounds,
    ) {
        $this->rounds = $rounds;
    }
}
