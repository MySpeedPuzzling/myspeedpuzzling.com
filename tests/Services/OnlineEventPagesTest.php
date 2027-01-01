<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\Services\OnlineEventPages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

final class OnlineEventPagesTest extends KernelTestCase
{
    /** What base.html.twig asked by itself before the class: written out again on purpose, never read from the class */
    private const string AS_IN_THE_TEMPLATE_BEFORE = '/^(online_|compete_|live_|competition_display|round_stopwatch|series_online_timing|competition_join_invite)/';

    /** Words in the name of a route of the displays, the stage, the studio or the timing of a round */
    private const string OF_THE_SAME_KIND = '/display|stage|studio|stopwatch|round_start|spotlight|online|compete_|competitor_|live_|broadcast/';

    /** Of the same kind by their names, and still not kept light: each with its reason, so that a new one is a decision */
    private const array TURN_WITH_THE_SITE = [
        'a layout of its own that is light anyway' => [
            'edition_analytics_studio',
            'event_analytics_studio',
        ],
        'an ordinary page of the site or of the organiser, its colours are the site\'s' => [
            'competitor_list',
            'competitor_page',
            'event_wizard_online_evening',
            'finish_stopwatch',
            'manage_round_stopwatch',
            'stopwatch',
            'stopwatch_code',
            'stopwatch_join',
            'stopwatch_party',
            'stopwatch_people',
            'stopwatch_people_add',
            'stopwatch_people_new',
            'stopwatch_puzzle',
        ],
        'no page: it leads on, or a script reads it' => [
            'analytics_studio_analytics',
            'analytics_studio_entrant',
            'analytics_studio_predictions',
            'analytics_studio_round',
            'analytics_studio_round_predictions',
            'analytics_studio_staff_state',
            'analytics_studio_state',
            'cancel_round_start',
            'collection_display_mode',
            'competitor_heartbeat',
            'competitor_propose_time',
            'competitor_state',
            'competitor_time_proposal_puzzles',
            'competitor_withdraw_time_proposal',
            'delete_competition_display',
            'duplicate_competition_display',
            // The lock screen card of the player's own stopwatch, nothing of an online event
            'native_live_card_register',
            'native_live_card_token',
            'regenerate_competition_display_token',
            'reset_round_stopwatch',
            'reset_stopwatch',
            'resume_stopwatch',
            'save_competition_display',
            'schedule_round_start',
            'set_display_message',
            'set_round_spotlight',
            'start_round_stopwatch',
            'start_stopwatch',
            'stop_round_stopwatch',
            'stop_stopwatch',
            'stopwatch_join_by_code',
            'stopwatch_join_from_list',
            'stopwatch_leave',
            'stopwatch_people_remove',
            'upload_competition_display_image',
            'use_display_from_another_event',
        ],
    ];

    /** Pages with a <body> of their own, which carries the class without asking */
    private const array PAGES_WITH_THEIR_OWN_BODY = ['live_results', 'live_results_shell', 'online_broadcast_seat', 'online_broadcast_host_seat'];

    public function testEveryRouteGetsTheAnswerItHadInTheTemplate(): void
    {
        $pages = self::getContainer()->get(OnlineEventPages::class);
        $different = [];
        $before = [];

        foreach ($this->routeNames() as $name => $canonicalName) {
            // The template asks for the canonical name; the full one of a localized route must not tell anything else
            foreach ([$canonicalName, $name] as $asked) {
                if ($pages->includes($asked) !== (preg_match(self::AS_IN_THE_TEMPLATE_BEFORE, $asked) === 1)) {
                    $different[] = $asked;
                }
            }

            if (preg_match(self::AS_IN_THE_TEMPLATE_BEFORE, $canonicalName) === 1) {
                $before[] = $canonicalName;
            }
        }

        self::assertSame([], $different);

        $before = array_values(array_unique($before));
        self::assertGreaterThan(100, count($before));
        self::assertSame($before, $pages->routes());
    }

    public function testThePagesWithTheirOwnBodyAreAmongThem(): void
    {
        $routes = self::getContainer()->get(OnlineEventPages::class)->routes();

        self::assertSame([], array_diff(self::PAGES_WITH_THEIR_OWN_BODY, $routes));
    }

    /**
     * The Results desk, the participants sheet and the editor of a display stay light, but are no pages "as before": they
     * keep the site's links
     */
    public function testTheDeskTheSheetAndTheDisplayEditorOnlyStayLight(): void
    {
        $pages = self::getContainer()->get(OnlineEventPages::class);
        $lightOnly = array_values(array_diff($pages->routesStayingLight(), $pages->routes()));
        $theirs = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $this->routeNames()[$name];

            // What the sheet's script reads and writes is never a page
            if (preg_match('/^(results_desk|participants_sheet)/', $canonicalName) === 1 && !str_contains($route->getPath(), '/participants-sheet-api/')) {
                $theirs[] = $canonicalName;
            }
        }

        $theirs = [...$theirs, 'add_competition_display', 'edit_competition_display'];
        self::assertContains('results_desk', $theirs);
        self::assertContains('participants_sheet', $theirs);
        self::assertEqualsCanonicalizing(array_values(array_unique($theirs)), $lightOnly);
        self::assertSame([], array_diff($pages->routes(), $pages->routesStayingLight()));
    }

    /**
     * The editor of a display turned dark with light boxes in it: its name does not begin as the others do. So every route
     * of this kind stays light or stands above with a reason, one by one.
     */
    public function testNoPageOfTheKindIsMissedByItsName(): void
    {
        $pages = self::getContainer()->get(OnlineEventPages::class);
        $missed = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $this->routeNames()[$name];

            // The APIs and the parts of a page that load by themselves are no pages
            if (preg_match('#^/(api|internal-api)/|/_components#', $route->getPath()) !== 1 && preg_match(self::OF_THE_SAME_KIND, $canonicalName) === 1 && !$pages->staysLight($canonicalName)) {
                $missed[$canonicalName] = $canonicalName;
            }
        }

        self::assertEqualsCanonicalizing(
            array_merge(...array_values(self::TURN_WITH_THE_SITE)),
            array_values($missed),
            'A new page of the displays, the stage, the studio or the timing of a round: it stays light (OnlineEventPages::STAYS_LIGHT) or stands in TURN_WITH_THE_SITE with its reason',
        );
    }

    /**
     * @return array<string, string> name => canonical name
     */
    private function routeNames(): array
    {
        $names = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $names[$name] = is_string($canonicalName) ? $canonicalName : $name;
        }

        return $names;
    }
}
