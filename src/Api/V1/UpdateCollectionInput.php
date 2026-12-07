<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'UpdateCollection',
    operations: [
        new Put(
            uriTemplate: '/v1/me/collections/{collectionId}',
            openapi: new OpenApiOperation(tags: ['My Collections']),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_COLLECTIONS:WRITE')",
            output: CollectionResponse::class,
            // No state provider exists for this DTO resource - without read: false,
            // ReadProvider resolves null state and 404s before the processor runs.
            read: false,
            processor: UpdateCollectionProcessor::class,
        ),
    ],
)]
final class UpdateCollectionInput
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    public string $name = '';

    #[Assert\Length(max: 500)]
    public null|string $description = null;

    /**
     * "public", "private" or "shared" (only the people you choose on the website see it - the list of people is
     * managed there). Anything else is stored as "private".
     */
    public string $visibility = 'private';
}
