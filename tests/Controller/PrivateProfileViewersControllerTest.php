<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The private profile's allow list, end to end through HTTP
 * (docs/features/private-profile-allow-list.md).
 */
final class PrivateProfileViewersControllerTest extends WebTestCase
{
    private const string URL = '/en/who-can-see-my-profile';

    public function testGuestIsSentToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::URL);

        self::assertResponseRedirects();
    }

    /**
     * The page had an English address only: whoever opened it from a German page went on in English
     */
    public function testTheLinkAndTheFormsStayInTheLanguageOfTheOwner(): void
    {
        $browser = self::createClient();
        $this->makeMember($browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $profile = $browser->request('GET', '/de/spieler-profil/' . PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->click($profile->filter('a.player-head-private')->link());

        self::assertResponseIsSuccessful();
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSame('/de/who-can-see-my-profile', $browser->getRequest()->getPathInfo());

        $form = $crawler->filter('form[name="allow_private_profile_viewers_form"]')->form();
        $form['allow_private_profile_viewers_form[players]'] = PlayerFixture::PLAYER_WITH_STRIPE;
        $browser->submit($form);
        self::assertResponseRedirects('/de/who-can-see-my-profile');
    }

    public function testOwnerAllowsAPlayerWhoThenSeesThemAndRemovesThemAgain(): void
    {
        $browser = self::createClient();
        $this->makeMember($browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_PRIVATE);
        $strangerSees = fn (): string => $this->profileAs($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertStringNotContainsString('Jane Smith', $strangerSees());

        // Add through the picker form
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.list-group', 'Michael Johnson');

        $form = $crawler->selectButton('Add')->form();
        $form['allow_private_profile_viewers_form[players]'] = PlayerFixture::PLAYER_WITH_STRIPE;
        $browser->submit($form);
        self::assertResponseRedirects(self::URL);

        self::assertStringContainsString('Jane Smith', $strangerSees());

        // ...and remove
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', self::URL);
        $removeForm = $crawler->filter('form[action$="/' . PlayerFixture::PLAYER_WITH_STRIPE . '/remove"]')->form();
        $browser->submit($removeForm);
        self::assertResponseRedirects(self::URL);

        self::assertStringNotContainsString('Jane Smith', $strangerSees());
    }

    public function testSubmittingNobodyIsAnswered422NotA200TurboWouldDrop(): void
    {
        $browser = self::createClient();
        $this->makeMember($browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $browser->request('GET', self::URL);
        $browser->submit($crawler->selectButton('Add')->form());

        self::assertResponseStatusCodeSame(422);
    }

    public function testPostsWithoutACsrfTokenAreRefused(): void
    {
        $browser = self::createClient();
        $this->makeMember($browser->getContainer()->get(Connection::class), PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('POST', self::URL . '/' . PlayerFixture::PLAYER_ADMIN . '/allow');
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', self::URL . '/' . PlayerFixture::PLAYER_WITH_FAVORITES . '/remove');
        self::assertResponseStatusCodeSame(403);

        $allowed = $browser->getContainer()->get(Connection::class)
            ->executeQuery('SELECT viewer_id FROM private_profile_viewer WHERE owner_id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE])
            ->fetchFirstColumn();
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], $allowed);
    }

    public function testNonMemberIsSentBackToSettings(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::URL);

        self::assertResponseRedirects('/en/settings/privacy');
    }

    public function testWhileTheProfileIsPublicTheListSaysItHasNoEffect(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $line = $browser->request('GET', self::URL)->filter('.status-line');
        self::assertStringContainsString('Your profile is public right now, so this list has no effect.', $line->text());
        self::assertSame('/en/settings/privacy', $line->filter('a')->attr('href'));
        self::assertSelectorTextNotContains('body', 'Your profile is private');
    }

    /**
     * Added by her code, private to the owner: the row says "Hidden Puzzler" and leads nowhere
     */
    public function testAHiddenPlayersRowLeadsNowhere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $browser->getContainer()->get(Connection::class)->executeStatement(
                'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (gen_uuid_v7(), :owner, :viewer, ' . TestClock::SQL_NOW . ')',
                ['owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'viewer' => $viewer],
            );
        }

        $crawler = $browser->request('GET', self::URL);
        $row = $crawler->filter('[data-testid="private-profile-viewer"]')->reduce(
            static fn (Crawler $row): bool => $row->filter('[data-testid="private-profile-viewer-masked"]')->count() === 1,
        );
        self::assertCount(1, $row);
        self::assertSelectorTextContains('[data-testid="private-profile-viewer-masked"]', 'Hidden Puzzler');
        self::assertCount(0, $row->filter('a'));
        self::assertCount(0, $row->filter('[data-player-card]'));
        // Her id stands only in the owner's own forms
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) preg_replace('~<form\b.*?</form>~s', '', $row->html()));
        self::assertCount(1, $row->filter('form[action$="/' . PlayerFixture::PLAYER_PRIVATE . '/remove"]'));

        // Everybody else's row is a link to the profile
        self::assertCount(1, $crawler->filter('[data-testid="private-profile-viewer"] a.player-line[href*="' . PlayerFixture::PLAYER_ADMIN . '"]'));
    }

    public function testAfterTheMembershipEndedPeopleCanBeTakenOffTheListButNobodyAdded(): void
    {
        // Still private, one friend on the list, no membership any more
        $browser = self::createClient();
        $allowed = static fn (): array => $browser->getContainer()->get(Connection::class)
            ->executeQuery('SELECT viewer_id FROM private_profile_viewer WHERE owner_id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE])
            ->fetchFirstColumn();
        self::assertStringContainsString('Jane Smith', $this->profileAs($browser, PlayerFixture::PLAYER_WITH_FAVORITES));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertCount(1, $browser->request('GET', '/en/settings/privacy')->filter('[data-testid="settings-viewers"]'));

        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="private-profile-viewers-ended"]'));
        self::assertCount(1, $crawler->filter('#membersExclusiveModal'), 'what the Members button opens');
        self::assertCount(0, $crawler->filter('form[name="allow_private_profile_viewers_form"]'));
        self::assertCount(0, $crawler->filter('form[action$="/allow"]'));
        $removeForm = $crawler->filter('form[action$="/' . PlayerFixture::PLAYER_WITH_FAVORITES . '/remove"]')->form();

        // A page opened while the membership ran: neither its form nor a suggestion adds anybody
        $browser->request('POST', self::URL, ['allow_private_profile_viewers_form' => ['players' => PlayerFixture::PLAYER_WITH_STRIPE]]);
        self::assertResponseRedirects(self::URL);
        $browser->request('POST', self::URL . '/' . PlayerFixture::PLAYER_WITH_STRIPE . '/allow', ['_token' => $removeForm->getPhpValues()['_token'] ?? null]);
        self::assertResponseRedirects(self::URL);
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], $allowed());

        $browser->submit($removeForm);
        self::assertResponseRedirects(self::URL);
        self::assertSame([], $allowed());

        // The emptied list still opens
        $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="private-profile-viewers-empty"]');
        self::assertStringNotContainsString('Jane Smith', $this->profileAs($browser, PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    public function testASolvedPuzzleNotificationNamesThePrivatePlayerForTheFriendOnlyWhileTheyAreAllowed(): void
    {
        $browser = self::createClient();
        $database = $browser->getContainer()->get(Connection::class);

        // TIME_44: a solo time of the private player
        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE] as $recipient) {
            $database->executeStatement(
                "INSERT INTO notification (id, player_id, type, notified_at, target_solving_time_id) VALUES (:id, :player, 'SubscribedPlayerAddedTime', " . TestClock::SQL_NOW . ", :time)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $recipient, 'time' => PuzzleSolvingTimeFixture::TIME_44],
            );
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications/times');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Jane Smith', (string) $browser->getResponse()->getContent());

        // Somebody who should never have got the row still learns nothing from it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/notifications/times');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Jane Smith', $content);
        self::assertStringContainsString('Hidden Puzzler', $content);

        // Taken off the list, the friend's old notification is masked again
        $database->executeStatement('DELETE FROM private_profile_viewer');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications/times');
        self::assertStringNotContainsString('Jane Smith', (string) $browser->getResponse()->getContent());
    }

    private function profileAs(\Symfony\Bundle\FrameworkBundle\KernelBrowser $browser, string $viewerId): string
    {
        TestingLogin::asPlayer($browser, $viewerId);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseIsSuccessful();

        return (string) $browser->getResponse()->getContent();
    }

    private function makeMember(Connection $database, string $playerId): void
    {
        $database->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, granted_until) VALUES (:id, :player, " . TestClock::SQL_NOW . ", " . TestClock::SQL_NOW . " + INTERVAL '1 year')",
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId],
        );
    }
}
