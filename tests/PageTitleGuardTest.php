<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * DESIGN.md "The Page Title Rule" and "The Tabs Rule": every page is named in one look (`_page_head.html.twig`, or an
 * `<h1 class="page-title">` where the page has no buttons), and sister pages are joined by `_tabs.html.twig`.
 * A template with an own `<h1>` stands here with its reason; the admin's titles are not checked. Bootstrap's `nav-tabs` stands
 * nowhere, in the admin neither.
 */
final class PageTitleGuardTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../templates';

    /**
     * Path (a folder ends with `/`) => why its title is its own.
     */
    private const array OWN_TITLE = [
        'emails/' => 'an e-mail, its styles are inline',
        // Moments and landing pages: the title is the picture's or the hero's
        'homepage.html.twig' => 'landing hero',
        'native/welcome.html.twig' => 'landing hero of the apps',
        'membership.html.twig' => 'membership hero',
        'membership/' => 'membership hero in the apps',
        'gift_membership.html.twig' => 'membership hero',
        'for-artists.html.twig' => 'landing hero',
        'for-organizers.html.twig' => 'landing hero',
        'puzzle-tracker-app.html.twig' => 'landing hero',
        'puzzle_picker/landing.html.twig' => 'landing hero for guests',
        'partner_finder/gate.html.twig' => 'landing hero for guests',
        'guides/' => 'the guides\' hero',
        'moderators/guide.html.twig' => 'the guides\' hero',
        'result_page/_hero.html.twig' => 'the moment after a result',
        'puzzle_chess/one_game.html.twig' => 'who won, inside the card of the game',
        'xp_launch_reveal.html.twig' => 'the moment a level is revealed',
        'puzzled/' => 'the year as a story, whole screens',
        // Heads that are a component of their own
        'puzzle_detail.html.twig' => 'the puzzle page\'s own head',
        'messaging/conversation_detail.html.twig' => 'the person in the bar of a chat, between Back and ⋯',
        '_one_thing.html.twig' => 'one thing on the page: its own component',
        'organizer/_header.html.twig' => 'the organiser pages\' head, the same size variables',
        'event_wizard/_page.html.twig' => 'the organiser pages\' head, the same size variables',
        'participants_sheet/page.html.twig' => 'a bar above a full-screen sheet',
        'players/scope.html.twig' => 'a sheet',
        // Live screens: read from a distance, driven by a script
        'compete/' => 'the competitor\'s screen',
        'live_results/' => 'live results board',
        'online_venue/' => 'the venue\'s screen',
        'online_stage/' => 'the stage',
        'online_broadcast/' => 'the broadcast\'s director, the stage\'s sister page',
        'online_rounds/' => 'live video and studio',
        'online_advance/' => 'the competitor\'s screen',
        'online_join/' => 'the competitor\'s way in',
        'online_timelapse/' => 'live video',
        'online_stage_watch/' => 'the stage for spectators, live video',
        'online_broadcast_watch/' => 'the organiser\'s stream for spectators, live video',
        'online_broadcast_seat/' => 'a commentator\'s seat on the broadcast, standalone, live video',
        'competition_toolkit/display_editor.html.twig' => 'a display\'s editor',
        // On other websites, on paper, outside the site's layout
        'league/embed.html.twig' => 'shown on other websites',
        'league/ranking/embed.html.twig' => 'shown on other websites',
        'standing/embed.html.twig' => 'shown on other websites',
        'league_manage/puzzle_plan_print.html.twig' => 'paper',
        'collections/print.html.twig' => 'paper',
        'seating/print.html.twig' => 'paper',
        'print_round_tables.html.twig' => 'paper',
        'organizer_guide.html.twig' => 'paper',
        'asset-recovery.html.twig' => 'works without our styles',
        'sandbox/gate.html.twig' => 'works without our styles',
        'native/browser_ticket_used.html.twig' => 'works without our styles',
    ];

    #[DataProvider('templates')]
    public function testAPageIsNamedInTheSharedLook(string $path): void
    {
        if (self::reasonFor($path) !== null) {
            self::assertNotSame('', self::reasonFor($path));

            return;
        }

        self::assertSame([], self::ownTitles($path), $path . ' builds its own title: use _page_head.html.twig or class="page-title" (DESIGN.md "The Page Title Rule"), or add it to the list with a reason.');
    }

    public function testNoPageBuildsItsOwnTabs(): void
    {
        $own = [];

        foreach ((new Finder())->files()->in(self::TEMPLATES)->name('*.twig')->contains('nav-tabs') as $file) {
            if (str_contains(self::withoutComments($file->getRelativePathname()), 'nav-tabs')) {
                $own[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $own, 'Use _tabs.html.twig for sister pages, _seg_switch.html.twig for the same page shown in another way or up to three states of a list, filters/_one_of_few.html.twig for four and more (docs/design-system/switches-and-tabs.md).');
    }

    /**
     * A reason nobody needs any more goes away with the title it explained.
     */
    public function testEveryReasonStillHasItsTitle(): void
    {
        $used = [];

        foreach (self::templates() as [$path]) {
            $key = self::ownTitles($path) !== [] ? self::keyFor($path) : null;

            if ($key !== null) {
                $used[$key] = true;
            }
        }

        self::assertSame([], array_values(array_diff(array_keys(self::OWN_TITLE), array_keys($used))), 'These have no title of their own any more: take them off the list.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function templates(): iterable
    {
        foreach ((new Finder())->files()->in(self::TEMPLATES)->exclude('admin')->notPath('~^components/Admin/~')->name('*.twig')->contains('~<h1\b~') as $file) {
            yield $file->getRelativePathname() => [$file->getRelativePathname()];
        }
    }

    /**
     * @return list<string> the <h1> tags outside the shared look
     */
    private static function ownTitles(string $path): array
    {
        preg_match_all('~<h1\b[^>]*>~', self::withoutComments($path), $titles);

        return array_values(array_filter($titles[0], static fn (string $tag): bool => preg_match('~class="[^"]*\b(page-title|auth-title|visually-hidden)\b~', $tag) !== 1));
    }

    private static function reasonFor(string $path): null|string
    {
        $key = self::keyFor($path);

        return $key !== null ? self::OWN_TITLE[$key] : null;
    }

    private static function keyFor(string $path): null|string
    {
        foreach (array_keys(self::OWN_TITLE) as $own) {
            if ($path === $own || (str_ends_with($own, '/') && str_starts_with($path, $own))) {
                return $own;
            }
        }

        return null;
    }

    private static function withoutComments(string $path): string
    {
        return (string) preg_replace('~\{#.*?#\}~s', '', (string) file_get_contents(self::TEMPLATES . '/' . $path));
    }
}
