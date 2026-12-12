<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;

#[ApiResource(
    shortName: 'StartRoundStopwatch',
    operations: [
        new Post(
            uriTemplate: '/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/start',
            status: 200,
            openapi: new OpenApiOperation(
                tags: ['Competition management'],
                summary: 'Start the round stopwatch now (or resume a stopped one)',
                description: 'The website\'s "Start" on the stopwatch control page. With reveal_puzzles: true the round\'s puzzles waiting for the stopwatch start '
                    . '(reveal mode stopwatch) are revealed at that moment - only when expected_round_puzzle_ids is exactly that list now '
                    . '(the round\'s reveals_on_stopwatch_start), else 409 reveal_changed_meanwhile and nothing starts. Without reveal_puzzles nothing is revealed. '
                    . 'A start of a running stopwatch changes nothing and reveals nothing (outcome already_running).',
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
final class StartRoundStopwatchInput
{
    use StopwatchRevealFields;
}
