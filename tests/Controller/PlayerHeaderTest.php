<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

/**
 * The player header on the pages that show it, and the line under the profile's tabs (docs/features/player-header.md): who sees
 * which actions, tabs and numbers.
 */
final class PlayerHeaderTest extends WebTestCase
{
    use InteractsWithTwigComponents;

    public function testSomebodyElsesProfileHasFollowAndTheRestBehindTheDots(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $actions = $crawler->filter('.player-head-actions.player-head-actions--profile');
        self::assertSame(['Follow', 'More actions'], $this->buttons($actions));
        self::assertCount(1, $actions->filter('a.btn-outline-primary[href*="/en/add-player-to-favorites/' . PlayerFixture::PLAYER_WITH_STRIPE . '"]'));

        $menu = $actions->filter('.dropdown-menu');
        self::assertCount(1, $menu->filter('a[href="/en/messages/new/' . PlayerFixture::PLAYER_WITH_STRIPE . '"][data-turbo-frame="modal-frame"]'));
        self::assertCount(1, $menu->filter('form[action="/en/compare/add"]'));
        self::assertCount(1, $crawler->filter('.more-menu[data-nosnippet], [data-nosnippet] .more-menu'), 'One header, one menu');

        // Insights are the viewer's own: not a tab on someone else's pages
        self::assertSame(['Profile', 'Results', 'Statistics', 'Library'], $this->tabLabels($crawler));
        self::assertSame('page', $crawler->filter('.player-head-tabs .page-tab.active')->attr('aria-current'));
        self::assertSame('nofollow', $crawler->filter('.player-head-tabs .page-tab[href*="/en/player-statistics/"]')->attr('rel'));

        // Membership is a word on the #CODE line; a member is told when there is no tier yet, under the tabs
        self::assertCount(1, $crawler->filter('.player-head-meta a.player-head-member[href="/en/membership"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="standing-tier"][href*="#skill-tier"]'));
        self::assertCount(0, $crawler->filter('.player-header [data-testid^="standing-"]'));

        // The name is the page's one H1
        self::assertCount(1, $crawler->filter('h1'));
        self::assertSame('Sarah Williams', trim($crawler->filter('h1.player-head-name')->text()));
    }

    public function testTheProfileHasTheHeaderOfTheOtherPages(): void
    {
        // The rows differ in Share (own) or in nothing (somebody else's), so the tabs stay where they are from page to page
        $profile = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::ensureKernelShutdown();
        $results = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-results/' . PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertMatchesRegularExpression('/^Lv \d+$/', $profile->filter('.player-head-avatar .xp-level-tab')->text());

        foreach (['.player-head-avatar', '.player-head-info'] as $part) {
            self::assertSame(
                str_replace('player-profile', 'player-results', $profile->filter('.player-header--slim ' . $part)->html()),
                str_replace('player-profile', 'player-results', $results->filter('.player-header--slim ' . $part)->html()),
            );
        }

        self::assertSame($this->tabLabels($profile), $this->tabLabels($results));
    }

    public function testAFavoriteIsAFilledButtonThatRemovesIt(): void
    {
        // PLAYER_WITH_FAVORITES has PLAYER_REGULAR in favorites
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_FAVORITES, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $button = $crawler->filter('.player-head-actions a.btn-primary[href*="/en/remove-player-from-favorites/' . PlayerFixture::PLAYER_REGULAR . '"]');
        self::assertCount(1, $button);
        self::assertSame('Following, Unfollow', $button->attr('aria-label'));
        self::assertCount(1, $crawler->filter('.player-head .dropdown-menu a[href*="/en/remove-player-from-favorites/"]'));
    }

    public function testTheFavoriteToggleReturnsToThePageItWasUsedOn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $library = '/en/puzzle-library/' . PlayerFixture::PLAYER_WITH_STRIPE;
        $browser->request('GET', '/en/add-player-to-favorites/' . PlayerFixture::PLAYER_WITH_STRIPE . '?return=' . rawurlencode($library));

        self::assertResponseRedirects($library);

        // Anything else than a path on this site is ignored
        $browser->request('GET', '/en/remove-player-from-favorites/' . PlayerFixture::PLAYER_WITH_STRIPE . '?return=' . rawurlencode('https://evil.example/'));

        self::assertResponseRedirects('/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testOwnProfileOffersShareAndEditAndFiveTabs(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $actions = $crawler->filter('.player-head .player-head-actions');
        // Share is the one button, quiet like every other in the row; Edit is behind the dots
        self::assertSame(['Share', 'More actions'], $this->buttons($actions));
        self::assertCount(1, $actions->filter('button.btn-outline-primary.player-head-share[data-controller="share-link"]'));
        self::assertCount(1, $actions->filter('.dropdown-menu a[href="/en/edit-profile"]'));
        self::assertCount(0, $crawler->filter('[href*="/en/add-player-to-favorites/"]'));
        self::assertCount(0, $crawler->filter('[data-testid="block-player"]'));

        self::assertSame(['Profile', 'Results', 'Statistics', 'Insights', 'Library'], $this->tabLabels($crawler));

        $menu = $crawler->filter('.player-head .dropdown-menu');
        self::assertCount(1, $menu->filter('a[href="/en/export-puzzler-data/' . PlayerFixture::PLAYER_WITH_STRIPE . '"]'));
        // Only a private profile gets the allow list in the menu
        self::assertCount(0, $menu->filter('a[href="/en/who-can-see-my-profile"]'));
    }

    public function testOwnPrivateProfileLinksTheAllowListAndHasNoTier(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_PRIVATE, '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertCount(1, $crawler->filter('.profile-about-card a.player-head-private[href="/en/who-can-see-my-profile"]'));
        self::assertCount(1, $crawler->filter('.player-head .dropdown-menu a[href="/en/who-can-see-my-profile"]'));
        self::assertCount(0, $crawler->filter('[data-testid="standing-tier"]'));
    }

    public function testGuestSeesNoLockAndNoMessage(): void
    {
        $crawler = $this->page(null, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $crawler->filter('[data-testid="standing-tier"], .player-header [data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(1, $crawler->filter('.player-head-actions > a[href*="/en/add-player-to-favorites/"]'));
        // The QR code of the profile's link is for everybody (docs/features/profile-link.md)
        self::assertCount(0, $crawler->filter('.player-head-actions a[data-turbo-frame="modal-frame"]:not([href*="/profile-qr-code/"])'));
        self::assertCount(0, $crawler->filter('[data-testid="block-player"]'));
    }

    public function testHiddenPrivateProfileShowsNoNameNoStandingNoTabs(): void
    {
        $crawler = $this->page(null, '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertSame('Hidden Puzzler', trim($crawler->filter('h1.player-head-name')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="player-standing"], .player-signs'));
        self::assertCount(0, $crawler->filter('.page-tabs'));
        // Nothing to compare: no button, no menu items
        self::assertCount(0, $crawler->filter('.dropdown-menu [href^="/login?return="]'));
        self::assertStringNotContainsString('comparison', $crawler->filter('.player-head .dropdown-menu')->text());
    }

    public function testCompareAddsSomebodyNotInTheViewersLineUp(): void
    {
        // PLAYER_ADMIN's line-ups are empty
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $form = $crawler->filter('.player-head-actions .dropdown-menu form[action="/en/compare/add"]');
        self::assertCount(1, $form);
        self::assertSame('post', $form->attr('method'));
        self::assertSame('p-' . PlayerFixture::PLAYER_WITH_STRIPE, $form->filter('input[name="subject"]')->attr('value'));
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $form->filter('input[name="return"]')->attr('value'));
        self::assertNotEmpty($form->filter('input[name="_token"]')->attr('value'));

        self::assertStringContainsString('Add to comparison', $form->text());
        $menu = $crawler->filter('.player-head .dropdown-menu');
        self::assertCount(0, $menu->filter('.badge, .label-pill'), 'No "New" badge in the menu');
        self::assertCount(0, $menu->filter('form[action="/en/compare/remove"]'));

        // The old 1:1 page is gone from the header
        self::assertCount(0, $crawler->filter('[href*="/compare-with-puzzler/"]'));
    }

    public function testCompareOpensTheComparisonWhenTheyAreInTheLineUp(): void
    {
        // PLAYER_WITH_STRIPE has PLAYER_ADMIN in the Solo line-up
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        $menu = $crawler->filter('.player-head .dropdown-menu');
        self::assertCount(1, $menu->filter('a.dropdown-item[href="/en/compare?kind=solo"]'));
        $remove = $menu->filter('form[action="/en/compare/remove"]');
        self::assertCount(1, $remove);
        self::assertSame('p-' . PlayerFixture::PLAYER_ADMIN, $remove->filter('input[name="subject"]')->attr('value'));
        self::assertStringContainsString('Remove from comparison', $remove->text());
        self::assertCount(0, $menu->filter('form[action="/en/compare/add"]'));
    }

    public function testGuestIsAskedToSignInFirst(): void
    {
        $crawler = $this->page(null, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        // Back to the profile after signing in
        $link = $crawler->filter('.player-head-actions .dropdown-menu a[href^="/login?return="]');
        self::assertCount(1, $link);
        self::assertStringStartsWith('/login?return=', (string) $link->attr('href'));
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR, rawurldecode((string) $link->attr('href')));
        self::assertStringContainsString('Add to comparison', $link->text());

        // No forms for guests - the page stays the same for every guest
        self::assertCount(0, $crawler->filter('form[action^="/en/compare/"]'));
        self::assertCount(0, $crawler->filter('.player-header a[href*="/messages/new/"]'));
    }

    public function testOwnProfileHasNoCompare(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertCount(0, $crawler->filter('form[action^="/en/compare/"]'));
        self::assertCount(0, $crawler->filter('.player-head-favorite'));
    }

    public function testPrivateProfileHiddenFromTheViewerHasNoCompare(): void
    {
        $browser = self::createClient();

        // PLAYER_ADMIN is not on PLAYER_PRIVATE's allow list
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE, $browser);

        self::assertCount(0, $crawler->filter('form[action^="/en/compare/"]'));

        // …while PLAYER_WITH_FAVORITES, who is on it, may compare her
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_FAVORITES, '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE, $browser);
        self::assertCount(1, $crawler->filter('form[action="/en/compare/add"]'));
    }

    public function testRankingOptOutHidesTheTierCompletely(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET ranking_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser);
        self::assertCount(0, $crawler->filter('[data-testid="standing-tier"]'));

        $crawler = $this->page(null, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser);
        self::assertCount(0, $crawler->filter('[data-testid="standing-tier"]'));
    }

    public function testMemberViewerSeesTheTier(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO player_skill (id, player_id, pieces_count, skill_score, skill_tier, skill_percentile, confidence, qualifying_puzzles_count, computed_at)
             VALUES (gen_random_uuid(), :player, 500, 0.8, 5, 87.6, 'high', 12, " . TestClock::SQL_NOW . ")",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser);

        $chip = $crawler->filter('a[data-testid="standing-tier"]');
        self::assertCount(1, $chip);
        self::assertSame('Expert', trim($chip->filter('.player-standing-value')->text()));
        // The tier's limit in words that are true for everybody in it - her own share (12.4 %) is not here
        self::assertSame('Among the top 15%', trim($chip->filter('.player-standing-under')->text()));
        self::assertCount(1, $crawler->filter('.player-standing-part--big[data-testid="standing-tier"]'));
    }

    public function testMessageNeedsOpenDirectMessagesOrAnAcceptedConversation(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET allow_direct_messages = false WHERE id IN (:stripe, :regular)',
            ['stripe' => PlayerFixture::PLAYER_WITH_STRIPE, 'regular' => PlayerFixture::PLAYER_REGULAR],
        );

        // No conversation between them
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser);
        // The message link - "Report" opens in the modal too (docs/features/content-reports.md)
        self::assertCount(0, $crawler->filter('.player-header a[href*="/messages/new/"]'));

        // PLAYER_REGULAR started an accepted conversation with PLAYER_ADMIN
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $browser);
        self::assertCount(1, $crawler->filter('.player-header a[href*="/messages/new/"]'));
    }

    public function testAListViewShowsLibraryAsItsSection(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);

        $current = $crawler->filter('.player-head-tabs .page-tab.active');
        self::assertSame('Library', trim($current->text()));
        self::assertSame('true', $current->attr('aria-current'));
        self::assertCount(0, $crawler->filter('h1.player-head-name'));
    }

    public function testTheOtherPagesHaveOneSmallRowWithEveryActionBehindTheDots(): void
    {
        $results = '/en/player-results/' . PlayerFixture::PLAYER_WITH_STRIPE;
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, $results);
        $header = $crawler->filter('.player-header--slim');

        self::assertCount(1, $header);
        self::assertSame('Sarah Williams', trim($header->filter('h1.player-head-name')->text()));
        self::assertSame('Sarah Williams', $header->filter('.player-head-name')->attr('title'), 'A very long name is cut, so it is in the title too');
        self::assertStringStartsWith('#', trim($header->filter('.player-head-meta > span')->first()->text()));
        self::assertCount(2, $header->filter('.player-head-meta > span'), 'The code and Member, nothing else');
        self::assertCount(1, $header->filter('.player-head-meta .player-head-member'));
        self::assertSame(['Profile', 'Results', 'Statistics', 'Library'], $this->tabLabels($crawler));

        // What the row does not show is not in the page: once ⋯, once the tabs, no chips, no buttons but Follow
        self::assertCount(1, $header->filter('.more-menu'));
        self::assertCount(1, $header->filter('.page-tabs'));
        self::assertCount(0, $crawler->filter('.player-chip, .player-head-role, [data-testid="player-standing"]'));
        self::assertSame(['player-head-favorite', 'more-menu'], $header->filter('.player-head-actions')->children()->each(
            static fn (Crawler $child): string => str_contains((string) $child->attr('class'), 'player-head-favorite') ? 'player-head-favorite' : (str_contains((string) $child->attr('class'), 'more-menu') ? 'more-menu' : '?'),
        ));

        // Behind the dots, with the way back to this page
        $menu = $header->filter('.dropdown-menu');
        self::assertCount(1, $menu->filter('a[href*="/en/add-player-to-favorites/"][href*="return=' . $results . '"]'));
        self::assertCount(1, $menu->filter('a[href="/en/messages/new/' . PlayerFixture::PLAYER_WITH_STRIPE . '"]'));
        self::assertSame($results, $menu->filter('form[action="/en/compare/add"] input[name="return"]')->attr('value'));
        self::assertCount(1, $menu->filter('[data-testid="block-player"]'));
        self::assertCount(0, $menu->filter('[id]'));
    }

    public function testTheOwnSmallRowHasShareAndEditBehindTheDots(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-results/' . PlayerFixture::PLAYER_ADMIN);
        $header = $crawler->filter('.player-header--slim');

        self::assertCount(1, $header->filter('.player-head-actions')->children(), 'The dots alone');
        self::assertCount(1, $header->filter('.dropdown-menu button[data-controller="share-link"]'));
        self::assertCount(1, $header->filter('.dropdown-menu a[href="/en/edit-profile"]'));
        self::assertCount(0, $crawler->filter('.player-head-role, [data-own-organization], [data-player-artist-pages], .player-head-private'), 'These signs are on the profile');
        self::assertSame(['Profile', 'Results', 'Statistics', 'Insights', 'Library'], $this->tabLabels($crawler));

        // The ring is the way to the level, its number is read to a screen reader
        $ring = $header->filter('a.xp-avatar-ring-slim');
        self::assertStringStartsWith('/en/my/xp-history?return=', (string) $ring->attr('href'));
        self::assertStringStartsWith('Level ', (string) $ring->attr('aria-label'));
        self::assertSame('true', $ring->filter('.xp-level-tab')->attr('aria-hidden'), 'The level is read once');
    }

    public function testTheSmallRowOfAHiddenPrivateProfile(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-results/' . PlayerFixture::PLAYER_PRIVATE);
        $header = $crawler->filter('.player-header--slim');

        self::assertSame('Hidden Puzzler', trim($header->filter('h1.player-head-name')->text()));
        self::assertSame('Hidden Puzzler', $header->filter('.player-head-name')->attr('title'));
        self::assertCount(1, $header->filter('.player-head-meta > span'));
        self::assertCount(0, $header->filter('.page-tabs, .xp-avatar-ring'));
        self::assertCount(1, $header->filter('.more-menu'));
    }

    public function testALongNameTakesTwoLinesInsteadOfBeingCut(): void
    {
        $browser = self::createClient();
        $long = [];

        foreach (['Ida Holm', 'Rosa Wintergarden', 'Maximiliane Featherstone', 'パズル大好きな人', ''] as $name) {
            $browser->getContainer()->get(Connection::class)->executeStatement(
                'UPDATE player SET name = :name WHERE id = :id',
                ['name' => $name === '' ? null : $name, 'id' => PlayerFixture::PLAYER_WITH_STRIPE],
            );
            $class = (string) $this->page(null, '/en/player-results/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser)->filter('.player-head-name')->attr('class');
            $long[] = trim(str_replace('player-head-name', '', $class));
        }

        self::assertSame(['', 'is-long', 'is-long is-longer', 'is-long', ''], $long);
    }

    public function testOwnerFormPagesGetTheStripInsteadOfTheHeader(): void
    {
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, '/en/edit-collection/' . CollectionFixture::COLLECTION_PUBLIC);

        self::assertCount(1, $crawler->filter('nav.player-strip'));
        self::assertSame('Library', trim($crawler->filter('.player-strip-section')->text()));
        self::assertCount(0, $crawler->filter('.player-head'));
    }

    public function testStatisticsAndTabPagesHaveOneHeading(): void
    {
        $browser = self::createClient();
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/player-statistics/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser);
        self::assertCount(1, $crawler->filter('h1'));
        self::assertSame('Sarah Williams', trim($crawler->filter('h1')->text()));

        foreach (['/en/activity-calendar/', '/en/puzzle-library/'] as $page) {
            $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, $page . PlayerFixture::PLAYER_WITH_STRIPE, $browser);
            self::assertCount(1, $crawler->filter('h1'), $page);
            self::assertCount(0, $crawler->filter('h1.player-head-name'), $page);
        }
    }

    private function page(null|string $viewer, string $url, null|KernelBrowser $browser = null): Crawler
    {
        $browser ??= self::createClient();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        } else {
            $browser->getCookieJar()->clear();
        }

        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * The names of the buttons in the row, the ones in the list behind the dots left out.
     *
     * @return list<string>
     */
    private function buttons(Crawler $actions): array
    {
        return $actions->children()->each(static function (Crawler $child): string {
            $button = $child->filter('.more-menu')->count() > 0 ? $child->filter('button, summary')->first() : $child;

            return trim((string) ($button->attr('aria-label') ?? $button->text()));
        });
    }

    /**
     * @return list<string>
     */
    private function tabLabels(Crawler $crawler): array
    {
        return $crawler->filter('.player-head-tabs .page-tab')->each(
            // Without the "New" badge a freshly redesigned page carries for a while (statistics_page_is_new(), insights_page_is_new())
            static fn (Crawler $tab): string => trim(str_replace($tab->filter('.label-pill--new')->each(static fn (Crawler $badge): string => $badge->text()), '', $tab->text())),
        );
    }
}
