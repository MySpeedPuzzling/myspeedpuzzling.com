<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OAuth2;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RequestApiAccessControllerTest extends WebTestCase
{
    /**
     * Every field that is kept, by name: a new one on this page is added here on purpose - never a secret or a token
     */
    public function testTheRequestForApiAccessKeepsItsWords(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_WITH_STRIPE)->acceptFairUsePolicy(TestClock::now());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/en/request-api-access');
        $fields = $page->filter('form [data-controller~="kept-words"]');

        self::assertSame([
            ['request_api_access_form[clientName]', PlayerFixture::PLAYER_WITH_STRIPE, 'api-request-name'],
            ['request_api_access_form[clientDescription]', PlayerFixture::PLAYER_WITH_STRIPE, 'api-request-description'],
            ['request_api_access_form[purpose]', PlayerFixture::PLAYER_WITH_STRIPE, 'api-request-purpose'],
            ['request_api_access_form[redirectUris]', PlayerFixture::PLAYER_WITH_STRIPE, 'api-request-addresses'],
        ], $fields->extract(['name', 'data-kept-words-player-value', 'data-kept-words-place-value']));

        // An empty line between two addresses: stored as a list all the same, without a gap
        $form = $page->filter('form[name="request_api_access_form"]')->form([
            'request_api_access_form[clientName]' => 'Quokka counter',
            'request_api_access_form[clientDescription]' => 'Counts quokkas',
            'request_api_access_form[purpose]' => 'To know how many there are',
            'request_api_access_form[redirectUris]' => "https://quokka.example/one\n\nhttps://quokka.example/two",
        ]);

        $browser->submit($form);
        self::assertResponseRedirects();
        self::assertSame(
            ['requested_scopes' => '["profile:read"]', 'redirect_uris' => '["https:\\/\\/quokka.example\\/one","https:\\/\\/quokka.example\\/two"]'],
            self::getContainer()->get(Connection::class)->fetchAssociative("SELECT requested_scopes, redirect_uris FROM oauth2_client_request WHERE client_name = 'Quokka counter'"),
        );
    }
}
