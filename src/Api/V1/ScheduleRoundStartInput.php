<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'ScheduleRoundStart',
    operations: [
        new Post(
            uriTemplate: '/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/schedule',
            status: 200,
            openapi: new OpenApiOperation(
                tags: ['Competition management'],
                summary: 'Schedule the round stopwatch start (a countdown)',
                description: 'The website\'s "Start in 10 s" / "Start at": exactly one of countdown_seconds (1-3600; the next whole second at least that far ahead) '
                    . 'or starts_at (ISO 8601 with its offset - a time without an offset is refused). Every device counts down to it. A countdown already '
                    . 'scheduled is moved. reveal_puzzles + expected_round_puzzle_ids as on start: the puzzles are revealed at the scheduled moment, '
                    . 'still hidden until then.',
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
final class ScheduleRoundStartInput
{
    use StopwatchRevealFields;

    public null|string $startsAt = null;

    public null|int $countdownSeconds = null;

    #[Assert\Callback]
    public function validateOneMoment(ExecutionContextInterface $context): void
    {
        if (($this->startsAt === null) === ($this->countdownSeconds === null)) {
            $context->buildViolation('Send exactly one of starts_at (ISO 8601 with its offset) or countdown_seconds.')
                ->atPath('starts_at')
                ->addViolation();

            return;
        }

        if ($this->startsAt !== null && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{3})?)?(Z|[+-]\d{2}:?\d{2})$/', trim($this->startsAt)) !== 1) {
            $context->buildViolation('starts_at must be an ISO 8601 moment with its offset, e.g. 2026-12-20T19:00:00+01:00.')
                ->atPath('starts_at')
                ->addViolation();
        }

        if ($this->countdownSeconds !== null && ($this->countdownSeconds < 1 || $this->countdownSeconds > 3600)) {
            $context->buildViolation('countdown_seconds must be 1 to 3600.')
                ->atPath('countdown_seconds')
                ->addViolation();
        }
    }
}
