<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Validator\Constraints as Assert;

final class EditSystemCollectionFormData
{
    #[Assert\NotBlank]
    public null|CollectionVisibility $visibility = null;

    // Members only (docs/features/collections/types-and-look.md "Look"); null = the look of "My puzzles"
    public null|CollectionIcon $icon = null;

    public null|CollectionColor $color = null;

    public static function fromVisibility(CollectionVisibility $visibility, null|CollectionIcon $icon = null, null|CollectionColor $color = null): self
    {
        $data = new self();
        $data->visibility = $visibility;
        $data->icon = $icon;
        $data->color = $color;

        return $data;
    }
}
