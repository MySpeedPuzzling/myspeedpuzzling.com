<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GalleryItemState;

/**
 * The finishes of an album whose photos others are not shown (docs/features/galleries.md §4.1 "The prompt"), split by
 * what the owner can do about it:
 * - (a) `switchable`: finishes the owner tracked with "Show to others" off - "Show these photos to others?" switches
 *   them on (ShowResultsPhotosToOthers);
 * - (b) `othersDecide`: pair/team finishes somebody else added (their switch), or with a teammate who keeps their profile
 *   private - explained in one line, never counted to the owner;
 * - (c) `waiting`: a puzzle hidden until its reveal, or a finish needing verification - explained in one line.
 * Built from the owner's page's items (GetGalleryManageItems), so the prompt, the owner's bar and the page's badges
 * always agree.
 */
readonly final class GalleryShareReadiness
{
    /**
     * @param list<string> $switchableResultIds
     */
    public function __construct(
        public array $switchableResultIds,
        public int $switchablePhotos,
        public bool $othersDecide,
        public bool $waiting,
    ) {
    }

    /**
     * @param list<GalleryManageItem> $items
     */
    public static function fromItems(array $items): self
    {
        $switchable = [];
        $photos = 0;
        $othersDecide = false;
        $waiting = false;

        foreach ($items as $item) {
            switch ($item->state) {
                case GalleryItemState::OnlyYou:
                    $switchable[] = $item->resultId;
                    $photos += count($item->photos);
                    break;
                case GalleryItemState::TeammateDecides:
                case GalleryItemState::PrivateTeammate:
                    $othersDecide = true;
                    break;
                case GalleryItemState::NeedsVerification:
                case GalleryItemState::HiddenPuzzle:
                    $waiting = true;
                    break;
                default:
                    break;
            }
        }

        return new self($switchable, $photos, $othersDecide, $waiting);
    }

    public function switchableFinishes(): int
    {
        return count($this->switchableResultIds);
    }

    public function hasSwitchable(): bool
    {
        return $this->switchableResultIds !== [];
    }
}
