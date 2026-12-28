<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * UserBlockFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE. See docs/features/player-blocklist.md.
 */
final class PlayerBlocklistTest extends WebTestCase
{
    public function testBlockedPlayersProfileDoesNotExistForTheBlocker(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);
        self::assertResponseIsSuccessful();
    }

    public function testBlockIsInvisibleToEveryoneElse(): void
    {
        $browser = self::createClient();

        // A guest
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseIsSuccessful();

        // The blocked player still sees the blocker - one row, one direction
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
    }

    public function testBlockActionIsOfferedOnlyToSignedInVisitorsOfSomeoneElsesProfile(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(0, $crawler->filter('[data-testid="block-player"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        // Its line in the ⋯ menu asks first
        $lines = $crawler->filter('form[data-testid="block-player"][data-turbo-confirm^="Block this player? You will stop seeing"]');
        self::assertSame(['Block'], $lines->extract(['data-native-confirm-button']));

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $crawler->filter('[data-testid="block-player"]'));
    }

    public function testBlockingFromAProfileLandsOnOwnProfileAndHidesThePlayer(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $profileUrl = '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE;
        $crawler = $browser->request('GET', $profileUrl);
        $block = $crawler->filter('form[data-testid="block-player"]');
        // Turbo sends it and asks first, the page does not load anew
        self::assertNull($block->attr('data-turbo'));
        self::assertNull($block->attr('onsubmit'));
        $form = $block->form();

        $browser->submit($form, [], ['HTTP_REFERER' => 'http://localhost' . $profileUrl]);

        self::assertResponseRedirects('/en/my-profile');
        self::assertTrue(
            self::getContainer()->get(GetUserBlocks::class)->isBlocked(PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE),
        );

        $browser->request('GET', $profileUrl);
        self::assertResponseStatusCodeSame(404);
    }

    public function testBlockingNeedsAValidCsrfToken(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', '/en/block-user/' . PlayerFixture::PLAYER_WITH_STRIPE, ['_token' => 'nope']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse(
            self::getContainer()->get(GetUserBlocks::class)->isBlocked(PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE),
        );
    }

    public function testSettingsCountOwnBlocksAndTheirPageUnblocks(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $row = $browser->request('GET', '/en/settings/privacy')->filter('#blocked-players');
        self::assertSame('1', $row->filter('.ns-row-value')->text());

        $section = $browser->click($row->link())->filter('main');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $section->filter('.list-group-item'));
        // Jane is private and John not on her list: a masked row (galleries G3/E3) - never
        // her name, code or id; Unblock goes by the block's own id
        self::assertStringContainsString('Hidden Puzzler', $section->text());
        self::assertStringNotContainsString('Jane Smith', $section->text());
        self::assertStringNotContainsStringIgnoringCase('player2', $section->html());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $section->html());

        $browser->submit($section->filter('.list-group-item form')->form());
        self::assertResponseRedirects();

        self::assertFalse(
            self::getContainer()->get(GetUserBlocks::class)->isBlocked(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE),
        );

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseIsSuccessful();
    }

    public function testAdminImposedBlockHidesThePlayerButIsNeverListed(): void
    {
        $browser = self::createClient();

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source, note) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'admin', 'test')",
            [
                'id' => Uuid::uuid7()->toString(),
                'blocker' => PlayerFixture::PLAYER_WITH_FAVORITES,
                'blocked' => PlayerFixture::PLAYER_WITH_STRIPE,
            ],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseStatusCodeSame(404);

        $crawler = $browser->request('GET', '/en/settings/privacy');
        self::assertSame('None', $crawler->filter('#blocked-players .ns-row-value')->text());

        $crawler = $browser->request('GET', '/en/blocked-users');
        self::assertCount(0, $crawler->filter('.list-group-item'));
    }
}
