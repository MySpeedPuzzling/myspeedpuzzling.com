<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\SkillTier;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The player card (docs/features/players-page/README.md, stream S1). Fixtures: PLAYER_WITH_STRIPE and PLAYER_ADMIN
 * are members; PLAYER_PRIVATE allows PLAYER_WITH_FAVORITES only; PLAYER_ADMIN's comparison line-ups are empty.
 */
final class PlayerCardControllerTest extends WebTestCase
{
    use ComparisonSeeding;
    use QueryCountAssertions;

    private const string FRAME = 'player-card';

    public function testAFrameRequestAnswersTheCardFrameOnly(): void
    {
        $browser = $this->browser();

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringStartsWith('<turbo-frame id="player-card">', trim($content));
        self::assertStringNotContainsString('<html', $content);
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));

        self::assertSame('John Doe #PLAYER1', trim($crawler->filter('#players-card-name a')->text()));
        self::assertSame('#PLAYER1', trim($crawler->filter('#players-card-name .players-card-code')->text()));
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $crawler->filter('#players-card-name a[data-turbo-frame="_top"]')->attr('href'));
        self::assertSame('Czechia', $crawler->filter('.players-card-who > .visually-hidden')->text());
        self::assertSame(['Solved', 'Pieces', 'Last solved'], $crawler->filter('.players-card-numbers dt')->each(static fn (Crawler $label): string => $label->text()));
        // The feed's compact time - "3 days ago" took two lines and made every tile taller
        self::assertSame('Sun', $crawler->filter('.players-card-numbers time.hf-when')->text());

        // Leaving the card leaves the frame
        $profile = $crawler->filter('a.players-card-profile');
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $profile->attr('href'));
        self::assertSame('_top', $profile->attr('data-turbo-frame'));
    }

    public function testWhoHasNoNameIsCalledByTheCodeOnce(): void
    {
        $browser = $this->browser();
        $this->database()->update('player', ['name' => null], ['id' => PlayerFixture::PLAYER_REGULAR]);

        self::assertSame('#PLAYER1', trim($this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('#players-card-name')->text()));
    }

    /**
     * The picture as in lists: a photo with the flag on its corner, no photo = the whole flag, neither = the first letter
     */
    public function testAPlayerWithoutAPhotoIsTheWholeFlag(): void
    {
        $browser = $this->browser();
        $picture = fn (): Crawler => $this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('.players-card-avatar');

        $flag = $picture();
        self::assertSame('', $flag->text());
        self::assertSame('Czechia', $flag->filter('.lb-avatar-flag.fi-cz')->attr('title'));
        self::assertCount(1, $flag->filter('.fi'), 'no second flag on the corner');

        $this->database()->update('player', ['country' => null], ['id' => PlayerFixture::PLAYER_REGULAR]);
        $letter = $picture();
        self::assertSame('J', $letter->text());
        self::assertCount(0, $letter->filter('.fi'));

        $this->database()->update('player', ['country' => 'cz', 'avatar' => 'players/somebody.jpg'], ['id' => PlayerFixture::PLAYER_REGULAR]);
        $photo = $picture();
        self::assertCount(1, $photo->filter('img.lb-avatar-img'));
        self::assertCount(1, $photo->filter('.lb-flag.fi-cz'));
        self::assertCount(0, $photo->filter('.lb-avatar-flag'));
    }

    public function testADirectVisitIsANoindexPageWithTheProfileAsCanonical(): void
    {
        $browser = $this->browser();

        $crawler = $browser->request('GET', '/en/puzzler-card/' . PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertStringEndsWith('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, (string) $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(1, $crawler->filter('h1.players-card-page-title'));
        self::assertCount(1, $crawler->filter('turbo-frame#player-card .players-card'));
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));
    }

    public function testAGuestSeesTheActivityAndTheTierLocked(): void
    {
        // Before the XP launch (the switch off): only admins see progression
        FixedXpLaunchReadiness::$ready = false;
        $browser = $this->browser();
        $this->seedSkill(PlayerFixture::PLAYER_REGULAR, percentile: 90.0, tier: SkillTier::Expert->value);

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $crawler->filter('.players-card-bars[role="img"]'), 'No activity numbers for a guest');
        self::assertSame('Puzzles per month, for members', trim($crawler->filter('button.players-card-unlock[data-bs-target="#membersExclusiveModal"]')->text()));
        self::assertCount(12, $crawler->filter('.players-card-months-shape[aria-hidden="true"] .members-preview--months > span'));

        // The level (docs/features/xp-levels/launch-2026-10.md) follows XpFeatureGate (launch ready or admin)
        self::assertCount(0, $crawler->filter('.players-card-level'));
        self::assertCount(1, $crawler->filter('button.players-card-tier-locked[data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(0, $crawler->filter('.players-card-tier'));

        // Favorite and Compare ask to sign in first, then land on the profile
        $favorite = $crawler->filter('a.players-card-favorite');
        self::assertSame('/en/add-player-to-favorites/' . PlayerFixture::PLAYER_REGULAR . '?return=/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, rawurldecode((string) $favorite->attr('href')));
        self::assertSame('_top', $favorite->attr('data-turbo-frame'));
        self::assertCount(0, $crawler->filter('form[action="/en/compare/add"]'));
        self::assertCount(1, $crawler->filter('.players-card-buttons a[href^="/login?return="][data-turbo-frame="_top"]'));
    }

    public function testANonMemberSeesTheActivityLockedToo(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertCount(0, $crawler->filter('.players-card-bars[role="img"]'));
        self::assertCount(1, $crawler->filter('.players-card-months-locked'));
    }

    public function testAMemberSeesTheActivityAndTheTier(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->seedSkill(PlayerFixture::PLAYER_REGULAR, percentile: 90.0, tier: SkillTier::Expert->value);

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $crawler->filter('.players-card-months-locked'));
        $strip = $crawler->filter('.players-card-bars[role="img"]');
        self::assertCount(1, $strip);
        self::assertCount(12, $strip->filter('i'));
        self::assertStringStartsWith('Puzzles per month: ', (string) $strip->attr('aria-label'));

        self::assertStringContainsString('Expert', $crawler->filter('.players-card-tier')->text());
        self::assertCount(0, $crawler->filter('.players-card-tier-locked'));
    }

    public function testARankingOptOutShowsNoTier(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->seedSkill(PlayerFixture::PLAYER_REGULAR, percentile: 90.0, tier: SkillTier::Expert->value);
        $this->database()->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.players-card-tier'));

        // Not even the lock for a guest
        $browser->getCookieJar()->clear();
        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $crawler->filter('.players-card-tier-locked'));
    }

    public function testTheLevelFollowsTheExperienceOptOut(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->database()->executeStatement('UPDATE player SET xp_total = 7000, level = 50 WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        $level = $crawler->filter('.players-card-level');
        self::assertSame('Level 50', trim($level->text()));

        $this->database()->executeStatement('UPDATE player SET experience_system_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $crawler->filter('.players-card-level'));
    }

    public function testAPlayerTheViewerBlockedHasNoCard(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        // A bystander sees it
        $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('turbo-frame#player-card .players-card-unavailable'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, (string) $browser->getResponse()->getContent());

        $browser->request('GET', '/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPrivatePlayerHasACardOnlyForTheAllowedFriendAndThemselves(): void
    {
        $browser = $this->browser();

        $crawler = $this->card($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('.players-card-unavailable'));
        self::assertStringNotContainsString('Jane Smith', (string) $browser->getResponse()->getContent());

        $browser->request('GET', '/en/puzzler-card/' . PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseStatusCodeSame(404);

        // A signed-in stranger (a member)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->card($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseStatusCodeSame(404);

        // On her allow list
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->card($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseIsSuccessful();
        self::assertSame('Jane Smith #PLAYER2', trim($crawler->filter('#players-card-name a')->text()));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // The page behind "both solved" opens for the friend as well and lists the same number
        $line = $crawler->filter('[data-testid="players-card-both-solved"]');
        self::assertCount(1, $line);
        $comparison = $browser->request('GET', (string) $line->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertCount((int) $line->filter('strong')->text(), $comparison->filter('[data-testid="comparison-row"]'));

        // Her own card
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $this->card($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.players-card-buttons.is-own'));
        self::assertCount(0, $crawler->filter('.players-card-favorite'));
        self::assertCount(0, $crawler->filter('form[action="/en/compare/add"]'));
    }

    public function testAnUnknownPlayerIsNotFound(): void
    {
        $browser = $this->browser();

        $this->card($browser, Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/puzzler-card/not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheCardCostsTwoStatementsForAGuest(): void
    {
        $browser = $this->browser();

        $this->startCountingQueries($browser);
        $this->card($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        // The profile + the card's numbers
        $this->assertQueryCountAtMost($browser, 2, 'Player card for a guest');
    }

    public function testFavoriteTogglesInsideTheFrame(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $cardPath = '/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_STRIPE;

        $crawler = $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $favorite = $crawler->filter('a.players-card-favorite');
        self::assertSame('Follow', $favorite->attr('aria-label'));
        self::assertNull($favorite->attr('data-turbo-frame'), 'Stays in the frame');
        $href = (string) $favorite->attr('href');
        self::assertSame('/en/add-player-to-favorites/' . PlayerFixture::PLAYER_WITH_STRIPE . '?return=' . $cardPath, rawurldecode($href));

        // Turbo follows the link inside the frame: back to the card, now in favorites, with what happened
        $browser->request('GET', $href, server: ['HTTP_TURBO_FRAME' => self::FRAME]);
        self::assertResponseRedirects($cardPath);
        $crawler = $browser->followRedirect();
        self::assertStringStartsWith('<turbo-frame id="player-card">', trim((string) $browser->getResponse()->getContent()));
        self::assertCount(1, $crawler->filter('a.players-card-favorite.is-on[aria-label="Unfollow"]'));
        self::assertStringContainsString('You follow this puzzler now', $crawler->filter('.players-card-notice[role="status"]')->text());

        // And out again
        $browser->request('GET', (string) $crawler->filter('a.players-card-favorite')->attr('href'), server: ['HTTP_TURBO_FRAME' => self::FRAME]);
        $crawler = $browser->followRedirect();
        self::assertCount(0, $crawler->filter('a.players-card-favorite.is-on'));
        self::assertStringContainsString('You no longer follow', $crawler->filter('.players-card-notice')->text());
    }

    public function testCompareAddsInsideTheFrame(): void
    {
        // PLAYER_ADMIN's line-ups are empty
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $cardPath = '/en/puzzler-card/' . PlayerFixture::PLAYER_REGULAR;

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        $form = $crawler->filter('.players-card-buttons form[action="/en/compare/add"]');
        self::assertCount(1, $form);
        self::assertSame('p-' . PlayerFixture::PLAYER_REGULAR, $form->filter('input[name="subject"]')->attr('value'));
        self::assertSame($cardPath, $form->filter('input[name="return"]')->attr('value'));

        $browser->request('POST', '/en/compare/add', [
            '_token' => 'csrf-token',
            'subject' => 'p-' . PlayerFixture::PLAYER_REGULAR,
            'return' => $cardPath,
        ], server: ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_TURBO_FRAME' => self::FRAME]);
        self::assertResponseRedirects($cardPath);

        $crawler = $browser->followRedirect();
        self::assertCount(0, $crawler->filter('form[action="/en/compare/add"]'));
        $open = $crawler->filter('.players-card-buttons a[href="/en/compare?kind=solo"]');
        self::assertCount(1, $open);
        self::assertSame('_top', $open->attr('data-turbo-frame'));
        self::assertStringContainsString('John Doe added to your comparison.', $crawler->filter('.players-card-notice')->text());
    }

    public function testTheLineOfPuzzlesBothSolvedOpensTheComparisonThatListsThem(): void
    {
        // A free player: comparing with one person needs no membership
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $day = TestClock::now()->modify('-1 day');

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE] as $playerId) {
            foreach ([$first ??= $this->seedPuzzle(500, 'Both one'), $second ??= $this->seedPuzzle(500, 'Both two')] as $puzzleId) {
                $this->seedTime($playerId, $puzzleId, 1500, $day);
            }
        }

        $line = $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE)->filter('[data-testid="players-card-both-solved"]');
        self::assertCount(1, $line);
        self::assertSame('_top', $line->attr('data-turbo-frame'));
        self::assertSame('/en/compare?kind=solo&with=p-' . PlayerFixture::PLAYER_REGULAR . ',p-' . PlayerFixture::PLAYER_WITH_STRIPE, rawurldecode((string) $line->attr('href')));
        $solved = (int) $line->filter('strong')->text();
        self::assertGreaterThanOrEqual(2, $solved);

        $comparison = $browser->request('GET', (string) $line->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertCount($solved, $comparison->filter('[data-testid="comparison-row"]'));

        // Nothing both have solved = no line; a guest has nobody to share it with
        $this->database()->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertCount(0, $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE)->filter('[data-testid="players-card-both-solved"]'));
        $browser->getCookieJar()->clear();
        self::assertCount(0, $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE)->filter('[data-testid="players-card-both-solved"]'));
    }

    public function testTheForSaleLineOpensTheListItCounts(): void
    {
        $browser = $this->browser();

        $line = $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE)->filter('[data-testid="players-card-for-sale"]');
        self::assertSame('/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE, $line->attr('href'));

        $list = $browser->request('GET', (string) $line->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSame((int) $line->filter('strong')->text(), (int) $list->filter('#sellswap-count')->text());

        self::assertCount(0, $this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('[data-testid="players-card-for-sale"]'), 'Sells nothing');
    }

    public function testTheShortcutsAreThePagesOpenToTheViewer(): void
    {
        $browser = $this->browser();
        $words = fn (string $playerId): array => $this->card($browser, $playerId)->filter('.players-card-shortcuts a')->each(static fn (Crawler $link): string => trim($link->text()));

        // Only members have achievements
        self::assertSame(['Library', 'Statistics', 'Calendar', 'Achievements'], $words(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(['Library', 'Statistics', 'Calendar'], $words(PlayerFixture::PLAYER_REGULAR));
        self::assertSame('nofollow', $this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('.players-card-shortcuts a')->eq(1)->attr('rel'));

        $this->database()->executeStatement('UPDATE player SET achievements_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertSame(['Library', 'Statistics', 'Calendar'], $words(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    /**
     * Web: × on top, the star among the buttons. Apps: the star on top, the sheet has a handle; its × is in the page and
     * the switch in _sheet.scss hides it (SheetPullScriptTest)
     */
    public function testTheAppsHaveTheStarOnTopInsteadOfTheClose(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        $web = $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(1, $web->filter('.players-card-head button.players-card-corner[data-players-card-close]'));
        self::assertCount(1, $web->filter('.players-card-buttons a.players-card-favorite'));

        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            $app = $browser->request('GET', '/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_STRIPE, server: ['HTTP_TURBO_FRAME' => self::FRAME, 'HTTP_USER_AGENT' => $userAgent]);
            self::assertCount(1, $app->filter('.players-card-head a.players-card-corner.players-card-favorite'), $platform);
            self::assertCount(0, $app->filter('.players-card-buttons a.players-card-favorite'), $platform);
            self::assertCount(1, $app->filter('.players-card-head button.players-card-close[data-players-card-close]'), $platform);
        }
    }

    /** A guest's card has no line "puzzles you've both solved": in the apps' sheet its grey shapes are lower (players/_card.scss) */
    public function testTheShapesOfAGuestsCardAreMarkedInTheApps(): void
    {
        $browser = self::createClient();
        $app = ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']];
        $shapes = static fn (array $server): Crawler => $browser->request('GET', '/en/faq', server: $server)->filter('#player-card-waiting .players-card-waiting');

        self::assertSame('players-card players-card-waiting', $shapes([])->attr('class'));
        self::assertSame('players-card players-card-waiting is-guest', $shapes($app)->attr('class'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame('players-card players-card-waiting', $shapes($app)->attr('class'));
    }

    private function browser(null|string $viewerId = null): KernelBrowser
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        return $browser;
    }

    private function card(KernelBrowser $browser, string $playerId): Crawler
    {
        return $browser->request('GET', '/en/puzzler-card/' . $playerId, server: ['HTTP_TURBO_FRAME' => self::FRAME]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
