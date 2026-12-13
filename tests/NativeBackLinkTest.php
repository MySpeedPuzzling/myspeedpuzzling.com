<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * Never a second Back in the iOS and Android apps: every screen has the native one (or a sheet's ✕), so a page's own
 * "‹ Back to sign in" right under it looks broken (Jan 2026-12-13, rule R4-5 in docs/features/mobile-apps/polish.md).
 *
 * A link that goes back - a left arrow, or a text that reads "Back" / "Back to …" in English - carries `web-back`
 * (assets/styles/_native-app.scss hides it in the apps only), on itself, on its arrow or on the wrapper that holds only
 * that link, or is rendered for `is_web()` alone. A link that has to stay in the apps is listed here with its reason.
 */
final class NativeBackLinkTest extends KernelTestCase
{
    private const string TEMPLATES = __DIR__ . '/../templates';

    /** Template (or a folder of one flow) => why its back links stay in the apps */
    private const array STAYS_IN_THE_APPS = [
        // Steps of a flow: Back is the previous step, not the previous screen
        'data_import/_chooser.html.twig' => 'steps of the import: the puzzle before, its list',
        'data_import/_flow_footer.html.twig' => 'steps of the import',
        'event_wizard/' => 'steps of the wizard',
        'league_wizard/' => 'steps of the wizard',
        'results_import/confirm.html.twig' => 'Cancel beside the confirming button',

        // Inside a modal or a panel: the native Back closes it whole
        'insights/line_up/_chooser_people.html.twig' => 'a step inside the chooser',
        'result_social/share_modal.html.twig' => 'a step inside the share modal',

        // Filters and modes of the page itself
        'admin/suspicious_times/queue.html.twig' => 'one case or one import only -> the whole queue',
        'affiliate_dashboard.html.twig' => 'one day -> all days',
        'comparison/_preview_banner.html.twig' => 'ends the preview of somebody else\'s line-up',
        'components/PuzzleSearch.html.twig' => 'back to the top of the list',
        'league/_preview_banner.html.twig' => 'ends the preview of a draft, beside Publish',

        // What to do next once this page is done (the only way on, or an inline text link)
        'account_deleted_other_account.html.twig' => 'after a deletion there is nothing to go back to',
        'account_deleted.html.twig' => 'after a deletion there is nothing to go back to',
        'admin/puzzle_approval_detail.html.twig' => 'inside the "already approved" sentence',
        'badge_reveals.html.twig' => 'on to the profile once every badge is revealed',
        'competition/participant_import_preview.html.twig' => 'on to the participants once the file is imported',
        'newsletter/' => 'opened from an e-mail',
        'online_rounds/watch_unavailable.html.twig' => 'opened from a shared link: on to the event',
        'players/set_country_failed.html.twig' => 'answered in place on the Community tab, whose root has no native Back',
        'unsubscribe_content_digest.html.twig' => 'opened from an e-mail',

        // The phones trail of a directory: `compact` renders nothing at all in the apps
        '_breadcrumb.html.twig' => 'not rendered in the apps (is_native_app() in the template)',

        // Print sheets: the apps open them in the system browser (NativePathConfiguration::EXTERNAL_ROUTES)
        'collections/labels.html.twig' => 'print sheet',
        'live_results/competition_tags.html.twig' => 'print sheet',
        'live_results/name_tags.html.twig' => 'print sheet',
        'online_rounds/links_qr_sheet.html.twig' => 'print sheet',
        'print_round_tables.html.twig' => 'print sheet',
        'seating/print.html.twig' => 'print sheet',
    ];

    /** Earlier / later: pages of a list, years, days - they move inside the page */
    private const string PERIOD_OR_PAGE = '/rel="prev"|page-link|page - 1|previous|earlier/i';

    public function testEveryBackLinkIsHiddenInTheAppsOrHasAReasonToStay(): void
    {
        $unmarked = $this->unmarkedBackLinks();
        $surprises = array_filter(
            $unmarked,
            static fn (string $template): bool => self::allowedBy($template) === null,
            ARRAY_FILTER_USE_KEY,
        );

        self::assertSame([], $surprises, 'The apps already have a native Back above the page. Add the class `web-back` to the link (or to the wrapper that holds only it); a step of a flow or a picker is listed in STAYS_IN_THE_APPS with its reason.');
    }

    public function testNoReasonOutlivesItsLink(): void
    {
        $used = array_map(self::allowedBy(...), array_keys($this->unmarkedBackLinks()));

        self::assertSame([], array_values(array_diff(array_keys(self::STAYS_IN_THE_APPS), $used)));
    }

    public function testOnlyTheAppsHideTheMarkedLinks(): void
    {
        $native = (string) file_get_contents(__DIR__ . '/../assets/styles/_native-app.scss');

        self::assertMatchesRegularExpression('/^html\.native-app \{.*^    \.web-back,[^{}]*\{\s*display: none !important;/ms', $native);
    }

    private static function allowedBy(string $template): null|string
    {
        foreach (array_keys(self::STAYS_IN_THE_APPS) as $allowed) {
            if ($template === $allowed || (str_ends_with($allowed, '/') && str_starts_with($template, $allowed))) {
                return $allowed;
            }
        }

        return null;
    }

    /**
     * @return array<string, list<string>> template => its back links without the marker
     */
    private function unmarkedBackLinks(): array
    {
        $translator = self::getContainer()->get('translator');
        assert($translator instanceof TranslatorBagInterface);
        $english = $translator->getCatalogue('en');

        $unmarked = [];

        foreach ((new Finder())->files()->in(self::TEMPLATES)->exclude('emails')->name('*.html.twig')->sortByName() as $file) {
            $template = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());
            preg_match_all('/<a\b.*?<\/a>/s', $template, $links, PREG_OFFSET_CAPTURE);

            foreach ($links[0] as [$link, $offset]) {
                if (preg_match(self::PERIOD_OR_PAGE, $link) === 1) {
                    continue;
                }

                $goesBack = preg_match('/\b(?:bi|ci)-(?:arrow|chevron)-left\b(?!-)|&larr;|←|‹|>\s*Back(?: to [^<]*)?\s*</u', $link) === 1;

                preg_match_all("/'([\w.-]+)'\s*\|\s*trans/", $link, $keys);
                foreach ($keys[1] as $key) {
                    $goesBack = $goesBack || preg_match('/^Back(?: to\b|$)/', $english->get($key)) === 1;
                }

                if (!$goesBack) {
                    continue;
                }

                $before = substr($template, 0, $offset);
                $marked = preg_match('/\bweb-back\b/', $link) === 1
                    || preg_match('/<(?:p|div|span)\b[^<]*\bweb-back\b[^<]*$/', $before) === 1
                    || preg_match('/\bis_web\(\)[^<]*$/', $before) === 1;

                if (!$marked) {
                    $unmarked[$file->getRelativePathname()][] = (string) preg_replace('/\s+/', ' ', $link);
                }
            }
        }

        return $unmarked;
    }
}
