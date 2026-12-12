<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;

#[ApiResource(
    shortName: 'CancelRoundStart',
    operations: [
        new Post(
            uriTemplate: '/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/cancel',
            status: 200,
            openapi: new OpenApiOperation(
                tags: ['Competition management'],
                summary: 'Cancel a scheduled start',
                description: 'The website\'s "Cancel the start": a countdown called off before its moment (a reveal it would have made is taken back). '
                    . 'Once the round runs it is refused (409 too_late_to_cancel). Send an empty object.',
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
final class CancelRoundStartInput
{
}
