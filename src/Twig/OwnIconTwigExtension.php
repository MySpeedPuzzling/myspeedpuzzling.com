<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\OwnIconLook;
use SpeedPuzzling\Web\Value\OwnIcons;
use SpeedPuzzling\Web\Value\PickRow;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `{{ own_icon('wish', 'off', 'me-1') }}` - an icon of our own set (docs/design-system/icons.md): its name, its look
 * (`line` when left out, `off`, `on`) and extra classes. It stands where a Bootstrap Icons glyph stood and is
 * decoration (aria-hidden): the word, or the name of the button around it, says what it means. An unknown name or
 * look throws.
 */
final class OwnIconTwigExtension extends AbstractExtension
{
    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('own_icon', self::icon(...), ['is_safe' => ['html']]),
            new TwigFunction('pick_row_signs', self::pickRowSigns(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * What a row without a picture points to (PickRow::sign()), once for a page
     */
    public static function pickRowSigns(): string
    {
        return implode('', array_map(OwnIcons::symbol(...), PickRow::SIGNS));
    }

    public static function icon(string $name, string $look = OwnIconLook::Line->value, string $class = ''): string
    {
        return OwnIcons::html($name, OwnIconLook::from($look), $class);
    }
}
