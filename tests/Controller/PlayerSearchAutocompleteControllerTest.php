<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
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
}
