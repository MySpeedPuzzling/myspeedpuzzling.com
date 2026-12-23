<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * What the player card offers this viewer to do with the player - Favorite and Compare, decided from the viewer's own
 * profile row, so it costs no statement (docs/features/players-page/README.md)
 */
readonly final class PlayerCardActions
{
    /**
     * @param null|'on'|'off'|'sign_in' $favorite null on one's own card
     * @param null|'open'|'add'|'sign_in' $compare null on one's own card
     * @param null|string $comparedWith `with` of the comparison of the two (ComparisonSubjectRef::toString(), the viewer
     *                                  first); null for a guest and on one's own card
     */
    private function __construct(
        public bool $isOwn,
        public null|string $favorite,
        public null|string $compare,
        public string $comparisonRef,
        public null|string $comparedWith,
    ) {
    }

    public static function decide(PlayerProfile $player, null|PlayerProfile $viewer): self
    {
        $ref = ComparisonSubjectRef::player($player->playerId);

        if ($viewer === null) {
            return new self(false, 'sign_in', 'sign_in', $ref->toString(), null);
        }

        if ($viewer->playerId === $player->playerId) {
            return new self(true, null, null, $ref->toString(), null);
        }

        return new self(
            isOwn: false,
            favorite: in_array($player->playerId, $viewer->favoritePlayers, true) ? 'on' : 'off',
            compare: $viewer->comparisonLineUp->contains($ref) ? 'open' : 'add',
            comparisonRef: $ref->toString(),
            comparedWith: ComparisonSubjectRef::player($viewer->playerId)->toString() . ',' . $ref->toString(),
        );
    }
}
