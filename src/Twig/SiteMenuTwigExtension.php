<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Native\NativeSideMenu;
use SpeedPuzzling\Web\Value\SiteMenuGroup;
use SpeedPuzzling\Web\Value\SiteMenuLine;
use SpeedPuzzling\Web\Value\SiteMenuPlace;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `site_menu_lines('help', 'phone')`: the lines of a group in the computer's More, in the apps' menu or in the website's on a phone
 * (SiteMenuGroup).
 * `native_side_menu_is_on()`: whether this app gets that menu (NativeSideMenu).
 */
final class SiteMenuTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private NativeSideMenu $nativeSideMenu,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('site_menu_lines', $this->lines(...)),
            new TwigFunction('native_side_menu_is_on', $this->nativeSideMenu->isOffered(...)),
        ];
    }

    /**
     * @return list<SiteMenuLine>
     */
    public function lines(string $group, string $place): array
    {
        return SiteMenuGroup::from($group)->linesOf(SiteMenuPlace::from($place));
    }
}
