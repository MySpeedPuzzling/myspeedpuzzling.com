<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The lines the computer's More and a phone's menu share, in their order: a new page is added here once and stands in all of
 * them (docs/design-system/top-bar.md "A new line"). A line that is not for every menu says so and why.
 */
enum SiteMenuGroup: string
{
    case Help = 'help';
    case TakePart = 'take_part';

    /** Its heading, a translation key */
    public function label(): string
    {
        return 'top_bar.' . $this->value;
    }

    /**
     * @return list<SiteMenuLine>
     */
    public function linesOf(SiteMenuPlace $place): array
    {
        return array_values(array_filter($this->lines(), static fn (SiteMenuLine $line): bool => $line->isIn($place)));
    }

    /**
     * @return list<SiteMenuLine>
     */
    private function lines(): array
    {
        return match ($this) {
            self::Help => [
                new SiteMenuLine('getting_started', 'sign', 'onboarding.guide.link'),
                new SiteMenuLine('guides', 'book', 'native_app.menu.short.guides'),
                new SiteMenuLine('faq', 'faq', 'menu.faq'),
                // A computer has these two in its footer
                new SiteMenuLine('progression_hub', 'steps', 'progression_hub.menu_label', [SiteMenuPlace::Phone, SiteMenuPlace::Website]),
                new SiteMenuLine('methodology', 'difficulty', 'native_app.menu.rows.methodology', [SiteMenuPlace::Phone, SiteMenuPlace::Website]),
                new SiteMenuLine('contact', 'help', 'support.menu_label'),
                // Who reads the apps' menu has the app
                new SiteMenuLine('get_app', 'bi-phone', 'footer.get_app', [SiteMenuPlace::Desk, SiteMenuPlace::Website]),
            ],
            self::TakePart => [
                // For guests. No purchase in the apps (docs/features/mobile-apps/README.md D5)
                new SiteMenuLine('membership', 'gem', 'menu.membership', [SiteMenuPlace::Desk, SiteMenuPlace::Website]),
                new SiteMenuLine('feedback', 'comment', 'menu.feedback'),
                new SiteMenuLine('feature_requests', 'tip', 'native_app.menu.rows.feature_requests'),
                // A phone has it on Puzzles
                new SiteMenuLine('puzzles_needing_improvement', 'wrench', 'puzzles_needing_improvement.footer_link', [SiteMenuPlace::Desk]),
                new SiteMenuLine('for_organizers', 'eplus', 'native_app.menu.rows.for_organizers'),
                new SiteMenuLine('for_artists', 'artist', 'native_app.menu.rows.for_artists'),
                new SiteMenuLine('for_developers', 'code', 'native_app.menu.rows.for_developers'),
            ],
        };
    }
}
