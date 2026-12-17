<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Validator\Constraints\Length;

final class CollectionPuzzleActionFormData
{
    #[Length(max: 100)]
    public null|string $collection = null;

    #[Length(max: 500)]
    public null|string $collectionDescription = null;

    public CollectionVisibility $collectionVisibility = CollectionVisibility::Private;

    // What a collection created by its typed name is for - asked only where the form has the field (`with_type`)
    public CollectionType $collectionType = CollectionType::Owned;

    #[Length(max: 500)]
    public null|string $comment = null;
}
