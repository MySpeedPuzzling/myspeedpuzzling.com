<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * How a collection looks: its icon and colour - the member's own choice, else what its type brings
 * (docs/features/collections/types-and-look.md "Look"). Stored as null = the type's default, so changing the type changes
 * the look until the member picks their own. The main collection looks like "My puzzles" unless restyled.
 */
readonly final class CollectionLook
{
    private function __construct(
        public CollectionIcon $icon,
        public CollectionColor $color,
    ) {
    }

    public static function of(CollectionType $type, null|CollectionIcon $icon, null|CollectionColor $color): self
    {
        return new self($icon ?? $type->defaultIcon(), $color ?? $type->defaultColor());
    }

    public static function ofMainCollection(null|CollectionIcon $icon, null|CollectionColor $color): self
    {
        return self::of(CollectionType::Owned, $icon, $color);
    }

    /**
     * What is stored: the member's own pick, null where it is what the type brings anyway - so a radio left at the
     * type's default keeps following the type (the form can not uncheck a radio, API v1 sends the default to reset)
     *
     * @return array{null|CollectionIcon, null|CollectionColor}
     */
    public static function stored(CollectionType $type, null|CollectionIcon $icon, null|CollectionColor $color): array
    {
        return [
            $icon === $type->defaultIcon() ? null : $icon,
            $color === $type->defaultColor() ? null : $color,
        ];
    }

    /**
     * From stored values (null or a value of a removed icon or colour = the default)
     */
    public static function fromStored(null|string $type, null|string $icon, null|string $color): self
    {
        return self::of(
            CollectionType::tryFrom($type ?? '') ?? CollectionType::Owned,
            CollectionIcon::tryFrom($icon ?? ''),
            CollectionColor::tryFrom($color ?? ''),
        );
    }

    /**
     * The looks of every collection a picker offers, by id - the main collection under Collection::SYSTEM_ID. Built from
     * what the page has read already (no statement of its own).
     *
     * @param iterable<CollectionOverview> $collections
     * @return array<string, array{icon: string, color: string}>
     */
    public static function pickerLooks(iterable $collections, PlayerProfile $owner): array
    {
        $looks = [Collection::SYSTEM_ID => $owner->mainCollectionLook()->toArray()];

        foreach ($collections as $collection) {
            if ($collection->collectionId !== null) {
                $looks[$collection->collectionId] = $collection->look()->toArray();
            }
        }

        return $looks;
    }

    /**
     * For the pickers' script (assets/tom_select_default_option.js)
     *
     * @return array{icon: string, color: string}
     */
    public function toArray(): array
    {
        return ['icon' => $this->icon->cssClass(), 'color' => $this->color->hex()];
    }
}
