<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\VoucherFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The prices we sell for: the plans on the web's membership page and the gift vouchers. A language only decides where the sign
 * stands and which decimal sign it has; the amount is the one Stripe charges, whatever writes it (Value\PriceText).
 */
final class OurOwnPricesTest extends WebTestCase
{
    /**
     * A quarter off: 112.5 and 93.75 crowns are rounded up, a half never goes to the even neighbour.
     *
     * @return iterable<string, array{string, list<string>, list<string>, list<string>, string, string}>
     */
    public static function provideLanguages(): iterable
    {
        // A month, then "works out at" of the yearly plan and a year; with the discount the old price is crossed out before the
        // new one. The gifts: 3 months, then 6, 9 and 12 with what one month comes to
        $euro = [['6.00', '5.00', '60.00'], ['6.00', '4.50', '3.75', '60.00', '45.00'], ['18', '30', '5', '45', '5', '60', '5']];
        $crowns = [['150', '125', '1500'], ['150', '113', '94', '1500', '1125'], ['450', '750', '125', '1125', '125', '1500', '125']];

        yield 'en' => ['en', ...$euro, '€4.50 / month', '€45'];
        yield 'cs' => ['cs', ...$crowns, '113_Kč / měsíc', '1125_Kč'];
        yield 'de' => ['de', ...$euro, '4,50_€ / Monat', '45_€'];
        yield 'es' => ['es', ...$euro, '4,50_€ / mes', '45_€'];
        yield 'fr' => ['fr', ...$euro, '4,50_€ / mois', '45_€'];
        yield 'ja' => ['ja', ...$euro, '€4.50 / 月', '€45'];
    }

    /**
     * @param list<string> $plans
     * @param list<string> $discounted
     * @param list<string> $gifts
     */
    #[DataProvider('provideLanguages')]
    public function testEveryLanguageShowsTheSameAmounts(string $locale, array $plans, array $discounted, array $gifts, string $monthly, string $gift): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = fn (string $route): string => self::getContainer()->get(RouterInterface::class)->generate($route, ['_locale' => $locale]);

        self::assertSame($plans, $this->amounts($browser->request('GET', $url('membership')), '.membership-plan-price, .membership-plan-note'));

        $offers = $browser->request('GET', $url('gift_membership'));
        self::assertSame($gifts, $this->amounts($offers, '.gift-offer__price, .gift-offer__note'));

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE voucher SET percentage_discount = 25 WHERE code = :code', ['code' => VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE_CODE]);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET claimed_discount_voucher_id = (SELECT id FROM voucher WHERE code = :code) WHERE id = :id', ['code' => VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE_CODE, 'id' => PlayerFixture::PLAYER_REGULAR]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $page = $browser->request('GET', $url('membership'));
        self::assertSame($discounted, $this->amounts($page, '.membership-plan-price, .membership-plan-note'));
        self::assertSame($gift, $this->text($offers->filter('[data-testid="gift-offer-9"] .gift-offer__price')));
        self::assertSame($monthly, $this->text($page->filter('[data-membership-plan-target="label"]')));
        self::assertSame($monthly, $this->spaces((string) $page->filter('input[name="membership_plan"][value="monthly"]')->attr('data-label')), 'What the button says after another choice');
    }

    /**
     * @return list<string> the numbers in the texts, as an amount is written in code: "1125.50"
     */
    private function amounts(Crawler $page, string $selector): array
    {
        $amounts = [];

        foreach ($page->filter($selector)->each(fn (Crawler $element): string => $this->text($element)) as $text) {
            preg_match_all('~\d+(?:[_ ]\d{3})*(?:[.,]\d+)?~', $text, $numbers);

            foreach ($numbers[0] as $number) {
                $amounts[] = str_replace(['_', ' ', ','], ['', '', '.'], $number);
            }
        }

        return $amounts;
    }

    private function text(Crawler $element): string
    {
        return $this->spaces($element->text());
    }

    private function spaces(string $text): string
    {
        return str_replace("\u{00A0}", '_', $text);
    }
}
