<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'CreateCollection',
    operations: [
        new Post(
            uriTemplate: '/v1/me/collections',
            openapi: new OpenApiOperation(tags: ['My Collections']),
            security: "is_granted('ROLE_PAT') or is_granted('ROLE_OAUTH2_COLLECTIONS:WRITE')",
            output: CollectionResponse::class,
            processor: CreateCollectionProcessor::class,
        ),
    ],
)]
final class CreateCollectionInput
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

    /**
     * "owned" (My puzzles), "ordered", "to_do", "practice", "sold" or "list" (Just a list). Left out = "owned".
     */
    #[Assert\Choice(callback: [CollectionLookValues::class, 'types'], message: 'Unknown type "{{ value }}". Allowed: {{ choices }}.')]
    public null|string $type = null;

    /**
     * One of the fixed icons (Bootstrap Icons names, e.g. "flag", "truck"). Left out = the type's icon.
     */
    #[Assert\Choice(callback: [CollectionLookValues::class, 'icons'], message: 'Unknown icon "{{ value }}". Allowed: {{ choices }}.')]
    public null|string $icon = null;

    /**
     * "coral", "orange", "gold", "green", "teal", "blue", "indigo", "purple", "pink" or "grey". Left out = the type's colour.
     */
    #[Assert\Choice(callback: [CollectionLookValues::class, 'colors'], message: 'Unknown color "{{ value }}". Allowed: {{ choices }}.')]
    public null|string $color = null;
}
