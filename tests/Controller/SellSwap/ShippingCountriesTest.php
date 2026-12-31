<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetWishlistMarketplaceAvailability;
use SpeedPuzzling\Web\Results\MarketplaceListingItem;
use SpeedPuzzling\Web\Services\WishlistOfferRules;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Ships to" is asked by the database inside the stored JSON, and only a list holds a country there. The form takes an unticked
 * country out of what it was opened with, so its array has a gap - stored as it is, that would be an object.
 */
final class ShippingCountriesTest extends WebTestCase
{
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string READER = PlayerFixture::PLAYER_REGULAR;
    private const string OFFER = SellSwapListItemFixture::SELLSWAP_01;
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_01;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, self::SELLER);
    }

    public function testOffersAreFoundAfterACountryIsTakenOut(): void
    {
        $this->database()->executeStatement("UPDATE player SET country = 'de' WHERE id = :id", ['id' => self::READER]);
        $this->database()->executeStatement('UPDATE player SET sell_swap_list_settings = NULL WHERE id = :id', ['id' => self::SELLER]);
        $this->database()->executeStatement('DELETE FROM wish_list_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => self::READER, 'puzzle' => self::PUZZLE]);
        $this->database()->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::READER, 'puzzle_id' => self::PUZZLE, 'added_at' => '2026-01-01 12:00:00']);

        $this->saveCountries(['cz', 'sk', 'de']);
        self::assertSame(['["cz", "sk", "de"]', true, true, true], [$this->stored(), ...$this->isFoundFrom('de')]);

        $this->saveCountries(['cz', 'de']);
        self::assertSame(['["cz", "de"]', true, true, true], [$this->stored(), ...$this->isFoundFrom('de')]);

        $this->saveCountries(['cz']);
        self::assertSame(['["cz"]', false, false, false], [$this->stored(), ...$this->isFoundFrom('de')]);
    }

    /**
     * Stored with a gap before: a list again with whatever the seller changes next. (A save without a change writes nothing.)
     */
    public function testCountriesStoredWithAGapBecomeAListWithTheNextChange(): void
    {
        $this->database()->executeStatement(
            'UPDATE player SET sell_swap_list_settings = :settings WHERE id = :id',
            ['settings' => '{"currency": "EUR", "shipping_countries": {"0": "cz", "2": "de"}}', 'id' => self::SELLER],
        );

        $this->saveCountries(null, cost: '5 EUR');
        self::assertSame('["cz", "de"]', $this->stored());
    }

    /**
     * @param null|list<string> $countries null = as the form shows them
     */
    private function saveCountries(null|array $countries, string $cost = ''): void
    {
        $form = $this->browser->request('GET', '/en/edit-sell-swap-list/' . self::SELLER)->filter('form[name="edit_sell_swap_list_settings_form"]')->form();

        if ($countries !== null) {
            $form['edit_sell_swap_list_settings_form[shippingCountries]'] = $countries;
        }

        $form['edit_sell_swap_list_settings_form[shippingCost]'] = $cost;
        $this->browser->submit($form);
        self::assertResponseRedirects();
    }

    private function stored(): mixed
    {
        return $this->database()->fetchOne("SELECT (sell_swap_list_settings::jsonb -> 'shipping_countries')::text FROM player WHERE id = :id", ['id' => self::SELLER]);
    }

    /**
     * @return array{bool, bool, bool} by the marketplace's filter, counted on a wishlist, by the rule of the wishlist's notice
     */
    private function isFoundFrom(string $country): array
    {
        $container = self::getContainer();
        $offers = $container->get(GetMarketplaceListings::class)->search(shipsToCountry: $country, sellerId: self::SELLER);
        $wished = $container->get(GetWishlistMarketplaceAvailability::class)->forPuzzles([self::PUZZLE], self::READER, $country);
        $rule = $container->get(WishlistOfferRules::class)->sqlIsThereFor('ssli', 'reader.id');

        return [
            array_any($offers, static fn (MarketplaceListingItem $offer): bool => $offer->itemId === self::OFFER),
            $wished[self::PUZZLE]->shipsToViewer > 0,
            $this->database()->fetchOne("SELECT EXISTS (SELECT 1 FROM sell_swap_list_item ssli CROSS JOIN player reader WHERE ssli.id = :offer AND reader.id = :reader AND {$rule})", ['offer' => self::OFFER, 'reader' => self::READER]) === true,
        ];
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
