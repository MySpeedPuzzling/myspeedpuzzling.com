<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlayerSearchAutocompleteControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/player-search-autocomplete/?query=test');

        $this->assertResponseRedirects();
    }

    public function testLoggedInUserCanAccessEndpoint(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/player-search-autocomplete/?query=test');

        $this->assertResponseIsSuccessful();
    }

    /**
     * Players are shown as "#CODE" (the collection form's player search says "by name or #code")
     */
    public function testACodeIsFoundWithItsHashToo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['player4', '#player4', ' #PLAYER4'] as $query) {
            $browser->request('GET', '/en/player-search-autocomplete/?query=' . urlencode($query));
            self::assertResponseIsSuccessful();
            self::assertContains(PlayerFixture::PLAYER_WITH_STRIPE, array_column((array) json_decode((string) $browser->getResponse()->getContent(), true), 'value'), $query);
        }
    }

    public function testTheTownTellsTwoPeopleOfOneNameApart(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET city = :city WHERE id = :id', ['city' => ' <b>Old</b> Town ', 'id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame('&lt;b&gt;Old&lt;/b&gt; Town', $this->towns($browser, PlayerFixture::PLAYER_REGULAR_NAME)[PlayerFixture::PLAYER_REGULAR]);
        // A private player found by the whole code: no town, as no name
        self::assertSame('', $this->towns($browser, 'player2')[PlayerFixture::PLAYER_PRIVATE]);

        // Who blocked somebody finds neither them nor their town, not even by the code
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertArrayNotHasKey(PlayerFixture::PLAYER_PRIVATE, $this->towns($browser, 'player2'));
    }

    /**
     * The list shows the town from its own field, never from the ready-made row: an online event's pages leave it out
     */
    public function testAnOnlineEventsPickerLeavesTheTownOut(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $picker = '[data-controller="player-search-autocomplete"]';

        foreach ([CompetitionSeriesFixture::EDITION_EJJ_68 => 'false', CompetitionFixture::COMPETITION_WJPC_2024 => null] as $competitionId => $town) {
            $page = $browser->request('GET', '/en/edit-event/' . $competitionId);
            self::assertResponseIsSuccessful();
            self::assertSame($town, $page->filter($picker)->attr('data-player-search-autocomplete-town-value'));
        }
    }

    /**
     * @return array<string, string> by player
     */
    private function towns(KernelBrowser $browser, string $query): array
    {
        $browser->request('GET', '/en/player-search-autocomplete/?query=' . urlencode($query));
        self::assertResponseIsSuccessful();
        /** @var list<array{value: string, text: string, town: string}> $rows */
        $rows = json_decode((string) $browser->getResponse()->getContent(), true);

        return array_column($rows, 'town', 'value');
    }
}
