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
            openapi: new OpenApiOperation(
                tags: ['My Collections'],
                description: 'Changes one of the token owner\'s collections. name is always sent. Every other field left out stays as it is '
                    . '(since 2026-12-28 description and visibility too; before, leaving them out removed the description and made the collection private). '
                    . 'description: null removes the description.',
            ),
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
    use TellsWhatWasSent;

    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    public string $name = '';

    /**
     * Left out = unchanged, null = removed.
     */
    #[Assert\Length(max: 500)]
    public null|string $description; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    /**
     * "public", "private" or "shared" (only the people you choose on the website see it - the list of people is
     * managed there). Left out = unchanged, anything else is stored as "private".
     */
    public string $visibility; // @phpstan-ignore property.uninitialized (left out = wasSent() is false)

    /**
     * "owned" (My puzzles), "ordered", "to_do", "practice", "sold" or "list" (Just a list). Left out = unchanged.
     */
    #[Assert\Choice(callback: [CollectionLookValues::class, 'types'], message: 'Unknown type "{{ value }}". Allowed: {{ choices }}.')]
    public null|string $type = null;

    /**
     * One of the fixed icons (Bootstrap Icons names, e.g. "flag", "truck"). Left out = unchanged; the type's own icon = follow the type again.
     */
    #[Assert\Choice(callback: [CollectionLookValues::class, 'icons'], message: 'Unknown icon "{{ value }}". Allowed: {{ choices }}.')]
    public null|string $icon = null;

    /**
     * "coral", "orange", "gold", "green", "teal", "blue", "indigo", "purple", "pink" or "grey". Left out = unchanged; the type's own colour = follow the type again.
     */
    #[Assert\Choice(callback: [CollectionLookValues::class, 'colors'], message: 'Unknown color "{{ value }}". Allowed: {{ choices }}.')]
    public null|string $color = null;
}
