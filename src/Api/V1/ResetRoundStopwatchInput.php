<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;

#[ApiResource(
    shortName: 'ResetRoundStopwatch',
    operations: [
        new Post(
            uriTemplate: '/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/reset',
            status: 200,
            openapi: new OpenApiOperation(
                tags: ['Competition management'],
                summary: 'Reset the round stopwatch',
                description: 'The website\'s "Reset" - the stopwatch back to not started (a round with online timing starts a fresh run; refused while it has '
                    . 'official results: 409 results_confirmed). Puzzles already revealed stay revealed. Send confirm: true (the website asks first); '
                    . 'without it: 409 confirmation_required.',
                responses: [
                    '200' => new OpenApiResponse(description: 'What happened (outcome) and the round as it is now.'),
                    '403' => new OpenApiResponse(description: 'Not a PAT and not a user token with competitions:write.'),
                    '404' => new OpenApiResponse(description: 'Unknown competition or round, or not one the token\'s player organises.'),
                    '409' => new OpenApiResponse(description: 'Nothing changed - the problem type /errors/<code> says why.'),
                    '422' => new OpenApiResponse(description: 'Invalid input.'),
                ],
            ),
            security: ManagedCompetitionAccess::SECURITY,
            output: ManagedRoundActionResponse::class,
            read: false,
            processor: RoundStopwatchActionProcessor::class,
        ),
    ],
)]
final class ResetRoundStopwatchInput
{
    public bool $confirm = false;
}
