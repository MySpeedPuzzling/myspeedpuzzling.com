<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The holder of a collection, who is on an organization's team, gives the collection to the organization
 * (docs/features/collections/organization-collections.md): its puzzles become the club's, managed by the whole team.
 */
readonly final class AttachCollectionToOrganization
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public string $organizationId,
    ) {
    }
}
