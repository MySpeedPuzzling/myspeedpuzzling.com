<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Message\AddPlayerToFavorites;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class HubControllerTest extends WebTestCase
{
    use FoldAssertions;

    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/hub');

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/hub');

        $this->assertResponseIsSuccessful();
    }

    public function testNewcomerSeesTheGettingStartedCardUntilTheyHideIt(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The folded card never stands with a season's card (OneNoticeAboveHomeFeedTest)
        $browser->request('POST', '/en/dismiss-hint', ['type' => 'puzzled_2026_entry']);
        $crawler = $browser->request('GET', '/en/hub');

        self::assertCount(1, $crawler->filter('.getting-started'));
        // The regular fixture player has solving times: the core step is done, so the card is folded
        self::assertCount(1, $crawler->filter('.getting-started details'));
        self::assertCount(0, $crawler->filter('.getting-started details[open]'));

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'getting_started_checklist']);
        self::assertResponseStatusCodeSame(204);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('.getting-started'));
    }

    public function testGettingStartedCountShowsNumbersInEveryLocale(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'puzzled_2026_entry']);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertMatchesRegularExpression('/^\d+ of \d+$/', trim($crawler->filter('.getting-started .fold-count')->text()));

        // Its way out is a button of its own beside the line that folds it
        self::assertFolds([''], $crawler->filter('.getting-started details'));
        self::assertCount(1, $crawler->filter('.getting-started > button[data-action="dismiss-hint#dismiss"]'));

        // The free trial once rewrote this text with its own placeholders - the card showed "%logged% of %required%"
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
            $text = $translator->trans('onboarding.checklist.progress', ['%done%' => 3, '%total%' => 7], locale: $locale);

            self::assertStringNotContainsString('%', $text, $locale);
            self::assertStringContainsString('3', $text, $locale);
            self::assertStringContainsString('7', $text, $locale);
        }
    }

    public function testCardStaysOpenUntilTheFirstPuzzleIsLogged(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));

        $crawler = $browser->request('GET', '/register');
        $form = $crawler->selectButton('Create account')->form();
        $browser->submit($form, [
            $form->getName() . '[email]' => sprintf('hub.newcomer+%s@example.com', bin2hex(random_bytes(4))),
            $form->getName() . '[plainPassword]' => 'a-properly-long-passphrase',
            $form->getName() . '[termsAccepted]' => '1',
        ]);

        // Every visit, not just the first one
        foreach ([1, 2] as $visit) {
            $crawler = $browser->request('GET', '/en/hub');
            self::assertCount(1, $crawler->filter('.getting-started details[open]'), sprintf('Visit %d', $visit));
        }
    }

    public function testTheFinishedListIsShownOnceWithTheWaysOn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'puzzled_2026_entry']);
        // The last step he misses
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPlayerToFavorites(PlayerFixture::PLAYER_REGULAR_USER_ID, PlayerFixture::PLAYER_WITH_STRIPE));

        $card = $browser->request('GET', '/en/hub')->filter('.getting-started');
        self::assertSame('You are all set!', $card->filter('h2.part-title')->text());
        self::assertSame(['/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR], $card->filter('a.btn-primary')->extract(['href']));
        self::assertCount(2, $card->filter('a.btn-outline-primary'));

        self::assertCount(0, $browser->request('GET', '/en/hub')->filter('.getting-started'));
    }

    public function testAnonymousVisitorGetsNoGettingStartedCard(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/hub');

        self::assertCount(0, $crawler->filter('.getting-started'));
    }

    public function testHubIsKeptOutOfTheIndexInEveryLocaleButItsLinksAreFollowed(): void
    {
        $browser = self::createClient();
        $router = self::getContainer()->get(UrlGeneratorInterface::class);

        foreach (['cs', 'en', 'es', 'ja', 'fr', 'de'] as $locale) {
            $crawler = $browser->request('GET', $router->generate('hub', ['_locale' => $locale]));

            $this->assertResponseIsSuccessful();
            self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'), $locale);
        }
    }

    public function testHubStaysNoindexForSignedInPlayers(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/hub');

        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
    }

    public function testHubStaysInTheNavigation(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/msp-rating');

        self::assertCount(1, $crawler->filter('.navbar-nav a[href="/en/hub"]'));
    }

    /**
     * docs/features/home-feed/phase-1-community.md: Statistics and Most active moved to the Community page, Most solved
     * is the Puzzles tab's Popular chart - Home is the catch-up feed (phase-2-feed.md), no Recent activity tabs.
     */
    public function testHomeIsTheFeedAlone(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/hub');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#home-feed'));
        self::assertCount(0, $crawler->filter('#recent-activity, #recent-favorites-activity'));
        // The greeting is for screen readers only
        self::assertCount(1, $crawler->filter('h1.visually-hidden'));

        foreach (['MostActiveSoloPlayers', 'MostSolvedPuzzles', 'GlobalStatistics'] as $component) {
            self::assertStringNotContainsString($component, (string) $browser->getResponse()->getContent(), $component);
        }

        self::assertSelectorTextNotContains('main', 'Most active SOLO players');
        self::assertSelectorTextNotContains('main', 'Most solved puzzle');
    }
}
