<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * One colour = one place: a colour is typed in `assets/styles/_variables.scss` and used by its name everywhere else
 * (docs/design-system/colour-unification.md), so a changed brand colour is one changed line.
 *
 * - A file whose colours belong to it alone stands in STAYS_TYPED with the reason.
 * - A file nobody has cleaned yet stands in NOT_MOVED_YET with the most typed colours it may have.
 *
 * Not counted: shadows and filters, masks (there black and white mean "show" and "hide"), a sample player code in a field.
 */
final class HandTypedColourGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../';
    private const string SHARED = 'assets/styles/_variables.scss';

    /**
     * Path (a folder ends with `/`) => why its colours are typed there.
     */
    private const array STAYS_TYPED = [
        self::SHARED => 'the place of the shared colours',
        'assets/styles/dark.scss' => 'their values in the dark',
        'assets/styles/dark-coral.scss' => 'the same with the coral of before, for apps with coral bars',
        'assets/styles/_chart-colours.scss' => 'the place of the charts\' colours',
        // Other companies' colours
        'assets/styles/components/_social-signin.scss' => 'other companies\' colours',
        'templates/_social_provider_logo.html.twig' => 'other companies\' logos',
        'templates/bundles/ApiPlatformBundle/' => 'the API documentation of another project',
        // Worlds of their own, their palette is at the top of the file
        'assets/styles/puzzled_story.scss' => 'Puzzled, the year as a story',
        'assets/styles/analytics_studio.scss' => 'Analytics Studio, light and dark',
        'templates/analytics_studio/' => 'Analytics Studio, light and dark',
        'templates/puzzled/' => 'Puzzled, the year as a story',
        'assets/puzzled/' => 'Puzzled, the year as a story',
        // Left as they are on purpose
        'assets/styles/standing_embed.scss' => 'shown on other sites, stays until decided',
        // Art and moments
        'assets/styles/_achievement-medal.scss' => 'the medal\'s metal and shine',
        'assets/holo_medal/' => 'the medal\'s metal and shine',
        'assets/styles/_last-piece-reveal.scss' => 'the last piece, an animation',
        'assets/last_piece_reveal/' => 'the last piece, an animation',
        'assets/styles/_christmas-window.scss' => 'a drawn picture',
        'templates/modals/announcements/' => 'a drawn picture',
        'templates/membership.html.twig' => 'confetti and hero pictures',
        'assets/styles/components/_code.scss' => 'the colours of code',
        // Drawn on a canvas, where our styles do not reach
        'assets/photo_position.js' => 'a picture drawn on a canvas',
        'assets/online/call_measurement_pictures.js' => 'a picture drawn on a canvas',
        'assets/result_picture/' => 'a picture drawn on a canvas',
        'assets/controllers/result_picture_controller.js' => 'a picture drawn on a canvas',
        'assets/controllers/result_hero_controller.js' => 'a picture drawn on a canvas',
        'assets/controllers/puzzle_picker_draw_controller.js' => 'confetti',
        'assets/controllers/statistics_activity_controller.js' => 'a chart',
        'templates/components/ActivityCalendar.html.twig' => 'a chart',
        'assets/controllers/barcode_scanner_controller.js' => 'drawn over the camera',
        // A colour somebody picks or picked
        'assets/controllers/colorpicker_controller.js' => 'the colours a player can pick',
        'assets/round_badge_color.js' => 'black or white on the colour an organiser picked',
        // Outside our styles
        'templates/emails/' => 'an e-mail, its styles are inline',
        'templates/base.html.twig' => 'critical CSS and the browser\'s own bar',
        'templates/_dark_look.html.twig' => 'the same two, for the dark look',
        'templates/phone_bar/_critical.html.twig' => 'critical CSS, in both looks',
        'templates/league/_viewer_rows_style.html.twig' => 'the viewer\'s rows in a page\'s own style, in both looks',
        'templates/native/' => 'works without our styles',
        'templates/asset-recovery.html.twig' => 'works without our styles',
        'templates/sandbox/gate.html.twig' => 'works without our styles',
        'assets/controllers/pwa_lifecycle_controller.js' => 'works without our styles',
        'templates/league_manage/puzzle_plan_print.html.twig' => 'paper',
        'templates/collections/labels.html.twig' => 'paper',
        'templates/collections/print.html.twig' => 'paper',
        'templates/seating/print.html.twig' => 'paper',
        'templates/print_round_tables.html.twig' => 'paper',
        'templates/organizer/_print_bar_style.html.twig' => 'paper',
        'templates/organizer_guide.html.twig' => 'paper',
    ];

    /**
     * Path => how many typed colours it may have at most. Never raise a number and never add a line: use a shared colour.
     * Fewer than the number is fine and never fails, so a change that cleans a file can be merged on its own; whoever
     * cleans colours next lowers the numbers. "its own" says why the rest of that file is meant to stay.
     */
    private const array NOT_MOVED_YET = [
        'assets/controllers/advance_qualified_controller.js' => 1,
        'assets/styles/_achievements-shelf.scss' => 25, // its own: the medals' tiers
        'assets/styles/_app-page.scss' => 1,
        'assets/styles/_auth.scss' => 8, // its own: other companies' buttons
        'assets/styles/_collection-types.scss' => 3,
        'assets/styles/_comparison-charts.scss' => 1,
        'assets/styles/_duplicate-results.scss' => 4, // its own: the bars of its comparison
        'assets/styles/_estimates.scss' => 7,
        'assets/styles/_event-parts.scss' => 4,
        'assets/styles/_events-page.scss' => 1, // its own: over a photo
        'assets/styles/_footer.scss' => 4, // its own: the dark footer
        'assets/styles/_gift-voucher.scss' => 6, // its own: a drawn card
        'assets/styles/_guides.scss' => 4, // its own: coral that runs into other colours
        'assets/styles/_homepage.scss' => 3,
        'assets/styles/_insights.scss' => 3, // its own: tell the lines of a chart apart
        'assets/styles/_leaderboard-window.scss' => 3,
        'assets/styles/_leaderboard.scss' => 23,
        'assets/styles/_league-puzzle-plan.scss' => 25,
        'assets/styles/_league-ranking.scss' => 2, // its own: the league's dark table
        'assets/styles/_league.scss' => 46,
        'assets/styles/_marketplace-events-listing.scss' => 1,
        'assets/styles/_members-only.scss' => 4, // its own: the preview of a prediction
        'assets/styles/_month-recap.scss' => 2,
        'assets/styles/_msp-rating-history.scss' => 4,
        'assets/styles/_multiscan.scss' => 9, // its own: found, twice or unknown
        'assets/styles/_notification-settings.scss' => 7, // its own: the lists and switches of iOS and Android
        'assets/styles/_numbers.scss' => 1, // its own: "down", shared
        'assets/styles/_offer-card.scss' => 1,
        'assets/styles/_organizer.scss' => 12,
        'assets/styles/_progression-pages.scss' => 6,
        'assets/styles/_progression-profile.scss' => 7,
        'assets/styles/_puzzle-result.scss' => 5,
        'assets/styles/_puzzled-entry.scss' => 5, // its own: the story's own card
        'assets/styles/_range-bar.scss' => 2, // its own: the zones of a prediction
        'assets/styles/_recap-prediction.scss' => 1, // its own: the zones of a prediction
        'assets/styles/_result-form.scss' => 4, // its own: the stars of an own field
        'assets/styles/_result-picture.scss' => 1, // its own: the hint over the picture
        'assets/styles/_records.scss' => 1,
        'assets/styles/_registration-rounds.scss' => 1,
        'assets/styles/_seating.scss' => 1,
        'assets/styles/_settings.scss' => 1, // its own: the switch of Android
        'assets/styles/_tom-select.scss' => 2, // its own: the library's own list
        'assets/styles/_user.scss' => 23, // its own: the skill and difficulty tiers
        'assets/styles/_xp-recap.scss' => 2, // its own: the levels
        'assets/styles/app.scss' => 13,
        'assets/styles/components/_forms.scss' => 3, // its own: the switches of iOS and Android
        'assets/styles/components/_karma.scss' => 12, // its own: the karma ranks
        'assets/styles/components/_result-photos.scss' => 5, // its own: over a photo
        'assets/styles/components/_xp.scss' => 15, // its own: the levels
        'assets/styles/live_refresh.scss' => 2,
        'assets/styles/players/_card.scss' => 2,
        'assets/styles/players/_community.scss' => 7,
        'assets/styles/players/_countries.scss' => 1,
        'templates/admin/store_subscriptions/_plan_badge.html.twig' => 1,
        'templates/admin/store_subscriptions/_store_icon.html.twig' => 2,
        'templates/admin/store_subscriptions/list.html.twig' => 1,
        'templates/collections/_form_fields.html.twig' => 1,
        'templates/messaging/_system_message_bubble.html.twig' => 2,
        'templates/my_fields/_add_form_area.html.twig' => 5,
        // Live screens, the stage, the results desk, displays and embeds
        'assets/displays/editor_panel.js' => 1,
        'assets/displays/editor_state.js' => 1,
        'assets/displays/render.js' => 21,
        'assets/displays/sample_data.js' => 2,
        'assets/displays/schema.js' => 6,
        'assets/styles/_live-event-pill.scss' => 8,
        'assets/styles/_online-stage-watch.scss' => 3,
        'assets/styles/_results-desk.scss' => 5,
        'assets/styles/compete.scss' => 109,
        'assets/styles/display.scss' => 13,
        'assets/styles/display_editor.scss' => 35,
        'assets/styles/online_rounds.scss' => 117,
        'assets/styles/online_watch.scss' => 32,
        'templates/competition_display/display.html.twig' => 1,
        'templates/competition_display/not_found.html.twig' => 2,
        'templates/league/embed.html.twig' => 5,
        'templates/league/embed_not_found.html.twig' => 2,
        'templates/league/ranking/embed.html.twig' => 4,
        'templates/live_results/_layout.html.twig' => 1,
        'templates/live_results/competition_tags.html.twig' => 24,
        'templates/live_results/live_results.html.twig' => 84,
        'templates/live_results/name_tags.html.twig' => 7,
        'templates/online_rounds/links_qr_sheet.html.twig' => 10,
        'templates/online_rounds/watch.html.twig' => 1,
        'templates/online_stage_watch/page.html.twig' => 1,
        'templates/online_broadcast_watch/page.html.twig' => 1, // the dark page's first paint, as the stage watch's
        'templates/standing/embed_not_found.html.twig' => 2,
    ];

    private const string HEX = '(?<![&\w\/])#(?:[0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})(?![\w-])';
    private const string FUNCTION = '(?:rgb|hsl)a?\(\s*\d[^()]*\)';
    private const string NAME = '(?<![\w$#.\'"-])(?:white|black|red|green|blue|orange|gold|silver|gr[ae]y|yellow|purple|crimson|tomato|pink|navy|teal|light(?:gray|grey|blue|green)|dark(?:gray|grey|red|blue|green)|whitesmoke|violet|brown)(?![\w\'"(-])';

    public function testNoColourIsTypedByHand(): void
    {
        $found = self::typedColours();
        $problems = [];

        foreach ($found as $path => $colours) {
            $allowed = self::NOT_MOVED_YET[$path] ?? 0;

            if (count($colours) > $allowed) {
                $problems[] = sprintf("%s has %d typed colours, %d are allowed. Use a shared one:\n    %s", $path, count($colours), $allowed, implode("\n    ", $colours));
            }
        }

        self::assertSame([], $problems, "\n" . implode("\n\n", $problems) . "\n\n"
            . 'Shared colours: ' . self::SHARED . ' (in a custom property: `#{$primary}`). Colours that belong to one file alone go to STAYS_TYPED with a reason. '
            . 'Is it red only because main brought such a file along? Then write the number above into NOT_MOVED_YET.');
    }

    public function testEveryExceptionNamesAnExistingPlace(): void
    {
        $gone = array_filter(array_keys(self::STAYS_TYPED), static fn (string $own): bool => !file_exists(self::ROOT . $own));

        self::assertSame([], array_values($gone), 'Renamed or deleted: change or remove these in STAYS_TYPED.');
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('samples')]
    public function testWhatCountsAsTyped(string $file, string $source, array $expected): void
    {
        self::assertSame($expected, array_map(static fn (array $colour): string => $colour[1], self::coloursIn($file, $source)));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function samples(): iterable
    {
        yield 'hex, function and name' => ['a.scss', '.a { color: #FE696A; background: rgba(0, 0, 0, .5); border: 1px solid white; }', ['#FE696A', 'rgba(0, 0, 0, .5)', 'white']];
        yield 'a shared colour, also see-through' => ['a.scss', '.a { color: $primary; background: rgba($gray-900, .1); --x: #{$white}; }', []];
        yield 'the parts of a shared colour' => ['a.scss', '.a { --x: rgba(#{red($primary)}, #{green($primary)}, #{blue($primary)}, .1); }', []];
        yield 'a typed colour made see-through' => ['a.scss', '.a { background: rgba(#111, .1); }', ['#111']];
        yield 'comments, shadows, masks, names of classes and pictures' => ['a.scss', "// #111\n/* #222 */ .white { box-shadow: 0 0 1px #333; mask: url(\"a.svg#fff\"); -webkit-mask-image: linear-gradient(white, black); white-space: nowrap; }", []];
        yield 'a nested selector is no value' => ['a.scss', '.a { &:hover #add { color: $primary; } }', []];
        yield 'a word in a map' => ['a.scss', "\$m: ('white': \$white);", []];
        yield 'a template' => ['a.twig', '{# #111 #}<a href="#add" data-bs-target="#fade" placeholder="#abc123" style="color: #222; background: white">&#123;</a><style>.a{color:#333}</style>', ['#222', 'white', '#333']];
        yield 'a value in Twig' => ['a.twig', "{% set colours = ['#444444'] %}<path fill=\"#555\"/>", ['#444444', '#555']];
        yield 'a script' => ['a.js', "// '#111'\nconst a = '#222222', b = 'rgba(1, 2, 3, .5)'; document.querySelector('#add');", ['#222222', 'rgba(1, 2, 3, .5)']];
    }

    /**
     * @return array<string, non-empty-list<string>>
     */
    private static function typedColours(): array
    {
        $shared = self::sharedColours();
        $found = [];

        foreach ((new Finder())->files()->in([self::ROOT . 'assets', self::ROOT . 'templates'])->name(['*.scss', '*.css', '*.js', '*.twig'])->sortByName() as $file) {
            $path = substr($file->getPathname(), strlen(self::ROOT));

            if (array_filter(array_keys(self::STAYS_TYPED), static fn (string $own): bool => self::covers($own, $path)) !== []) {
                continue;
            }

            foreach (self::coloursIn($path, $file->getContents()) as [$line, $colour]) {
                $name = $shared[self::longHex($colour)] ?? null;
                $found[$path][] = sprintf('line %d: %s%s', $line, $colour, $name === null ? '' : ' is ' . $name);
            }
        }

        return $found;
    }

    /**
     * @return list<array{int, string}>
     */
    private static function coloursIn(string $path, string $source): array
    {
        $blank = static fn (array $match): string => (string) preg_replace('~[^\n]~', ' ', $match[0]);
        $any = '~' . self::HEX . '|' . self::FUNCTION . '~i';
        $valueToo = '~' . self::HEX . '|' . self::FUNCTION . '|' . self::NAME . '~i';
        $places = [];

        if (str_ends_with($path, '.twig')) {
            $source = (string) preg_replace_callback('~\{#.*?#\}|<!--.*?-->~s', $blank, $source);
            // Addresses inside the page and a sample player code (#abc123) are no colours
            $source = (string) preg_replace_callback('~(?:href|for|id|placeholder|data-[\w-]*(?:target|parent|selector)[\w-]*|aria-[\w-]+)="[^"]*"~', $blank, $source);
            $places[] = [$any, $source];
            preg_match_all('~style="([^"]*)"~', $source, $styles, PREG_OFFSET_CAPTURE);

            foreach ($styles[1] as [$style, $offset]) {
                $places[] = ['~(?<=[:\s])' . self::NAME . '(?=\s*(?:;|$|!))~i', str_repeat(' ', $offset) . $style];
            }
        } elseif (str_ends_with($path, '.js')) {
            $source = (string) preg_replace_callback('~/\*.*?\*/|(?<![:"\'(])//[^\n]*~s', $blank, $source);
            $source = (string) preg_replace_callback('~(?:querySelector(?:All)?|closest|matches|getElementById)\([^)]*\)~', $blank, $source);
            $places[] = [$any, $source];
        } else {
            $source = (string) preg_replace_callback('~/\*.*?\*/|(?<![:"\'(])//[^\n]*|url\((?:"[^"]*"|\'[^\']*\'|[^)]*)\)~s', $blank, $source);
            preg_match_all('~((?:[$\w-]|#\{[^}]*\})+)\s*:\s*((?:[^;{}]|#\{[^}]*\})*)(?=[;}])~', $source, $values, PREG_OFFSET_CAPTURE);

            foreach ($values[2] as $i => [$value, $offset]) {
                if (preg_match('~shadow|filter|mask~', $values[1][$i][0]) !== 1) {
                    $places[] = [$valueToo, $value, $offset];
                }
            }
        }

        $colours = [];

        foreach ($places as $place) {
            preg_match_all($place[0], $place[1], $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$colour, $offset]) {
                $at = $offset + ($place[2] ?? 0);
                $colours[$at] = [substr_count($source, "\n", 0, $at) + 1, $colour];
            }
        }

        ksort($colours);

        return array_values($colours);
    }

    /**
     * @return array<string, string> hex => name
     */
    private static function sharedColours(): array
    {
        preg_match_all('~^(\$[\w-]+):\s*(#[0-9a-fA-F]{3,6})\s*!default;~m', (string) file_get_contents(self::ROOT . self::SHARED), $matches);

        return array_combine(array_map(self::longHex(...), array_reverse($matches[2])), array_reverse($matches[1]));
    }

    private static function longHex(string $colour): string
    {
        $colour = strtolower(['white' => '#fff', 'black' => '#000'][strtolower($colour)] ?? $colour);

        return strlen($colour) === 4 ? (string) preg_replace('~[0-9a-f]~', '$0$0', $colour) : $colour;
    }

    private static function covers(string $own, string $path): bool
    {
        return $path === $own || (str_ends_with($own, '/') && str_starts_with($path, $own));
    }
}
