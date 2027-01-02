<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Wishlist;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "We can tell you when a puzzle from your wishlist is offered" - once, on one's own wishlist (docs/features/quiet-notices.md)
 */
final class QuietNoticeOfferTest extends WebTestCase
{
    use BorrowSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OWN_LIST = '/en/wish-list/' . self::PLAYER;
    private const string LINE = '[data-testid="quiet-notice-wishlist_offers"]';
    private const string APP = 'Hotwire Native iOS; bridge-components: [push]; MySpeedPuzzling/1.5.0 Mozilla/5.0';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, self::PLAYER);
    }

    public function testAYesTurnsTheBellAndThePhoneOnAndIsNeverAskedAgain(): void
    {
        self::assertStringContainsString('We can tell you when a puzzle from your wishlist is offered.', $this->line()->text());

        $answer = $this->tap('yes');
        self::assertSame('Done, you will hear from us. Settings', $answer->filter(self::LINE)->text());
        self::assertSame('/en/notification-settings/puzzlers', $answer->filter(self::LINE . ' a')->attr('href'));
        self::assertTrue($this->isOn());
        self::assertTrue($this->push());
        self::assertCount(0, $this->line());

        // Off in the settings later: an answer too
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditMessagingSettings(self::PLAYER, null, null, null, null, null, notifyWishlistOffers: false));
        self::assertFalse($this->isOn());
        self::assertCount(0, $this->line());
    }

    public function testANoIsQuietAndForGood(): void
    {
        self::assertSame('', $this->tap('no')->filter(self::LINE)->text());
        self::assertFalse($this->isOn());
        self::assertFalse($this->push());
        self::assertCount(0, $this->line());
    }

    public function testWhoeverSwitchedItInTheSettingsIsNotAsked(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EditMessagingSettings(self::PLAYER, null, null, null, null, null, notifyWishlistOffers: true));
        $bus->dispatch(new EditMessagingSettings(self::PLAYER, null, null, null, null, null, notifyWishlistOffers: false));

        self::assertCount(0, $this->line());
    }

    public function testAPhoneSwitchTurnedOffByThemselvesStaysOff(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditPushSettings(self::PLAYER, [PushCategory::WishlistOffers->value => false]));
        $this->tap('yes');

        self::assertTrue($this->isOn());
        self::assertFalse($this->push());
    }

    public function testAnAppThatMayNotNotifyYetSaysWhere(): void
    {
        $this->browser->setServerParameter('HTTP_USER_AGENT', self::APP);

        self::assertSame('Done. On this device notifications are still off. Turn them on', $this->tap('yes')->filter(self::LINE)->text());
    }

    public function testNotOnAnEmptyListNorOnSomebodyElses(): void
    {
        self::assertCount(0, $this->browser->request('GET', '/en/wish-list/' . PlayerFixture::PLAYER_WITH_STRIPE)->filter(self::LINE));

        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM wish_list_item WHERE player_id = ?', [self::PLAYER]);
        self::assertCount(0, $this->browser->request('GET', self::OWN_LIST)->filter(self::LINE));
    }

    public function testWithoutAValidTokenNothingIsSaved(): void
    {
        $this->browser->request('POST', '/en/tell-me/wishlist_offers', ['answer' => 'maybe', '_token' => 'csrf-token'], [], ['HTTP_TURBO_FRAME' => 'quiet-notice-wishlist_offers']);
        self::assertResponseStatusCodeSame(422);
        self::assertNull(self::getContainer()->get(QuietNoticeAnswerRepository::class)->find(self::PLAYER, QuietNotice::WishlistOffers));
    }

    private function line(): Crawler
    {
        $this->seedWishOnce();
        $line = $this->browser->request('GET', self::OWN_LIST)->filter(self::LINE);
        self::assertResponseIsSuccessful();

        return $line;
    }

    private function seedWishOnce(): void
    {
        $database = self::getContainer()->get(Connection::class);

        if ($database->fetchOne('SELECT 1 FROM wish_list_item WHERE player_id = ?', [self::PLAYER]) === false) {
            $this->seedWished(self::PLAYER, $this->seedPuzzle(500));
        }
    }

    private function tap(string $answer): Crawler
    {
        $button = $this->line()->filter('button[value="' . $answer . '"]');
        $crawler = $this->browser->submit($button->form(), [], ['HTTP_TURBO_FRAME' => 'quiet-notice-wishlist_offers']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function isOn(): null|bool
    {
        return self::getContainer()->get(QuietNoticeAnswerRepository::class)->find(self::PLAYER, QuietNotice::WishlistOffers)?->isOn;
    }

    private function push(): bool
    {
        return self::getContainer()->get(GetPushTargets::class)->settingsOf(self::PLAYER)['wishlist_offers'];
    }
}
