<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineModeration;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The lounge's moderation page (online_moderation, its list part and its actions - venue-parts.md §4 "Moderation"):
 * only the event's organisers (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE) open it or act on it - an organiser of another
 * event is refused -, and an action goes through its message and lands in the log.
 */
final class OnlineModerationControllerTest extends WebTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string PAGE = '/en/online-competitions/' . self::COMPETITION . '/moderation';
    // The Results Cup's organiser - not an organiser of the Online Test Cup
    private const string OTHER_ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testGuestsAreSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::PAGE);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAnOrganiserOfAnotherEventAndAParticipantAreRefused(): void
    {
        $browser = self::createClient();
        $scope = $this->scope();

        foreach ([self::OTHER_ORGANISER, PlayerFixture::PLAYER_REGULAR] as $player) {
            TestingLogin::asPlayer($browser, $player);

            $browser->request('GET', self::PAGE);
            self::assertResponseStatusCodeSame(403, 'page');
            $browser->request('GET', self::PAGE . '/list');
            self::assertResponseStatusCodeSame(403, 'list');
            $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'action' => 'mute_everyone', 'day' => $scope]);
            self::assertResponseStatusCodeSame(403, 'act');
        }

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM online_moderation_action'), 'nothing was done');

        // Made an organiser of this event, the same player opens it
        $this->connection()->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::OTHER_ORGANISER]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OTHER_ORGANISER);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testAHostSlowsTheChatAndItIsLogged(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $scope = $this->scope();

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('form[action$="/moderation/act"] input[name="day"][value="' . $scope . '"]')->count(), 'the page acts on the day it shows');

        $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'action' => 'chat_slow', 'day' => $scope]);
        self::assertResponseRedirects();

        self::assertSame('slow', $this->connection()->fetchOne('SELECT chat FROM online_lounge WHERE scope = :scope', ['scope' => $scope]));
        self::assertSame(['chat_slow'], $this->connection()->fetchFirstColumn('SELECT action FROM online_moderation_action'));

        // A day of another event is not this page's
        $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'action' => 'chat_closed', 'day' => 'hall:018d0000-0000-0000-0000-000000000999:2026-10-14']);
        self::assertResponseRedirects();
        self::assertSame('slow', $this->connection()->fetchOne('SELECT chat FROM online_lounge WHERE scope = :scope', ['scope' => $scope]));
    }

    private function scope(): string
    {
        return LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
