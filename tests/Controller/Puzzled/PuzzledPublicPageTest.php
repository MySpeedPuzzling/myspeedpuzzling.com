<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The opt-in public page of a Puzzled year (docs/features/puzzled-2026.md "The public page", Jan 2026-12-09): the
 * owner's whole story, read-only, for anyone with the link once the owner turned it on - the owner's own name as they
 * see it, everybody else in it by the VIEWER's rules; never the owner's share buttons or switch. The gate itself (flag
 * off / on, guest / player / admin): PuzzledGateTest.
 */
final class PuzzledPublicPageTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', true);
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAnOpenedPageShowsTheWholeStoryReadOnly(): void
    {
        $ownerId = $this->owner('PubFull', 'Paula Public');
        $friendId = YearRecapSeeding::player($this->database, 'pubfriend', name: 'Fred Friend');
        YearRecapSeeding::result($this->database, $ownerId, PuzzleFixture::PUZZLE_500_03, '2026-07-01 10:00:00', team: [$friendId]);
        $this->open($ownerId);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026/pubfull');
        self::assertResponseIsSuccessful();
        $response = $this->browser->getResponse();
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        self::assertSame("Paula Public's Puzzled 2026", $crawler->filter('title')->text());
        self::assertStringContainsString('Paula Public', $crawler->filter('[data-testid="puzzled-public-bar"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-admin-preview"]'));
        self::assertStringContainsString('Fred Friend', $crawler->filter('[data-testid="puzzled-slide-together"]')->text());
        self::assertSame('share', $crawler->filter('[data-slide]')->last()->attr('data-slide'));

        // The link preview: the owner's og card, signed; no JSON-LD
        self::assertMatchesRegularExpression('~/en/puzzled/2026/card/og/[a-z]+/[0-9a-f-]+\.jpg$~', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));
        self::assertSame("Paula Public's Puzzled 2026", $crawler->filter('meta[property="og:title"]')->attr('content'));
        self::assertStringEndsWith('/en/puzzled/2026/PubFull', (string) $crawler->filter('meta[property="og:url"]')->attr('content'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content*="noindex"]'));
        self::assertCount(0, $crawler->filter('script[type="application/ld+json"]'));

        // The last slide: the owner's Story card and "See your own" - never the owner's buttons, chips or switch
        $share = $crawler->filter('[data-testid="puzzled-slide-share"]');
        self::assertMatchesRegularExpression('~/en/puzzled/2026/card/story/~', (string) $share->filter('[data-testid="puzzled-public-card"] img')->attr('src'));
        self::assertCount(0, $crawler->filter('[data-controller="puzzled-share"], [data-testid="puzzled-public-switch"], [data-testid="puzzled-card-styles"], [data-testid="puzzled-share"]'));
        // A guest: their own story is behind the sign-in (puzzled_story sends them there and back)
        self::assertSame('/en/puzzled/2026', $share->filter('[data-testid="puzzled-public-own"]')->attr('href'));

        // The card it shows is served to the guest (flag on: every owner's card)
        $this->browser->request('GET', (string) $share->filter('[data-testid="puzzled-public-card"] img')->attr('src'));
        self::assertResponseIsSuccessful();
    }

    /**
     * Opted in by the owner only - a private owner's name is on the page once they confirmed the warning
     */
    public function testAPrivateOwnersConfirmedPageCarriesTheirName(): void
    {
        $ownerId = $this->owner('PubPrivate', 'Priya Private', private: true);
        $this->browser->request('GET', '/en/puzzled/2026/pubprivate');
        self::assertResponseStatusCodeSame(404);

        $this->open($ownerId, confirmed: true);
        $crawler = $this->browser->request('GET', '/en/puzzled/2026/pubprivate');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Priya Private', $crawler->filter('[data-testid="puzzled-public-bar"]')->text());
        self::assertSame("Priya Private's Puzzled 2026", $crawler->filter('title')->text());
        self::assertSame("Priya Private's Puzzled 2026", $crawler->filter('meta[property="og:title"]')->attr('content'));
        self::assertStringContainsString('Priya Private', $crawler->filter('[data-slide="intro"]')->text());
        self::assertStringContainsString('Priya Private', $crawler->filter('[data-testid="puzzled-slide-share"]')->text());
        self::assertStringNotContainsStringIgnoringCase('#pubprivate', (string) $this->browser->getResponse()->getContent(), 'The page masks the owner who opted in');
    }

    /**
     * The public page speaks ABOUT the owner, by name - never to "you" (Jan 2026-12-09): every slide but the last
     * (whose "And what did your year look like?" asks the visitor). The owner's own story keeps speaking to them.
     */
    public function testThePublicPageSpeaksAboutTheOwnerNeverToYou(): void
    {
        $owner = PlayerFixture::PLAYER_WITH_FAVORITES;
        $name = PlayerFixture::PLAYER_WITH_FAVORITES_NAME;
        $friendId = YearRecapSeeding::player($this->database, 'pubvoicefriend', name: 'Vera Voice');

        // A full year (5+ solves: the personality and its why), on weekends, with a friend
        foreach (['2026-05-02', '2026-05-03', '2026-05-09', '2026-05-10', '2026-05-16', '2026-05-17'] as $k => $day) {
            YearRecapSeeding::result($this->database, $owner, [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_01][$k % 2], $day . ' 10:00:00', team: $k === 0 ? [$friendId] : null);
        }

        $this->open($owner);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026/player3');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("This was {$name}'s", $crawler->filter('[data-slide="intro"]')->text());
        self::assertStringContainsString("{$name} put together", $crawler->filter('[data-slide="pieces"]')->text());
        self::assertStringContainsString("{$name} puzzled with friends this year", $crawler->filter('[data-slide="together"]')->text());
        self::assertStringContainsString("{$name}'s puzzle personality", $crawler->filter('[data-slide="last_piece"]')->text());
        self::assertCount(1, $crawler->filter('[data-slide="last_piece"] .pz-why-stat'), 'The why: a count of the year');

        foreach ($crawler->filter('[data-slide]') as $slide) {
            self::assertInstanceOf(\DOMElement::class, $slide);
            $slideName = $slide->getAttribute('data-slide');

            if ($slideName === 'share') {
                continue;
            }

            $texts = [$slide->textContent];

            // The guess's answers ("Spot on! … put together") are said by JavaScript from data-message
            foreach ((new Crawler($slide))->filter('[data-message]') as $option) {
                self::assertInstanceOf(\DOMElement::class, $option);
                $texts[] = $option->getAttribute('data-message');
            }

            foreach ($texts as $text) {
                self::assertDoesNotMatchRegularExpression('~\byou(r|rs)?\b~i', $text, "The {$slideName} slide speaks to the visitor as if they were the owner");
            }
        }

        // Czech: the name, no gendered verb form for it
        $crawler = $this->browser->request('GET', '/cs/puzzled/2026/player3');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("{$name} letos v dobré společnosti", $crawler->filter('[data-slide="together"]')->text());
        self::assertStringContainsString("Puzzle osobnost hráče {$name}", $crawler->filter('[data-slide="last_piece"]')->text());

        // Every language: the name filled in everywhere, no placeholder or key left over
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $crawler = $this->browser->request('GET', "/{$locale}/puzzled/2026/player3");
            self::assertResponseIsSuccessful();
            $html = (string) $this->browser->getResponse()->getContent();
            self::assertStringNotContainsString('%player%', $html, $locale);
            self::assertStringNotContainsString('puzzled.visitor.', $html, $locale);
            self::assertStringNotContainsString('puzzled.card.line.', $html, $locale);

            foreach (['intro', 'pieces', 'together', 'last_piece'] as $slideName) {
                self::assertStringContainsString($name, $crawler->filter("[data-slide=\"{$slideName}\"]")->text(), "{$locale} {$slideName}");
            }
        }

        // The owner's own story still speaks to them
        TestingLogin::asPlayer($this->browser, $owner);
        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('You puzzled with friends this year', $crawler->filter('[data-slide="together"]')->text());
        self::assertStringContainsString('Your puzzle personality', $crawler->filter('[data-slide="last_piece"]')->text());
        self::assertStringNotContainsString("{$name} put together", $crawler->filter('[data-slide="pieces"]')->text());
    }

    /**
     * A private owner's share card carries `#CODE` - their name only while their public page is open (turned on past
     * the warning): the page shows the name anyway. The name is drawn, so the switch changes the card's URL both ways,
     * the switch's answer hands out the new URLs and the old ones are 404s (a turned-off page never leaves the name on
     * a card).
     */
    public function testAPrivateOwnersCardShowsTheNameOnlyWhileThePageIsOpen(): void
    {
        $owner = PlayerFixture::PLAYER_PRIVATE;
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_01, '2026-05-05 10:00:00');
        TestingLogin::asPlayer($this->browser, $owner);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        $codeCard = (string) $crawler->filter('[data-testid="puzzled-share"]')->attr('data-puzzled-share-image-url-value');
        self::assertSame('#PLAYER2', $this->cardName($owner));
        self::assertSame(200, $this->guestGet($codeCard));

        // Turned on without the confirmation: nothing opens, the card stays #CODE
        $this->switch(true);
        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertSame('#PLAYER2', $this->cardName($owner));

        $answer = $this->switch(true, confirmed: true);
        self::assertTrue($answer['open']);
        self::assertSame('Jane Smith', $this->cardName($owner));
        $cards = $answer['cards'];
        self::assertIsArray($cards);
        self::assertArrayHasKey('light', $cards);
        $nameCard = $cards['covers'] ?? $cards['light'];
        self::assertIsString($nameCard);
        self::assertNotSame($codeCard, $nameCard);
        self::assertSame(404, $this->guestGet($codeCard), 'The #CODE card of before is no card any more');
        self::assertSame(200, $this->guestGet($nameCard));

        // The story hands out the same new URL; the public page's cards are the named ones too
        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertSame($nameCard, $crawler->filter('[data-testid="puzzled-share"]')->attr('data-puzzled-share-image-url-value'));
        $crawler = $this->browser->request('GET', '/en/puzzled/2026/player2');
        self::assertResponseIsSuccessful();
        self::assertSame($nameCard, $crawler->filter('[data-testid="puzzled-public-card"] img')->attr('src'));
        self::assertSame(200, $this->guestGet((string) $crawler->filter('meta[property="og:image"]')->attr('content')));

        $answer = $this->switch(false);
        self::assertFalse($answer['open']);
        self::assertSame('#PLAYER2', $this->cardName($owner));
        self::assertSame(404, $this->guestGet($nameCard), 'Turned off: the named card is gone');
        $cards = $answer['cards'];
        self::assertIsArray($cards);
        self::assertSame($codeCard, $cards['covers'] ?? $cards['light'], 'Back to the #CODE card');
        self::assertSame(200, $this->guestGet($codeCard));
    }

    /**
     * The owner's switch: off by default (Copy link copies the site), on → the page opens and Copy link copies it, off
     * → a 404 at once. A private owner sees the warning step and is answered 409 until they confirm it.
     */
    public function testTheOwnerSwitchesThePageOnAndOff(): void
    {
        $owner = PlayerFixture::PLAYER_WITH_FAVORITES;
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_01, '2026-05-05 10:00:00');
        TestingLogin::asPlayer($this->browser, $owner);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        $switch = $crawler->filter('[data-testid="puzzled-public-switch"]');
        self::assertCount(1, $switch);
        self::assertCount(0, $switch->filter('input[role="switch"][checked]'));
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-public-warning"]'), 'A public owner gets no warning');
        self::assertStringContainsString("only you can watch your Puzzled\u{a0}2026", $switch->text());
        self::assertSame('', $crawler->filter('[data-testid="puzzled-share"]')->attr('data-puzzled-share-public-url-value'));

        $answer = $this->switch(true);
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        self::assertTrue($answer['open']);
        self::assertIsString($answer['url']);
        self::assertStringEndsWith('/en/puzzled/2026/player3', $answer['url']);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-public-switch"] input[role="switch"][checked]'));
        self::assertStringContainsString("Anyone with the link can watch your Puzzled\u{a0}2026", $crawler->filter('[data-testid="puzzled-public-switch"]')->text());
        self::assertStringEndsWith('/en/puzzled/2026/player3', (string) $crawler->filter('[data-testid="puzzled-share"]')->attr('data-puzzled-share-public-url-value'));

        $guest = $this->guestGet('/en/puzzled/2026/player3');
        self::assertSame(200, $guest);

        $this->switch(false);
        self::assertSame(404, $this->guestGet('/en/puzzled/2026/player3'));
    }

    public function testAPrivateOwnerIsWarnedFirst(): void
    {
        $owner = PlayerFixture::PLAYER_PRIVATE;
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_01, '2026-05-05 10:00:00');
        TestingLogin::asPlayer($this->browser, $owner);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        $warning = $crawler->filter('[data-testid="puzzled-public-warning"]');
        self::assertCount(1, $warning);
        self::assertSame('alertdialog', $warning->attr('role'));
        self::assertNotNull($warning->attr('hidden'));
        self::assertStringContainsString('Your profile is private', $warning->text());

        $answer = $this->switch(true);
        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertTrue($answer['confirm']);
        self::assertSame(404, $this->guestGet('/en/puzzled/2026/player2'));

        $this->switch(true, confirmed: true);
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        self::assertSame(200, $this->guestGet('/en/puzzled/2026/player2'));

        // Off, then on again: the confirmation went with "off" - the warning is asked again
        $this->switch(false);
        self::assertSame(404, $this->guestGet('/en/puzzled/2026/player2'));
        $answer = $this->switch(true);
        self::assertSame(409, $this->browser->getResponse()->getStatusCode());
        self::assertTrue($answer['confirm']);
        self::assertSame(404, $this->guestGet('/en/puzzled/2026/player2'));
    }

    public function testABadTokenChangesNothing(): void
    {
        $owner = PlayerFixture::PLAYER_WITH_FAVORITES;
        YearRecapSeeding::result($this->database, $owner, PuzzleFixture::PUZZLE_500_01, '2026-05-05 10:00:00');
        TestingLogin::asPlayer($this->browser, $owner);
        $this->browser->request('GET', '/en/puzzled/2026');

        $this->browser->request('POST', '/en/puzzled/2026/public-page', ['_token' => 'nope', 'enabled' => '1'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(404, $this->guestGet('/en/puzzled/2026/player3'));
    }

    /**
     * Everybody else in the story follows the VIEWER: a private co-puzzler stays masked for a guest - no id, code,
     * name, link or avatar anywhere in the markup
     */
    public function testAPrivateCoPuzzlerStaysMaskedForAGuest(): void
    {
        $ownerId = $this->owner('PubMasker', 'Mona Masker');
        $hiddenId = YearRecapSeeding::player($this->database, 'pubhiddenco', private: true, name: 'Hilda Hidden');
        $this->database->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => 'avatars/' . $hiddenId . '-1.jpg', 'id' => $hiddenId]);
        YearRecapSeeding::result($this->database, $ownerId, PuzzleFixture::PUZZLE_1000_01, '2026-06-06 10:00:00', team: [$hiddenId]);
        $this->open($ownerId);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026/pubmasker');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-slide-together"]'), 'No together slide - no canary');
        $content = (string) $this->browser->getResponse()->getContent();

        self::assertStringNotContainsString('Hilda Hidden', $content);
        self::assertStringNotContainsString($hiddenId, $content);
        self::assertStringNotContainsStringIgnoringCase('pubhiddenco', $content);
        self::assertStringNotContainsString('avatars/', $content);
    }

    /**
     * A co-puzzler the viewer blocked is left out for that viewer (a guest still sees them); one the OWNER blocked is
     * left out for everybody - their own story does not name them, so the page they share does not either
     */
    public function testBlockedCoPuzzlersAreLeftOut(): void
    {
        $ownerId = $this->owner('PubBlocks', 'Bea Blocks');
        $viewerBlocked = YearRecapSeeding::player($this->database, 'pubviewblk', name: 'Victor Viewerblocked');
        $ownerBlocked = YearRecapSeeding::player($this->database, 'pubownblk', name: 'Olga Ownerblocked');
        YearRecapSeeding::result($this->database, $ownerId, PuzzleFixture::PUZZLE_1000_01, '2026-06-06 10:00:00', team: [$viewerBlocked]);
        YearRecapSeeding::result($this->database, $ownerId, PuzzleFixture::PUZZLE_1000_02, '2026-06-07 10:00:00', team: [$ownerBlocked]);
        $this->block(PlayerFixture::PLAYER_WITH_STRIPE, $viewerBlocked);
        $this->block($ownerId, $ownerBlocked);
        $this->open($ownerId);

        $guest = $this->content('/en/puzzled/2026/pubblocks');
        self::assertStringContainsString('Victor Viewerblocked', $guest, 'The guest does not see the co-puzzler - no canary');
        self::assertStringNotContainsString('Olga Ownerblocked', $guest);
        self::assertStringNotContainsString($ownerBlocked, $guest);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $viewer = $this->content('/en/puzzled/2026/pubblocks');
        self::assertStringNotContainsString('Victor Viewerblocked', $viewer);
        self::assertStringNotContainsString($viewerBlocked, $viewer);
        self::assertStringNotContainsString('Olga Ownerblocked', $viewer);
    }

    /**
     * A block between the owner and the viewer, either way: the page is a 404 for that viewer (like a gallery shared by
     * link) - a guest still gets it
     */
    public function testABlockBetweenOwnerAndViewerIsA404(): void
    {
        $ownerId = $this->owner('PubBlocker', 'Bruno Blocker');
        $this->open($ownerId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/puzzled/2026/pubblocker');
        self::assertResponseIsSuccessful();

        $this->block($ownerId, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/puzzled/2026/pubblocker');
        self::assertResponseStatusCodeSame(404);

        $this->database->executeStatement('DELETE FROM user_block WHERE blocker_id = :id', ['id' => $ownerId]);
        $this->block(PlayerFixture::PLAYER_WITH_STRIPE, $ownerId);
        $this->browser->request('GET', '/en/puzzled/2026/pubblocker');
        self::assertResponseStatusCodeSame(404);

        self::assertSame(200, $this->guestGet('/en/puzzled/2026/pubblocker'));
    }

    public function testAYearWithoutASolveHasNoPage(): void
    {
        $ownerId = $this->owner('PubGone', 'Gina Gone');
        $this->open($ownerId);
        self::assertSame(200, $this->guestGet('/en/puzzled/2026/pubgone'));

        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :id', ['id' => $ownerId]);
        self::assertSame(404, $this->guestGet('/en/puzzled/2026/pubgone'));
    }

    /**
     * A signed-in viewer with their own story is sent straight to it; one without a solve this year to the site
     */
    public function testSeeYourOwnFollowsTheViewer(): void
    {
        $ownerId = $this->owner('PubOwn', 'Otto Own');
        $this->open($ownerId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', '/en/puzzled/2026/pubown');
        self::assertSame('/en/puzzled/2026', $crawler->filter('[data-testid="puzzled-public-own"]')->attr('href'));

        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $this->database->executeStatement("DELETE FROM puzzle_solving_time WHERE team::text LIKE :id", ['id' => '%' . PlayerFixture::PLAYER_WITH_STRIPE . '%']);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/puzzled/2026/pubown');
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-public-own"]'));
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-public-discover"]'));
    }

    private function cardName(string $ownerId): string
    {
        $recap = self::getContainer()->get(GetYearRecap::class)->forOwner($ownerId, 2026);
        self::assertNotNull($recap);

        return PuzzledCardFacts::of($recap, self::getContainer()->get(GetPlayerProfile::class)->byId($ownerId))->name;
    }

    private function owner(string $code, string $name, bool $private = false): string
    {
        $ownerId = YearRecapSeeding::player($this->database, $code, private: $private, name: $name);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02] as $k => $puzzleId) {
            YearRecapSeeding::result($this->database, $ownerId, $puzzleId, sprintf('2026-0%d-03 10:00:00', $k + 2));
        }

        return $ownerId;
    }

    private function open(string $ownerId, bool $confirmed = false): void
    {
        self::getContainer()->get(EnsureYearRecap::class)->ensure($ownerId, 2026);
        $this->database->executeStatement(
            'UPDATE player_year_recap SET public_page_enabled = true, public_page_enabled_at = ' . TestClock::SQL_NOW . ', public_page_confirmed_while_private = :confirmed WHERE player_id = :id',
            ['id' => $ownerId, 'confirmed' => $confirmed ? 'true' : 'false'],
        );
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function switch(bool $enabled, bool $confirmed = false): array
    {
        $this->browser->request(
            'POST',
            '/en/puzzled/2026/public-page',
            ['_token' => 'csrf-token', 'enabled' => $enabled ? '1' : '0', 'privateOwnerConfirmed' => $confirmed ? '1' : '0'],
            server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
        );
        $response = $this->browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        /** @var array<string, mixed> $answer */
        $answer = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * A request without the signed-in session (a second browser: the guest the link was sent to)
     */
    private function guestGet(string $url): int
    {
        $jar = $this->browser->getCookieJar();
        $cookies = $jar->all();
        $jar->clear();
        $this->browser->request('GET', $url);
        $status = $this->browser->getResponse()->getStatusCode();

        foreach ($cookies as $cookie) {
            $jar->set($cookie);
        }

        return $status;
    }

    private function content(string $url): string
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }
}
