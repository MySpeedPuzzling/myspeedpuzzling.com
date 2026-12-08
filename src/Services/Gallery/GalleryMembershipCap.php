<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GalleryLock;

/**
 * The 3-gallery cap (docs/features/galleries.md §8, Q 7) - on wherever galleries are, the same on every platform, never
 * gated on the app user agent. CreateGalleryHandler asks capOf(); the pages ask lockOf() for the words of the lock.
 */
readonly final class GalleryMembershipCap
{
    public function __construct(
        private GetPlayerMembership $getPlayerMembership,
        private ClockInterface $clock,
    ) {
    }

    /**
     * How many albums the player may have right now - null = no cap (a member)
     */
    public function capOf(string $playerId): null|int
    {
        try {
            $member = $this->getPlayerMembership->byId($playerId)->isActive($this->clock->now());
        } catch (MembershipNotFound) {
            $member = false;
        }

        return GalleryLimits::forMembership($member);
    }

    /**
     * May the player make one more, and which words say why not. `$member` is what the page knows already (the signed-in
     * profile's active membership): the membership is read only for a non-member at the cap - lapsed or never a member.
     */
    public function lockOf(string $playerId, int $albums, bool $member): GalleryLock
    {
        if ($member || $albums < GalleryLimits::FREE) {
            return GalleryLock::Open;
        }

        try {
            $membership = $this->getPlayerMembership->byId($playerId);
        } catch (MembershipNotFound) {
            return GalleryLock::NeverMember;
        }

        // The profile's flag and the row can disagree for a moment (a grant that just began): the row decides
        return $membership->isActive($this->clock->now()) ? GalleryLock::Open : GalleryLock::Lapsed;
    }
}
