<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionType;

/**
 * What API v1 accepts for a collection's type, icon and colour (docs/features/collections/types-and-look.md): the form's
 * choices, nothing else - "wishlist" waits like in the form. Used by the inputs' Choice constraints, so anything else is
 * a 422 naming the allowed values.
 */
final class CollectionLookValues
{
    /**
     * @return list<string>
     */
    public static function types(): array
    {
        return array_map(static fn (CollectionType $type): string => $type->value, CollectionType::offered());
    }

    /**
     * @return list<string>
     */
    public static function icons(): array
    {
        return array_map(static fn (CollectionIcon $icon): string => $icon->value, CollectionIcon::cases());
    }

    /**
     * @return list<string>
     */
    public static function colors(): array
    {
        return array_map(static fn (CollectionColor $color): string => $color->value, CollectionColor::cases());
    }
}
