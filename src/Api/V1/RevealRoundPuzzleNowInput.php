<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;

#[ApiResource(
    shortName: 'RevealRoundPuzzleNow',
    operations: [
        new Post(
            uriTemplate: '/v1/competitions/{competitionId}/manage/round-puzzles/{roundPuzzleId}/reveal',
            status: 200,
            openapi: new OpenApiOperation(
                tags: ['Competition management'],
                summary: 'Reveal one secret round puzzle now',
                description: 'The website\'s "Reveal now" on the round puzzles page - the same action, for the competition\'s organisers only. '
                    . 'Send confirm: true (the website asks "Reveal this puzzle now? Everyone will see it right away."). When another round keeps '
                    . 'the puzzle hidden everywhere else for longer (held_by_another_round on the puzzle), this reveals it on this round only and '
                    . 'needs confirm_held_by_another_round: true as well. Without them: 409 and nothing is revealed. A puzzle already revealed '
                    . 'is answered 200 with outcome already_revealed and nothing changes.',
                responses: [
                    '200' => new OpenApiResponse(description: 'outcome revealed or already_revealed, and the round as it is now.'),
                    '403' => new OpenApiResponse(description: 'Not a PAT and not a user token with competitions:write.'),
                    '404' => new OpenApiResponse(description: 'Unknown competition or round puzzle, or not one the token\'s player organises.'),
                    '409' => new OpenApiResponse(description: 'A confirmation is missing (type /errors/confirmation_required or /errors/held_by_another_round) - nothing was revealed.'),
                ],
            ),
            security: ManagedCompetitionAccess::SECURITY,
            output: ManagedRoundActionResponse::class,
            read: false,
            processor: RevealRoundPuzzleNowProcessor::class,
        ),
    ],
)]
final class RevealRoundPuzzleNowInput
{
    public bool $confirm = false;

    public bool $confirmHeldByAnotherRound = false;
}
