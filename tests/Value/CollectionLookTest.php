<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;

/**
 * A collection's look (docs/features/collections/types-and-look.md "Look"): the fixed icons and colours, the type's
 * default, and a white icon that reads on every colour.
 */
final class CollectionLookTest extends TestCase
{
    /**
     * @return iterable<string, array{CollectionColor}>
     */
    public static function colors(): iterable
    {
        foreach (CollectionColor::cases() as $color) {
            yield $color->value => [$color];
        }
    }

    /**
     * WCAG 2 contrast of white text on the colour - the tile's icon and the picker's tick are white
     */
    #[DataProvider('colors')]
    public function testWhiteReadsOnTheColour(CollectionColor $color): void
    {
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $color->hex());
        self::assertGreaterThanOrEqual(4.5, self::contrastWithWhite($color->hex()), $color->value . ' ' . $color->hex());
    }

    public function testTheSetsAreTheMockUps(): void
    {
        self::assertCount(24, array_unique(array_map(static fn (CollectionIcon $icon): string => $icon->cssClass(), CollectionIcon::cases())));
        self::assertCount(10, array_unique(array_map(static fn (CollectionColor $color): string => $color->hex(), CollectionColor::cases())));
    }

    public function testEveryTypeBringsItsOwnLook(): void
    {
        $looks = [];

        foreach (CollectionType::cases() as $type) {
            $look = CollectionLook::of($type, null, null);
            self::assertSame($type->defaultIcon(), $look->icon);
            self::assertSame($type->defaultColor(), $look->color);
            $looks[] = $look->icon->value . $look->color->value;
        }

        self::assertCount(count(CollectionType::cases()), array_unique($looks), 'Two types look the same');
        self::assertSame(CollectionIcon::Collection, CollectionLook::ofMainCollection(null, null)->icon);
        self::assertSame(CollectionColor::Coral, CollectionLook::ofMainCollection(null, null)->color);
    }

    public function testAnOwnPickWinsAndTheDefaultIsStoredAsNothing(): void
    {
        $look = CollectionLook::of(CollectionType::ToDo, CollectionIcon::Moon, null);
        self::assertSame(CollectionIcon::Moon, $look->icon);
        self::assertSame(CollectionColor::Indigo, $look->color);

        // What equals the type's default follows the type from then on
        self::assertSame([null, CollectionColor::Pink], CollectionLook::stored(CollectionType::ToDo, CollectionIcon::Flag, CollectionColor::Pink));
        self::assertSame([CollectionIcon::Flag, null], CollectionLook::stored(CollectionType::Ordered, CollectionIcon::Flag, CollectionColor::Teal));

        // A stored value nobody knows any more = the default, never an error
        $look = CollectionLook::fromStored('to_do', 'unicorn', 'neon');
        self::assertSame(CollectionIcon::Flag, $look->icon);
        self::assertSame(CollectionColor::Indigo, $look->color);
        self::assertSame(CollectionIcon::Collection, CollectionLook::fromStored(null, null, null)->icon);
    }

    public function testTheFormOffersEveryTypeInItsOrder(): void
    {
        self::assertSame(
            [CollectionType::Owned, CollectionType::Wishlist, CollectionType::Ordered, CollectionType::ToDo, CollectionType::Practice, CollectionType::Sold, CollectionType::List],
            CollectionType::offered(),
        );
        self::assertSameSize(CollectionType::cases(), CollectionType::offered());
    }

    private static function contrastWithWhite(string $hex): float
    {
        $channels = array_map(static function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        return 1.05 / ($luminance + 0.05);
    }
}
