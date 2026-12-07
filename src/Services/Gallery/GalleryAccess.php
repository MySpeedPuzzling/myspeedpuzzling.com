<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who sees a player's gallery - the one rule of docs/features/galleries.md §3.2, decided from the one GalleryView row
 * (its block, allow-list and chosen flags folded in) with no further statement. Fails closed:
 *
 * | visibility | owner | chosen person | other signed-in | guest |
 * |---|---|---|---|---|
 * | only_me | yes | no | no | no |
 * | chosen | yes | not blocked either way and (owner public or viewer on the allow list) | no | no |
 * | link | yes | not blocked | not blocked | yes |
 * | profile | yes | as other signed-in | owner unmasked for them (public, or on the allow list) and not blocked | owner public |
 * | hidden by moderators | yes | no | no | no |
 *
 * - A private owner's `link` opens only while they confirmed the warning (`link_shared_while_private`) - a link they
 *   shared before turning private answers 404 until they confirm or stop.
 * - Reached by id (GalleryResolvedBy::Id: the owner's routes, a report) a `link` gallery is its owner's and the admins'
 *   only: knowing the uuid never opens it. `chosen` and `profile` follow the matrix.
 * - A row read for somebody else than this request's viewer decides nothing (false).
 *
 * Whatever is granted because of who the viewer is (chosen, on the allow list) is noted: the response must never reach
 * a shared cache (SharedGalleryCacheSubscriber). Memoised per request (worker mode: reset()).
 */
final class GalleryAccess implements ResetInterface
{
    private bool $viewerResolved = false;

    private null|string $viewerId = null;

    private bool $shownShared = false;

    public function __construct(
        readonly private Security $security,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * The signed-in player of the website, lower-case; null for guests, cron and API tokens (galleries have no API)
     */
    public function viewerId(): null|string
    {
        if ($this->viewerResolved === false) {
            $this->viewerResolved = true;

            if ($this->security->getUser() instanceof UserAccount) {
                $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
                $this->viewerId = $playerId !== null && Uuid::isValid($playerId) ? strtolower($playerId) : null;
            }
        }

        return $this->viewerId;
    }

    public function canView(GalleryView $gallery, GalleryResolvedBy $resolvedBy): bool
    {
        $viewerId = $this->viewerId();

        if (self::sameViewer($gallery->viewerId, $viewerId) === false) {
            return false;
        }

        if ($gallery->isOwnedBy($viewerId)) {
            return true;
        }

        if ($gallery->hiddenByModerators || $gallery->blockedEitherWay) {
            return false;
        }

        return match ($gallery->visibility) {
            GalleryVisibility::OnlyMe => false,
            GalleryVisibility::Chosen => $this->chosenMayView($gallery, $viewerId),
            GalleryVisibility::Link => match ($resolvedBy) {
                GalleryResolvedBy::Token => $gallery->ownerIsPrivate === false || $gallery->linkSharedWhilePrivate,
                GalleryResolvedBy::Id => $viewerId !== null && $this->security->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            },
            GalleryVisibility::Profile => $this->profileAudienceMayView($gallery, $viewerId),
        };
    }

    /**
     * What a guest with the link may open, whoever asks - the card's rule (§3.2, §5.3): a `link` gallery whose link works
     * (a private owner confirmed it), or a `profile` gallery of a public owner. Nothing of the viewer counts: the card is
     * the same for the owner, an allow-listed friend and a stranger, and a stopped link has no card for its owner either.
     */
    public function isOpenToGuests(GalleryView $gallery): bool
    {
        if ($gallery->hiddenByModerators) {
            return false;
        }

        return match ($gallery->visibility) {
            GalleryVisibility::Link => $gallery->ownerIsPrivate === false || $gallery->linkSharedWhilePrivate,
            GalleryVisibility::Profile => $gallery->ownerIsPrivate === false,
            GalleryVisibility::OnlyMe, GalleryVisibility::Chosen => false,
        };
    }

    /**
     * Only the owner changes a gallery - by its id, never by its token
     */
    public function canEdit(GalleryView $gallery): bool
    {
        $viewerId = $this->viewerId();

        return self::sameViewer($gallery->viewerId, $viewerId) && $gallery->isOwnedBy($viewerId);
    }

    /**
     * True when this request showed somebody a gallery because of who they are: the response must never reach a shared
     * cache (SharedGalleryCacheSubscriber)
     */
    public function hasShownSharedGallery(): bool
    {
        return $this->shownShared;
    }

    /**
     * For readers that select chosen galleries through SQL themselves (the profile row, "Shared with you")
     */
    public function noteSharedGalleryShown(): void
    {
        $this->shownShared = true;
    }

    public function reset(): void
    {
        $this->viewerResolved = false;
        $this->viewerId = null;
        $this->shownShared = false;
    }

    private function chosenMayView(GalleryView $gallery, null|string $viewerId): bool
    {
        // Being chosen never reveals a private profile: a private owner's gallery opens only for their allow list too
        if ($viewerId === null || $gallery->viewerChosen === false || ($gallery->ownerIsPrivate && $gallery->viewerOnAllowList === false)) {
            return false;
        }

        $this->shownShared = true;

        return true;
    }

    private function profileAudienceMayView(GalleryView $gallery, null|string $viewerId): bool
    {
        if ($gallery->ownerIsPrivate === false) {
            return true;
        }

        if ($viewerId === null || $gallery->viewerOnAllowList === false) {
            return false;
        }

        $this->shownShared = true;

        return true;
    }

    private static function sameViewer(null|string $readFor, null|string $viewerId): bool
    {
        return ($readFor === null ? null : strtolower($readFor)) === $viewerId;
    }
}
