<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why an album's item is or is not shown to others - the owner's page `my_gallery` greys every item that is not, with
 * the reason as its badge (docs/features/galleries.md §3.2 "Two owner views"). Decided in SQL by
 * GetGalleryManageItems, in this order; `Shown` is exactly the guest's listing (GetSharedResultPhotos::ofGallery()).
 */
enum GalleryItemState: string
{
    case Shown = 'shown';
    /** The owner was edited out of the result's pair/team after adding it (D3) - Remove */
    case NotYours = 'not_yours';
    /** Every photo of the result was taken off */
    case NoPhoto = 'no_photo';
    case NeedsVerification = 'needs_verification';
    /** The puzzle is hidden until its reveal (`hide_until` / `hide_image_until`), or its round without the box picture still runs (UnboxedRoundPhotosHold) */
    case HiddenPuzzle = 'hidden_puzzle';
    /** The owner tracked it and keeps its "Show to others" switch off */
    case OnlyYou = 'only_you';
    /** A pair/team result somebody else added: its switch is theirs */
    case TeammateDecides = 'teammate_decides';
    /** Another player of its pair/team keeps their profile private (the switch is on) */
    case PrivateTeammate = 'private_teammate';

    public function isShown(): bool
    {
        return $this === self::Shown;
    }
}
