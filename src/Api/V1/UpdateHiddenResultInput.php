<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'UpdateHiddenResult',
    operations: [
        new Patch(
            uriTemplate: '/v1/me/hidden-results/{hiddenResultId}',
            inputFormats: ['json' => ['application/json', 'application/merge-patch+json']],
            openapi: new OpenApiOperation(
                tags: ['My Results & Solving Times'],
                summary: 'Change when a hidden result is shown, or show it now',
                description: 'The website\'s "Change time" and "Show now" (docs/features/hidden-results.md) - the token owner\'s own hidden results only; '
                    . 'anybody else\'s (a co-puzzler\'s included) is a 404. Send exactly one of: hidden_until (ISO 8601 with its offset, 1 minute to 90 days ahead), '
                    . 'hidden_until_round_id (an upcoming round with a start, within 90 days) - the same rules as on create; a result that needed attention waits again - '
                    . 'or release_now: true - saved as a result now, exactly as its moment would. The answer is the hidden result as it is then: '
                    . 'status released (it is a result now, with this id - in /me/results and the lookup), needs_attention (it could not be shown - failure says why) '
                    . 'or waiting (it waits for something first, e.g. a puzzle a competition still keeps secret). Accepts application/json and application/merge-patch+json.',
                responses: [
                    '200' => new OpenApiResponse(description: 'The hidden result as it is now (status released, needs_attention or waiting).'),
                    '404' => new OpenApiResponse(description: 'Unknown id, gone (shown or deleted), or somebody else\'s.'),
                    '422' => new OpenApiResponse(description: 'Not exactly one change, or a refused moment (violation on hidden_until / hidden_until_round_id).'),
                ],
            ),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_SOLVING-TIMES:WRITE')",
            output: HiddenResultResponse::class,
            // No state provider for this DTO resource - the processor finds the row itself (as DeleteSolvingTimeInput)
            read: false,
            processor: UpdateHiddenResultProcessor::class,
        ),
    ],
)]
final class UpdateHiddenResultInput
{
    public null|string $hiddenUntil = null;

    public null|string $hiddenUntilRoundId = null;

    public bool $releaseNow = false;

    #[Assert\Callback]
    public function validateOneChange(ExecutionContextInterface $context): void
    {
        $changes = count(array_filter([$this->hiddenUntil !== null, $this->hiddenUntilRoundId !== null, $this->releaseNow]));

        if ($changes !== 1) {
            $context->buildViolation('Send exactly one of hidden_until, hidden_until_round_id or release_now: true.')
                ->atPath('hidden_until')
                ->addViolation();
        }
    }
}
