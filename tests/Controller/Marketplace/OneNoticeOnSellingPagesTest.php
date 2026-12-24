<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Marketplace;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\HintType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The marketplace and the own sell/swap list show one notice at a time (DESIGN.md "The One Notice Rule"): walked here from the
 * first to the last, each once the one before is closed or done.
 */
final class OneNoticeOnSellingPagesTest extends WebTestCase
{
    use NothingBeforeTheEvents;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MARKETPLACE = '/en/marketplace';
    private const string OWN_LIST = '/en/sell-swap-list/' . self::PLAYER;

    public function testTheMarketplace(): void
    {
        [$browser, $database] = $this->signedIn();
        $this->sellSwapSettings($database, self::PLAYER, null);
        $this->emailConfirmed($database, self::PLAYER, false);

        // "Be careful" goes before "Confirm your e-mail", which can't be closed
        self::assertSame(['marketplace-disclaimer'], $this->notices($browser, self::MARKETPLACE));

        $this->closed($database, self::PLAYER, HintType::MarketplaceDisclaimer);
        self::assertSame(['Confirm your e-mail'], $this->notices($browser, self::MARKETPLACE));

        $this->emailConfirmed($database, self::PLAYER, true);
        $page = $this->page($browser, self::MARKETPLACE);
        self::assertSame(['sell-swap-settings-missing'], $this->names($page));
        self::assertCount(1, $page->filter('.notice .notice-close'));

        $this->closed($database, self::PLAYER, HintType::MarketplaceSettingsChecklist);
        self::assertSame(['marketplace-events-going'], $this->notices($browser, self::MARKETPLACE));

        $this->closed($database, self::PLAYER, HintType::MarketplaceAtEvents);
        self::assertSame([], $this->notices($browser, self::MARKETPLACE));
    }

    public function testTheOwnSellSwapList(): void
    {
        [$browser, $database] = $this->signedIn();
        $this->sellSwapSettings($database, self::PLAYER, null);
        $this->emailConfirmed($database, self::PLAYER, false);

        $page = $this->page($browser, self::OWN_LIST);
        self::assertSame(['sell-swap-settings-missing'], $this->names($page));
        self::assertSame('Set your currency and where you ship', trim($page->filter('.notice-title')->text()));
        self::assertCount(0, $page->filter('.notice .notice-close'), 'it stays until it is done');
        self::assertSame('modal-frame', $page->filter('.notice a')->attr('data-turbo-frame'));

        $this->sellSwapSettings($database, self::PLAYER, '{"currency": "EUR", "shipping_countries": []}');
        self::assertSame('Choose the countries you ship to', trim($this->page($browser, self::OWN_LIST)->filter('.notice-title')->text()));

        $this->sellSwapSettings($database, self::PLAYER, '{"custom_currency": "Shells", "shipping_countries": ["cz"]}');
        self::assertSame(['Confirm your e-mail'], $this->notices($browser, self::OWN_LIST));

        $this->emailConfirmed($database, self::PLAYER, true);
        self::assertSame(['marketplace-events-going'], $this->notices($browser, self::OWN_LIST));

        $this->closed($database, self::PLAYER, HintType::MarketplaceAtEvents);
        self::assertSame([], $this->notices($browser, self::OWN_LIST));
    }

    public function testAnotherPlayersList(): void
    {
        [$browser, $database] = $this->signedIn();
        $this->emailConfirmed($database, self::PLAYER, true);
        $this->sellSwapSettings($database, PlayerFixture::PLAYER_ADMIN, null);

        self::assertSame([], $this->notices($browser, '/en/sell-swap-list/' . PlayerFixture::PLAYER_ADMIN));
    }

    public function testAGuestOnTheMarketplace(): void
    {
        $page = $this->page(self::createClient(), self::MARKETPLACE);

        self::assertSame(['marketplace-disclaimer'], $this->names($page));
        self::assertCount(0, $page->filter('.notice .notice-close'), 'nowhere to remember it');
    }

    /**
     * @return array{KernelBrowser, Connection}
     */
    private function signedIn(): array
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        /** @var Connection $database */
        $database = $browser->getContainer()->get(Connection::class);

        return [$browser, $database];
    }

    /**
     * @return list<string>
     */
    private function notices(KernelBrowser $browser, string $path): array
    {
        return $this->names($this->page($browser, $path));
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $page): array
    {
        return $page->filter('.notice')->each(
            static fn (Crawler $notice): string => $notice->attr('data-testid') ?? trim($notice->filter('.notice-title')->text()),
        );
    }

    private function page(KernelBrowser $browser, string $path): Crawler
    {
        $page = $browser->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $page;
    }
}
