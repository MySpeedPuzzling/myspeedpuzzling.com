<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlayersControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzlers');

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzlers');

        $this->assertResponseIsSuccessful();
    }

    public function testThePageOpensOnTheWorld(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.players-scope-option.is-active', 'World');
        self::assertSelectorExists('meta[name="robots"][content="index, follow"]');
    }

    public function testAScopeOpensThatCountryAsANoindexVariant(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzlers?scope=cz');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.players-scope-option.is-active', 'Czechia');
        self::assertSelectorExists('meta[name="robots"][content="noindex, follow"]');
    }

    public function testAnUnknownScopeIsTheWorld(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzlers?scope=xx');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.players-scope-option.is-active', 'World');
    }

    public function testASignedInPlayerGetsTheirCountryOneTapAway(): void
    {
        $browser = self::createClient();
        // John Doe lives in Czechia
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.players-scope-switch a[href="/en/puzzlers?scope=cz"]');
    }

    public function testTheCountryTypeaheadListsWorldFirstThenTheCountriesWithTheMostPuzzlers(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');

        self::assertResponseIsSuccessful();
        $select = $crawler->filter('select#players-scope-select[data-controller="country-typeahead"]');
        self::assertCount(1, $select);

        // It picks another country than the chips show (R4-18): "Another country…", then World, then the countries
        $options = $select->filter('option');
        self::assertSame('', $options->first()->attr('value'));
        self::assertSame('Another country…', $options->first()->text());
        self::assertSame('Another country…', $select->attr('data-country-typeahead-placeholder-value'));
        self::assertSame([''], $select->filter('option[selected]')->each(static fn ($option): string => (string) $option->attr('value')));
        self::assertSame('world', $options->eq(1)->attr('value'));
        self::assertSame('bi bi-globe2', $options->eq(1)->attr('data-icon'));

        $counts = $options->slice(2)->each(static fn ($option): int => (int) str_replace(',', '', (string) $option->attr('data-count')));
        self::assertNotEmpty($counts);
        $sorted = $counts;
        rsort($sorted);
        self::assertSame($sorted, $counts, 'Most puzzlers first');
        self::assertSame('fi fi-cz', $select->filter('option[value="cz"]')->attr('data-icon'));
    }

    /**
     * R4-18: a guest on the world saw "World" twice - the active chip and the select under it. The chips name the
     * country the short way, in the page's language
     */
    public function testWorldIsNamedOnceAndTheChipsUseTheShortLocalisedName(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#players-scope-select option[selected][value="world"]'));
        self::assertSame(['World'], $crawler->filter('.players-scope-switch .players-scope-option:not([hidden])')->each(static fn ($chip): string => trim($chip->text())));

        $crawler = $browser->request('GET', '/en/puzzlers?scope=gb');
        self::assertResponseIsSuccessful();
        self::assertSame('United Kingdom', trim($crawler->filter('.players-scope-option.is-active .players-scope-option-name')->text()));

        $crawler = $browser->request('GET', '/puzzleri?scope=gb');
        self::assertResponseIsSuccessful();
        self::assertSame('Spojené království', trim($crawler->filter('.players-scope-option.is-active .players-scope-option-name')->text()));

        // The picker shows the Czech name and still finds the English one and the code (Players page and Directory)
        foreach (['/puzzleri', '/puzzleri/vsichni'] as $page) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful();

            $czechia = $crawler->filter('select.country-typeahead option[value="cz"]');
            self::assertCount(1, $czechia, $page);
            self::assertSame('Česko', trim($czechia->text()), $page);
            self::assertSame('Czechia cz', $czechia->attr('data-search'), $page);
        }
    }

    public function testThePageNoLongerListsTheViewersFavorites(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.players-favorites');
    }
}
