<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\AnnouncementModals\ResolveAnnouncementModal;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\FreeTrialConditions;
use SpeedPuzzling\Web\Tests\OpensAnnouncementModal;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The one-time announcement modals (docs/features/announcement-modals.md) - "try membership for free" and the XP
 * launch reveal: the right audience, the right pages, and never a second time. Every fixture player has seen the XP
 * launch modal long ago (XpLaunchRevealSeenFixture); its tests take that back first.
 */
final class AnnouncementModalTest extends WebTestCase
{
    use FreeTrialConditions;
    use OpensAnnouncementModal;
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string MODAL = '#announcement-modal';
    private const string ORDINARY_PAGE = '/en/faq';
    /** What a script reads, and the old addresses that only lead on to the stopwatch */
    private const array NO_PAGES = ['round_stopwatch_state', 'round_stopwatch_still_going', 'reset_stopwatch', 'resume_stopwatch', 'start_stopwatch', 'stop_stopwatch'];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testEstablishedPlayerWithoutMembershipSeesItExactlyOnce(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 7, andHours: 1);

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(self::MODAL));
        self::assertCount(1, $crawler->filter(self::MODAL . ' form[action="/en/membership/start-free-trial"] input[name="source"][value="offer_modal"]'));
        self::assertSame(self::ORDINARY_PAGE, $crawler->filter(self::MODAL . ' input[name="return"]')->attr('value'));
        self::assertCount(1, $crawler->filter(self::MODAL . ' form#free-trial-offer'));
        self::assertCount(1, $crawler->filter(self::MODAL . ' .modal-footer button[type="submit"][form="free-trial-offer"]'));

        foreach ([self::ORDINARY_PAGE, '/en/hub', '/en/msp-rating'] as $laterPage) {
            $crawler = $this->announcementOn($browser, $laterPage);
            $this->assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter(self::MODAL), "Never again, not even on {$laterPage}");
        }

        self::assertSame(1, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Jan 2026-12-02: no waiting period (FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS = 0) - a brand-new account gets the offer
     * on its first ordinary page too.
     */
    public function testBrandNewAccountGetsItToo(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 0);

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        self::assertCount(1, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="free_trial_offer"]'));
        self::assertSame(1, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Hotwire Android repeats an interrupted page load with its own HTTP client: the player's cookies, no app user agent.
     * Nobody sees that page, so it must not use up the one time.
     */
    public function testAPageFetchedByAnAppsHttpClientDoesNotUseTheModalUp(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        $browser->request('GET', self::ORDINARY_PAGE, server: ['HTTP_USER_AGENT' => 'okhttp/5.3.2']);
        $this->assertResponseIsSuccessful();
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE, server: ['HTTP_USER_AGENT' => 'Mozilla/5.0']);
        self::assertCount(1, $crawler->filter(self::MODAL));
    }

    public function testMembersNeverSeeIt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE, registeredDaysAgo: 40);

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        self::assertCount(0, $crawler->filter(self::MODAL));
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testPagesInTheMiddleOfSomethingAreNotInterruptedAndDoNotUseTheModalUp(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        foreach (['/en/membership', '/en/edit-profile', self::ORDINARY_PAGE . '?return=/en/ladder'] as $quietPage) {
            $crawler = $this->announcementOn($browser, $quietPage);
            $this->assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter(self::MODAL), "No modal on {$quietPage}");
        }

        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        self::assertCount(1, $crawler->filter(self::MODAL), 'It waited for a page that can take it');
    }

    /**
     * An organiser running their event (the participants sheet, the results desk, check-in, ...) is in the middle of
     * something too (review B-m1).
     */
    public function testTheOrganisersToolsAreNotInterrupted(): void
    {
        // PLAYER_REGULAR organises this event
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        $crawler = $this->announcementOn($browser, '/en/participants-sheet/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::MODAL));
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        self::assertCount(1, $crawler->filter(self::MODAL), 'It waited for a page that can take it');
    }

    /**
     * 1 January 2027, a walk with two phones: signed in from the code of a shared stopwatch, the offer lay over "Join"
     */
    #[TestWith(['code'])]
    #[TestWith(['waiting'])]
    #[TestWith(['own stopwatch'])]
    #[TestWith(['page of the code'])]
    #[TestWith(['people'])]
    #[TestWith(['puzzle chess'])]
    public function testNoWindowWhereAClockRunsOrIsAboutTo(string $page): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);
        $browser->disableReboot();
        [$theirs, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_WITH_STRIPE);
        [$own] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);

        if ($page === 'waiting') {
            $form = $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-join"] form');
            $browser->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseRedirects('/en/stopwatch/' . $theirs);
        }

        $shown = $this->announcementOn($browser, match ($page) {
            'code' => '/s/' . $code,
            'waiting' => '/en/stopwatch/' . $theirs,
            'own stopwatch' => '/en/stopwatch/' . $own,
            'page of the code' => '/en/stopwatch-people/' . $own . '/code',
            'people' => '/en/stopwatch-people/' . $own,
            'puzzle chess' => '/en/puzzle-chess',
            default => throw new LogicException($page),
        });
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $shown->filter(self::MODAL));
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
        self::assertCount(1, $this->announcementOn($browser, self::ORDINARY_PAGE)->filter(self::MODAL), 'It waited for another page');
    }

    /**
     * Read from the routes, so that a new page of a stopwatch or of puzzle chess cannot be forgotten
     */
    public function testEveryPageOfAStopwatchAndOfPuzzleChessIsQuiet(): void
    {
        $pages = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $name = is_string($route->getDefault('_canonical_route')) ? $route->getDefault('_canonical_route') : $name;
            $isPage = in_array('GET', $route->getMethods() === [] ? ['GET'] : $route->getMethods(), true);

            if ($isPage && preg_match('/stopwatch|puzzle_chess/', $name) === 1 && str_starts_with($name, 'api_') === false) {
                $pages[$name] = $name;
            }
        }

        self::assertContains('stopwatch_join', $pages);
        self::assertSame([], array_values(array_diff($pages, ResolveAnnouncementModal::QUIET_ROUTES, self::NO_PAGES)));
    }

    public function testEveryQuietRouteExists(): void
    {
        $routes = self::getContainer()->get(RouterInterface::class)->getRouteCollection();

        foreach (ResolveAnnouncementModal::QUIET_ROUTES as $route) {
            // Localized routes are registered per locale (`<name>.en`, ...) with the name as their canonical route
            self::assertTrue($routes->get($route) !== null || $routes->get($route . '.en') !== null, "Route {$route} does not exist");
        }
    }

    public function testNativeAppsTurboFramesAndPagesLoadedAheadGetNothing(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS']);
        self::assertCount(0, $crawler->filter(self::MODAL));

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertCount(0, $crawler->filter(self::MODAL));

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE, server: ['HTTP_SEC_PURPOSE' => 'prefetch;prerender']);
        self::assertCount(0, $crawler->filter(self::MODAL));

        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
    }

    public function testGuestsGetNothing(): void
    {
        $browser = self::createClient();

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::MODAL));
    }

    /**
     * The iPhone app loads a page up to three times while it starts, each load wiping the one before (production,
     * 2026-12-24: the Christmas greeting was used up by a page nobody saw).
     */
    public function testAPageThatIsReplacedBeforeItAskedUsesNothingUp(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        foreach ([1, 2, 3] as $load) {
            $page = $browser->request('GET', self::ORDINARY_PAGE);
            self::assertCount(1, $page->filter('[data-controller="announcement-modal"]'), "Load {$load} may ask");
            self::assertCount(0, $page->filter(self::MODAL), 'The page itself never carries the modal');
        }

        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
        self::assertCount(1, $this->announcementOn($browser, self::ORDINARY_PAGE)->filter(self::MODAL));
    }

    public function testOfTwoOpenTabsOnlyOneGetsIt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);
        $url = (string) $browser->request('GET', self::ORDINARY_PAGE)->filter('[data-controller="announcement-modal"]')->attr('data-announcement-modal-url-value');

        $browser->request('POST', $url, ['page' => self::ORDINARY_PAGE]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $browser->request('POST', $url, ['page' => self::ORDINARY_PAGE]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
    }

    public function testOnlyTheModalThePlayerWouldGetCanBeAskedFor(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE, registeredDaysAgo: 40);

        // A member is not offered a free trial
        $browser->request('POST', '/-/announcement-modal/en/free_trial_offer');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_WITH_STRIPE));

        $browser->request('POST', '/-/announcement-modal/en/no_such_modal');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/-/announcement-modal/en/free_trial_offer');
        self::assertResponseStatusCodeSame(405);
    }

    public function testTheOfferLeadsBackToThePageOnlyWhenItIsOurs(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        $modal = $browser->request('POST', '/-/announcement-modal/de/free_trial_offer', ['page' => 'https://evil.example/']);

        self::assertCount(1, $modal->filter(self::MODAL));
        self::assertCount(0, $modal->filter(self::MODAL . ' input[name="return"]'));
        self::assertStringNotContainsString('Try', $modal->filter('#announcement-modal-title')->text(), 'In the language of the page');
    }

    public function testBrowserReportConfirmsAnImpressionButNeverCreatesOne(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);

        // Nothing was displayed yet - a report out of the blue changes nothing
        $browser->request('POST', '/-/announcement-modal-seen', ['modal' => 'free_trial_offer']);
        $this->assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));

        $this->announcementOn($browser, self::ORDINARY_PAGE);
        self::assertSame(0, $this->seenImpressions($browser));

        $browser->request('POST', '/-/announcement-modal-seen', ['modal' => 'free_trial_offer']);
        $this->assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->seenImpressions($browser));

        $browser->request('POST', '/-/announcement-modal-seen', ['modal' => 'no_such_modal']);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAPlayerWithASolvingTimeGetsTheLaunchRevealExactlyOnce(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 1);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'));
        self::assertCount(1, $crawler->filter(self::MODAL . ' [data-controller~="last-piece-reveal"] .lpr-stage'), 'The level assembles inside the modal');
        self::assertCount(1, $crawler->filter(self::MODAL . ' button[data-action="xp-level-reveal#reveal"]'), 'A tap starts it, so the sound can play');
        self::assertCount(0, $crawler->filter(self::MODAL . '[data-autoshow-modal-seen-url-value]'), '"Seen" = the level was revealed, not the modal opened');
        self::assertCount(1, $crawler->filter(self::MODAL . ' a[href="/en/membership"]'), 'A free player gets the member tease');
        self::assertCount(1, $crawler->filter(self::MODAL . ' a[href="/en/my/xp-reveal"]'));

        foreach ([self::ORDINARY_PAGE, '/en/hub'] as $laterPage) {
            $crawler = $this->announcementOn($browser, $laterPage);
            self::assertCount(0, $crawler->filter(self::MODAL), "Never again, not even on {$laterPage}");
        }

        self::assertSame(1, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR, 'xp_launch_reveal'));
    }

    public function testAMemberIsOfferedTheirAchievements(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE, registeredDaysAgo: 40);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO badge (id, player_id, type, earned_at, tier) VALUES (gen_random_uuid(), :player, 'puzzles_solved', " . TestClock::SQL_NOW . ", 1)",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        self::assertCount(1, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'));
        self::assertCount(1, $crawler->filter(self::MODAL . ' a[href="/en/my/xp-reveal?start=1"].btn-primary'), 'Straight to the first achievement card');
        self::assertCount(0, $crawler->filter(self::MODAL . ' a[href="/en/membership"]'));
    }

    public function testAPlayerWithoutSolvingTimesNeverGetsTheLaunchReveal(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 1);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);
        // A player who logged nothing yet: no solving time of their own
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET player_id = :other WHERE player_id = :player',
            ['other' => PlayerFixture::PLAYER_ADMIN, 'player' => PlayerFixture::PLAYER_REGULAR],
        );

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        // The free trial offer may take the page (no waiting period since 2026-12-02) - just never the launch reveal
        self::assertCount(0, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'));
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR, 'xp_launch_reveal'));
    }

    public function testVisitingTheRevealPageFirstUsesTheLaunchModalUp(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 1);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);

        // e.g. from the launch newsletter
        $crawler = $this->announcementOn($browser, '/en/my/xp-reveal');
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::MODAL), 'Never a modal on top of the reveal itself');

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        self::assertCount(0, $crawler->filter(self::MODAL), 'The reveal was seen - no modal offering it again');
        self::assertSame(1, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR, 'xp_launch_reveal'));
    }

    public function testTheLaunchRevealGoesFirstAndThePauseDoesNotHoldItBack(): void
    {
        // Old enough for the free trial offer too
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        self::assertCount(1, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'), 'It wins over the free trial offer');

        // The free trial offer now waits for the pause after the launch modal
        $crawler = $this->announcementOn($browser, '/en/hub');
        self::assertCount(0, $crawler->filter(self::MODAL));
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR));
    }

    public function testTheLaunchRevealIgnoresThePauseAfterAnotherModal(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 40);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO player_modal_impression (id, player_id, modal, displayed_at) VALUES (gen_random_uuid(), :player, 'free_trial_offer', " . TestClock::SQL_NOW . " - INTERVAL '1 day')",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        self::assertCount(1, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'));
    }

    public function testTheLaunchRevealWaitsForAPageThatCanTakeIt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 1);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/membership', '/en/edit-profile', '/en/my/achievement-reveals'] as $quietPage) {
            $crawler = $this->announcementOn($browser, $quietPage);
            self::assertCount(0, $crawler->filter(self::MODAL), "No modal on {$quietPage}");
        }

        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR, 'xp_launch_reveal'));

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
        self::assertCount(1, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'));
    }

    public function testAPlayerWhoSwitchedXpOffNeverGetsTheLaunchReveal(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 1);
        $this->launchRevealNotSeenYet($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET experience_system_opted_out = true WHERE id = :player',
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);

        // The free trial offer may take the page - just never the launch reveal
        self::assertCount(0, $crawler->filter(self::MODAL . '[data-autoshow-modal-name-value="xp_launch_reveal"]'));
        self::assertSame(0, $this->impressions($browser, PlayerFixture::PLAYER_REGULAR, 'xp_launch_reveal'));
    }

    private function launchRevealNotSeenYet(KernelBrowser $browser, string $playerId): void
    {
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "DELETE FROM player_modal_impression WHERE player_id = :player AND modal = 'xp_launch_reveal'",
            ['player' => $playerId],
        );
    }

    private function signedIn(string $playerId, int $registeredDaysAgo, int $andHours = 0): KernelBrowser
    {
        $browser = self::createClient();

        // Fixture players are all registered "now" - put them where the test needs them
        $this->registeredDaysAgo($browser->getContainer()->get(Connection::class), $playerId, $registeredDaysAgo, $andHours);

        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function impressions(KernelBrowser $browser, string $playerId, string $modal = 'free_trial_offer'): int
    {
        $count = $browser->getContainer()->get(Connection::class)
            ->executeQuery(
                'SELECT COUNT(*) FROM player_modal_impression WHERE player_id = :id AND modal = :modal',
                ['id' => $playerId, 'modal' => $modal],
            )
            ->fetchOne();

        return is_numeric($count) ? (int) $count : -1;
    }

    private function seenImpressions(KernelBrowser $browser): int
    {
        $count = $browser->getContainer()->get(Connection::class)
            ->executeQuery('SELECT COUNT(*) FROM player_modal_impression WHERE seen_at IS NOT NULL')
            ->fetchOne();

        return is_numeric($count) ? (int) $count : -1;
    }
}
