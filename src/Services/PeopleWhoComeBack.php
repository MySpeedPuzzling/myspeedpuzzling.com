<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Value\ComparisonKind;
use SpeedPuzzling\Web\Value\ComparisonLimits;
use SpeedPuzzling\Web\Value\ComparisonSubjectRef;

/**
 * May somebody who leaves a list of the player come back to it with Undo (docs/features/undo.md "People")? Only through every
 * gate that adding them passes, or a removal would be a way around it. The controller asks before it offers Undo, the handler
 * asks again when it is tapped; the limits of a list and who owns it are the handler's.
 */
readonly final class PeopleWhoComeBack
{
    public function __construct(
        private GetUserBlocks $getUserBlocks,
        private GetPlayerMembership $getPlayerMembership,
        private ComparisonSubjectVisibility $comparisonSubjectVisibility,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The private profile and its list are for members, taking somebody off is for everybody.
     */
    public function toPrivateProfile(string $ownerId, string $personId): bool
    {
        return $this->isMember($ownerId) && $this->hasBlocked($ownerId, $personId) === false;
    }

    /**
     * @param null|string $collectionId null = the main collection; every other one is for members
     */
    public function toCollection(string $ownerId, null|string $collectionId, string $personId): bool
    {
        return ($collectionId === null || $this->isMember($ownerId)) && $this->hasBlocked($ownerId, $personId) === false;
    }

    public function toGallery(string $ownerId, string $personId): bool
    {
        return $this->hasBlocked($ownerId, $personId) === false;
    }

    public function toFavorites(string $playerId, string $personId): bool
    {
        return $this->hasBlocked($playerId, $personId) === false;
    }

    /**
     * @param list<ComparisonSubjectRef> $refs
     * @param int $lineUpThen how many the line-up has with them
     */
    public function toComparison(string $ownerId, ComparisonKind $kind, array $refs, int $lineUpThen): bool
    {
        return $lineUpThen <= ComparisonLimits::forMembership($this->isMember($ownerId))
            && array_all($refs, fn (ComparisonSubjectRef $ref): bool => $this->comparisonSubjectVisibility->availableKind($ownerId, $ref) === $kind);
    }

    /**
     * Only a block the player made themselves: it takes the person off some of these lists. That the person blocks the player, or
     * that an admin keeps the two apart, must not be given away by a refusal - such a row is stored and means nothing, as when
     * somebody is added (ShareGalleryWithHandler).
     */
    private function hasBlocked(string $playerId, string $personId): bool
    {
        return $this->getUserBlocks->hasBlockedThemselves($playerId, $personId);
    }

    private function isMember(string $playerId): bool
    {
        try {
            return $this->getPlayerMembership->byId($playerId)->isActive($this->clock->now());
        } catch (MembershipNotFound) {
            return false;
        }
    }
}
