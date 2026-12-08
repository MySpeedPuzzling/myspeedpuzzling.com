<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The Community page's People section: Most followed and New faces, at most GetSpotlightPeople::LIMIT each
 * (docs/features/players-page/README.md; Most active is GetMostActivePeople since docs/features/home-feed/). The list
 * keys are the "Browse all" directory's sorts.
 */
readonly final class SpotlightPeople
{
     public const string MOST_FOLLOWED = 'followed';
    public const string NEW_FACES = 'newest';

    /**
     * @param list<SpotlightPerson> $mostFollowed
     * @param list<SpotlightPerson> $newFaces
     */
    public function __construct(
        public array $mostFollowed,
        public array $newFaces,
    ) {
    }
}
