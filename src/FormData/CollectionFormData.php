<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Validator\Constraints as Assert;

final class CollectionFormData
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    public null|string $name = null;

    #[Assert\Length(max: 500)]
    public null|string $description = null;

    public CollectionVisibility $visibility = CollectionVisibility::Private;

    // Preselected by every collection picker (docs/features/collections/default-collection.md); unticked = the system collection
    public bool $isDefault = false;

    // docs/features/collections/types-and-look.md - members only, like the collection itself
    #[Assert\NotNull]
    public null|CollectionType $type = CollectionType::Owned;

    // Null = what the type brings (CollectionLook)
    public null|CollectionIcon $icon = null;

    public null|CollectionColor $color = null;

    /**
     * "Only people I choose": the people, saved in the same submit (ShareCollectionWith / StopSharingCollectionWith)
     *
     * @var array<string>
     */
    #[Assert\All([new Assert\Uuid(strict: false)])]
    public array $players = [];

    public static function fromCollectionOverview(CollectionOverview $collection): self
    {
        $data = new self();
        $data->name = $collection->name;
        $data->description = $collection->description;
        $data->visibility = $collection->visibility;
        $data->type = $collection->type ?? CollectionType::Owned;
        $data->icon = $collection->icon;
        $data->color = $collection->color;

        return $data;
    }
}
