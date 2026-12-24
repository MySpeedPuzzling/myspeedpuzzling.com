<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * "New gallery" / "Edit gallery" (docs/features/galleries.md §6.2 `_form`) - the visibility only on New (Edit has its
 * own sharing card on `my_gallery`)
 */
final class GalleryFormData
{
    #[Assert\NotBlank(message: 'form_message.gallery_title', normalizer: 'trim')]
    #[Assert\Length(max: GalleryLimits::TITLE_MAX)]
    public null|string $title = null;

    #[Assert\Length(max: GalleryLimits::DESCRIPTION_MAX)]
    public null|string $description = null;

    public GalleryVisibility $visibility = GalleryVisibility::OnlyMe;
}
