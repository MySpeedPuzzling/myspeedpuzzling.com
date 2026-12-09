<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who gets Puzzled 2026, the year-in-review story (flag PUZZLED_2026, docs/features/feature_flags.md): admins always,
 * every other signed-in player only while the flag is on; the opt-in public pages only while the flag is on (admins
 * always). The single decision point - every controller, menu row, banner, card URL and share link asks here (Twig:
 * puzzled_visible()), nothing else decides. While dark everybody but an admin gets a 404 (never a 403, never a
 * redirect: nothing may hint the feature exists). When the flag goes after January, the class stays as the place that
 * says who gets the page.
 */
readonly final class PuzzledFeature
{
    public function __construct(
        private Security $security,
        private bool $puzzled2026,
    ) {
    }

    /**
     * The viewer's own story (and its card images): admins always, a signed-in player while the flag is on
     */
    public function isVisibleTo(null|PlayerProfile $viewer): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return $this->puzzled2026 && $viewer !== null;
    }

    /**
     * A player's own card image, asked by its signed URL (PuzzledCardSignature) - decided by the card's OWNER, never
     * the session: the apps' share bridge downloads it without cookies. While the flag is off only an admin's card is
     * served (the admin's own story shares it); once on, every owner's. A card is the same bytes for whoever asks.
     */
    public function isOwnCardServed(PlayerProfile $owner): bool
    {
        return $this->puzzled2026 || $owner->isAdmin;
    }

    /**
     * Whether this request gets a player's card image: the owner's rule (isOwnCardServed()) or an admin's session - an
     * admin's `?as=` preview shows the previewed player's cards read-only (Jan 2026-12-09: the share step is part of
     * what an admin checks). Safe for caches: while the flag is off a card answers `private, no-store`; once it is on,
     * every owner's card is served anyway.
     */
    public function isCardServedTo(PlayerProfile $owner): bool
    {
        return $this->isOwnCardServed($owner) || $this->isAdmin();
    }

    /**
     * The colour slide's mosaic of an owner's year (puzzled_mosaic): asked by the story page itself, with the session -
     * the owner's own story (the same rule as isVisibleTo()), or an admin, whose `?as=` preview shows the mosaic too
     */
    public function isMosaicServedTo(null|PlayerProfile $viewer, string $ownerId): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return $this->puzzled2026 && $viewer !== null && strtolower($viewer->playerId) === strtolower($ownerId);
    }

    /**
     * The opt-in public page of a player (and its cards): while the flag is on, or to an admin. Whether the owner
     * opted in and whether their profile allows it is the page's own check on top.
     */
    public function isPublicPageVisible(): bool
    {
        return $this->puzzled2026 || $this->isAdmin();
    }

    public function isOn(): bool
    {
        return $this->puzzled2026;
    }

    public function isAdmin(): bool
    {
        return $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }
}
