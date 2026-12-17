<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The player code behind "Change" at the profile link (docs/features/settings.md): a small dialog with its own Save, the
 * same form on a page without a script. For members.
 */
final class EditPlayerCodeControllerTest extends WebTestCase
{
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const array IN_MODAL = [
        'HTTP_TURBO_FRAME' => 'modal-frame',
        'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
    ];

    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/edit-player-code');
        self::assertResponseRedirects();
    }

    public function testAPlayerWithoutAMembershipIsLedToIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['GET', 'POST'] as $method) {
            $browser->request($method, '/en/edit-player-code', $method === 'POST' ? ['player_code_form' => ['code' => 'free1']] : []);
            self::assertResponseRedirects('/en/membership', 303);
        }

        self::assertNotSame('free1', $this->codeOf($browser, PlayerFixture::PLAYER_REGULAR));
    }

    public function testInTheDialogTheLinkChangesInPlaceAndTheDialogCloses(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $crawler = $browser->request('GET', '/en/edit-player-code', server: self::IN_MODAL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#modal-frame form[action="/en/edit-player-code"]'), 'The dialog posts to its own address');

        $browser->submit($crawler->filter('form[name="player_code_form"]')->form(), ['player_code_form[code]' => 'Emma7'], self::IN_MODAL);

        self::assertResponseIsSuccessful();
        $answer = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="settings-profile-link"', $answer);
        self::assertStringContainsString('@emma7', $answer);
        self::assertSame('emma7', $this->codeOf($browser, self::MEMBER));
    }

    public function testATakenCodeIsSaidAtTheField(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);
        $before = $this->codeOf($browser, self::MEMBER);

        foreach ([self::IN_MODAL, []] as $headers) {
            $crawler = $browser->request('GET', '/en/edit-player-code', server: $headers);
            $browser->submit(
                $crawler->filter('form[name="player_code_form"]')->form(),
                ['player_code_form[code]' => $this->codeOf($browser, PlayerFixture::PLAYER_REGULAR)],
                $headers,
            );

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('form[name="player_code_form"]', 'This code is already taken');
            self::assertSame($before, $this->codeOf($browser, self::MEMBER));
        }
    }

    public function testAnEmptiedCodeIsSaidAtTheField(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);
        $before = $this->codeOf($browser, self::MEMBER);

        $crawler = $browser->request('GET', '/en/edit-player-code', server: self::IN_MODAL);
        $browser->submit($crawler->filter('form[name="player_code_form"]')->form(), ['player_code_form[code]' => ''], self::IN_MODAL);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('form[name="player_code_form"] .invalid-feedback');
        self::assertSame($before, $this->codeOf($browser, self::MEMBER));
    }

    public function testOnItsOwnPageSavingLeadsBackToTheProfile(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);

        $crawler = $browser->request('GET', '/en/edit-player-code');
        self::assertResponseIsSuccessful();
        $browser->submit($crawler->filter('form[name="player_code_form"]')->form(), ['player_code_form[code]' => 'emma8']);

        self::assertResponseRedirects('/en/edit-profile', 303);
        self::assertSame('emma8', $this->codeOf($browser, self::MEMBER));
    }

    private function codeOf(KernelBrowser $browser, string $playerId): string
    {
        $code = $browser->getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }
}
