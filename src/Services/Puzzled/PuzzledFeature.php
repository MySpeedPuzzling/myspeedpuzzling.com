<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledPublicPage;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who gets Puzzled 2026, the year-in-review story (flag PUZZLED_2026, docs/features/feature_flags.md): admins always,
 * every other signed-in player only while the flag is on; the opt-in public pages only while the flag is on (admins
 * always), a guest too, and only the pages their owners opened. The single decision point - every controller, menu row, banner, card URL and share link asks here (Twig:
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
     * The opt-in public pages at all (puzzled_public): anybody, a guest too, while the flag is on; only an admin while
     * dark. Asked before a code is looked up, so a refused viewer learns nothing about it. isPublicPageOpenTo() decides
     * one page on top.
     */
    public function isPublicPageVisible(): bool
    {
        return $this->puzzled2026 || $this->isAdmin();
    }

    /**
     * One player's public page for this request (the page itself and its colour picture): the pages are visible at all
     * (isPublicPageVisible()), the owner opened it - turned on, and public or confirmed the warning as a private player
     * (an admin too sees only an opened page here; any other year only through the `?as=` preview) - and no block
     * stands between the owner and the viewer, either way. Whether the owner has a story at all is the page's own check.
     */
    public function isPublicPageOpenTo(PuzzledPublicPage $page): bool
    {
        return $this->isPublicPageVisible() && $page->isOpen && $page->blockedWithViewer === false;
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
