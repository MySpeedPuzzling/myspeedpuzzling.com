<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledPublicPage;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Throwable;

/**
 * Who gets Puzzled 2026, the year-in-review story (live for everybody since 2026-12-11, the flag PUZZLED_2026 retired -
 * docs/features/feature_flags.md "Retired"): every signed-in player their own story (a year without a solve yet too -
 * the community's year and an invitation, Jan 2026-12-19), a guest the community's year ending in "sign in to see
 * your own", an admin also any player's year read-only (`?as=`), anybody - a guest too - the opt-in public pages their
 * owners opened. The single decision point:
 * every controller, menu row, banner and share link asks here (Twig: puzzled_visible()), nothing else decides.
 * A card image needs no session: its signed URL (PuzzledCardSignature) is the card's gate; the community's card is
 * nobody's and served to anybody (isCommunityCardServed()).
 * The site stops leading there after ENTRIES_LAST_DAY (areEntriesInSeason()); the story and its address stay.
 */
readonly final class PuzzledFeature
{
    /**
     * The last day of the ways in: the cards on Home, the own profile, the public homepage and the apps' welcome page, and the
     * account menu's row. The viewer's own day, so not the moment the facts freeze (RecapFreshness::freezesAt(), one for all)
     */
    public const string ENTRIES_LAST_DAY = '2027-01-15';

    /** The site's home zone: a guest's, and a player's who has not said theirs */
    private const string HOME_TIMEZONE = 'Europe/Prague';

    public function __construct(
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The viewer's own story: every signed-in player (an admin too)
     */
    public function isVisibleTo(null|PlayerProfile $viewer): bool
    {
        return $viewer !== null || $this->isAdmin();
    }

    /**
     * The community's story (the same URL as the own story): a guest - signed out - gets the community's year and a way to
     * sign in for their own; a signed-in viewer always gets their own year instead
     */
    public function isCommunityStoryFor(null|PlayerProfile $viewer): bool
    {
        return $viewer === null && $this->isAdmin() === false;
    }

    /**
     * Whether the site still leads to the story: through ENTRIES_LAST_DAY by the viewer's own calendar, a guest's in Prague
     */
    public function areEntriesInSeason(null|PlayerProfile $viewer): bool
    {
        return $this->clock->now()->setTimezone(self::zone($viewer?->timezone))->format('Y-m-d') <= self::ENTRIES_LAST_DAY;
    }

    /**
     * The colour slide's mosaic of an owner's year (puzzled_mosaic): asked by the story page itself, with the session -
     * the owner's own story, or an admin, whose `?as=` preview shows the mosaic too
     */
    public function isMosaicServedTo(null|PlayerProfile $viewer, string $ownerId): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return $viewer !== null && strtolower($viewer->playerId) === strtolower($ownerId);
    }

    /**
     * One player's public page for this request (the page itself and its colour picture): the owner opened it - turned
     * on, and public or confirmed the warning as a private player (an admin too sees only an opened page here; any other
     * year only through the `?as=` preview) - and no block stands between the owner and the viewer, either way. Whether
     * the owner has a story at all is the page's own check.
     */
    public function isPublicPageOpenTo(PuzzledPublicPage $page): bool
    {
        return $page->isOpen && $page->blockedWithViewer === false;
    }

    /**
     * The community's share card (puzzled_community_card): served to anybody, no session asked - it draws only the
     * community snapshot's totals and its podium of puzzles, the same bytes for everyone, and the apps download it
     * without cookies. Its URL carries the card's version: only the current card is drawn.
     */
    public function isCommunityCardServed(): bool
    {
        return true;
    }

    public function isAdmin(): bool
    {
        return $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS);
    }

    private static function zone(null|string $timezone): DateTimeZone
    {
        try {
            return new DateTimeZone($timezone ?? self::HOME_TIMEZONE);
        } catch (Throwable) {
            return new DateTimeZone(self::HOME_TIMEZONE);
        }
    }
}
