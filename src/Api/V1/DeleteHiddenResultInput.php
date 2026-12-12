<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;

#[ApiResource(
    shortName: 'DeleteHiddenResult',
    operations: [
        new Delete(
            uriTemplate: '/v1/me/hidden-results/{hiddenResultId}',
            openapi: new OpenApiOperation(
                tags: ['My Results & Solving Times'],
                summary: 'Delete a hidden result - it is never shown',
                description: 'The website\'s "Delete" in "Hidden for now" (docs/features/hidden-results.md) - the token owner\'s own hidden results only; '
                    . 'anybody else\'s (a co-puzzler\'s included) is a 404. It never was a result, so it leaves no tombstone in GET /api/v1/me/solving-times/deleted. '
                    . 'A 404 also means it is gone already - deleted, or shown meanwhile (then DELETE /api/v1/me/solving-times/{id} deletes the result).',
                responses: [
                    '204' => new OpenApiResponse(description: 'Deleted.'),
                    '404' => new OpenApiResponse(description: 'Unknown id, gone (shown or deleted), or somebody else\'s.'),
                ],
            ),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_SOLVING-TIMES:WRITE')",
            output: false,
            // No state provider for this DTO resource - without read: false, ReadProvider 404s before the processor runs
            read: false,
            processor: DeleteHiddenResultProcessor::class,
        ),
    ],
)]
final class DeleteHiddenResultInput
{
}
