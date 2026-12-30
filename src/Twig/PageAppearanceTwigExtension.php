<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\PageAppearance;
use SpeedPuzzling\Web\Value\PageLook;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The dark look (docs/features/dark-mode.md): `dark_sheet_media()` - null when this page has no dark sheet, else the
 * `media` it has everywhere (its link, the first-paint colours, `theme-color`), `all` when the browser's owner chose
 * Dark. `dark_sheet()` - which sheet that is (DarkSheet). `appearance_told_to_shell()` and `page_never_turns()` are for native/_appearance.html.twig, the others for the page
 * Appearance (settings/appearance.html.twig), what leads there and the message of the first dark page.
 */
final class PageAppearanceTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PageAppearance $pageAppearance,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('dark_sheet_media', $this->darkSheetMedia(...)),
            new TwigFunction('dark_sheet', $this->pageAppearance->darkSheet(...)),
            new TwigFunction('appearance_told_to_shell', $this->pageAppearance->isToldToShell(...)),
            new TwigFunction('page_never_turns', $this->pageAppearance->neverTurns(...)),
            new TwigFunction('appearance_offered', $this->pageAppearance->isOffered(...)),
            new TwigFunction('appearance_link_at_foot', $this->pageAppearance->isLinkedAtFoot(...)),
            new TwigFunction('appearance_may_tell', $this->pageAppearance->mayTellThatItFollows(...)),
            new TwigFunction('appearance_setting', fn (): string => $this->pageAppearance->setting()->value),
        ];
    }

    public function darkSheetMedia(): null|string
    {
        return match ($this->pageAppearance->look()) {
            PageLook::Light => null,
            PageLook::Automatic => '(prefers-color-scheme: dark)',
            PageLook::Dark => 'all',
        };
    }
}
