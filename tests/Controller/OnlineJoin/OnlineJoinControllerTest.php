<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineJoin;

use Doctrine\DBAL\Connection;
use Symfony\Component\BrowserKit\Cookie;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCookie;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The join link's pages (docs/features/online-competitions/join-link.md §3.4): the locale-free `/join/{token}`, the
 * form (guest: Turnstile; signed in: "You"), the 303 + the browser's cookie, "You're in", a second visit, 422s with the
 * mistake by its field, the per-address limit, a dead link, the organiser's card and the co-puzzler invite page.
 * HTTPS on: the join cookie is Secure.
 */
final class OnlineJoinControllerTest extends WebTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    protected function setUp(): void
    {
        TurnstileHttpMock::reset();
    }

    public function testTheLocaleFreeLinkRedirectsToTheTranslatedPage(): void
    {
        $browser = $this->browser();
        $token = $this->enableJoin();

        $browser->request('GET', '/join/' . $token, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);

        self::assertResponseStatusCodeSame(302);
        self::assertSame('/en/join/' . $token, $browser->getResponse()->headers->get('Location'));
        self::assertStringContainsString('no-store', self::toStr($browser->getResponse()->headers->get('Cache-Control')));
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
    }

    public function testADeadLinkIsAFriendlyNotFound(): void
    {
        $browser = $this->browser();

        $crawler = $browser->request('GET', '/en/join/NoSuchJoinLinkToken123');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('link_off', $crawler->filter('[data-online-join-state]')->attr('data-online-join-state'));
        self::assertStringNotContainsString('Online Test Cup', self::toStr($browser->getResponse()->getContent()));
    }

    public function testAGuestPassesTheCheckJoinsAndSeesTheirLink(): void
    {
        $browser = $this->browser();
        $token = $this->enableJoin();

        $crawler = $browser->request('GET', '/en/join/' . $token);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', self::toStr($browser->getResponse()->headers->get('Cache-Control')));
        self::assertCount(1, $crawler->filter('input[name="name"]'));
        self::assertCount(1, $crawler->filter('[data-turnstile-target="widget"]'));

        // Without the check: 422, nothing written
        $browser->request('POST', '/en/join/' . $token, $this->fields(['name' => 'Anna Guest']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->joinedCount());

        $browser->request('POST', '/en/join/' . $token, $this->fields(['name' => 'Anna Guest', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_JOIN_TOKEN]));
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/join/' . $token . '?joined=' . self::ROUND, $browser->getResponse()->headers->get('Location'));

        $cookie = null;

        foreach ($browser->getResponse()->headers->getCookies() as $candidate) {
            if ($candidate->getName() === OnlineJoinCookie::NAME && $candidate->getPath() === '/en/join/' . $token) {
                $cookie = $candidate;
            }
        }

        self::assertNotNull($cookie);
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertSame(1, $this->joinedCount());
        $this->keepCookie($browser, $cookie->getValue(), $token);

        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-joined]'));
        self::assertStringContainsString('/compete/', self::toStr($crawler->filter('[data-joined-open]')->attr('href')));
        self::assertCount(1, $crawler->filter('[data-joined-saved]'));

        // Back later: the browser still knows them - their link, never a second form
        $crawler = $browser->request('GET', '/en/join/' . $token);
        self::assertCount(1, $crawler->filter('[data-online-joined]'));

        // "Not you?" forgets it
        $browser->request('POST', '/en/join/' . $token, ['action' => 'forget']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('input[name="name"]'));
    }

    public function testAMistakeIsShownByItsFieldWith422(): void
    {
        $browser = $this->browser();
        $token = $this->enableJoin();

        $crawler = $browser->request('POST', '/en/join/' . $token, $this->fields(['name' => '  ', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_JOIN_TOKEN]));

        self::assertResponseStatusCodeSame(422);
        $name = $crawler->filter('#online-join-name.is-invalid');
        self::assertCount(1, $name);
        self::assertCount(1, $crawler->filter('#' . self::toStr($name->attr('aria-describedby')) . '.invalid-feedback'), 'the sentence belongs to the box');
        self::assertCount(1, $crawler->filter('label[for="online-join-name"] .field-star'));
        // Turnstile was not spent on a mistake of the form
        self::assertSame([], TurnstileHttpMock::requestBodies());
    }

    public function testASignedInPlayerJoinsAsYouWithoutTheCheck(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_FAVORITES);
        $token = $this->enableJoin();

        $crawler = $browser->request('GET', '/en/join/' . $token);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-join-you]'));
        self::assertCount(0, $crawler->filter('input[name="name"]'));
        self::assertCount(0, $crawler->filter('[data-turnstile-target="widget"]'));

        $browser->request('POST', '/en/join/' . $token, $this->fields(['email' => 'michael-' . bin2hex(random_bytes(6)) . '@example.com']));
        self::assertResponseStatusCodeSame(303);
        // A signed-in player's link is never left in the browser (a shared computer, the next person after logout)
        self::assertNull($this->joinCookieOn($browser));
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-joined-mailed]'));
        self::assertSame([], TurnstileHttpMock::requestBodies());
    }

    public function testOneAddressIsLimited(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_FAVORITES);
        $token = $this->enableJoin();
        // The limiter's cache outlives the test and the run (config/packages/test/rate_limiter.php): an address of its own
        $address = 'limited-' . bin2hex(random_bytes(6)) . '@example.com';

        for ($i = 0; $i < 5; $i++) {
            $browser->request('POST', '/en/join/' . $token, $this->fields(['email' => $address]));
            self::assertResponseStatusCodeSame(303);
        }

        $crawler = $browser->request('POST', '/en/join/' . $token, $this->fields(['email' => $address]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Too many tries', $crawler->filter('[data-join-error="form"]')->text());
    }

    public function testTheOrganiserSwitchesTheLinkOnAndSeesTheCard(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/settings');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-join-link]'));
        self::assertCount(0, $crawler->filter('[data-join-link-url]'));

        $browser->request('POST', '/en/online-competitions/' . self::COMPETITION . '/join-link', [
            '_token' => 'csrf-token',
            'action' => 'enable',
            'return' => '/en/online-rounds/' . self::ROUND . '/settings',
        ]);
        self::assertResponseStatusCodeSame(303);

        $crawler = $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/settings');
        self::assertStringContainsString('/join/' . $this->token(), $crawler->filter('[data-join-link-url]')->text());
        self::assertSame('0', $crawler->filter('[data-join-link-joined]')->attr('data-join-link-joined'));
    }

    public function testSomebodyWhoDoesNotManageTheEventCannotSwitchIt(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/online-competitions/' . self::COMPETITION . '/join-link', ['_token' => 'csrf-token', 'action' => 'enable']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('', $this->token());
    }

    public function testTheInvitePageFindsNothingForSomebodyElse(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/team-invite/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('not_available', $crawler->filter('[data-join-invite]')->attr('data-join-invite'));
    }

    public function testAPickedCoPuzzlerAnswersFromTheNotification(): void
    {
        $pairsRound = '018d0050-0000-0000-0000-0000000c0011';
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             VALUES (:id, :competition, 'Pairs round', 60, " . TestClock::SQL_NOW . " + INTERVAL '30 days', 'pairs-round', 'duo')",
            ['id' => $pairsRound, 'competition' => self::COMPETITION],
        );
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EnableOnlineRound(self::COMPETITION, $pairsRound, PlayerFixture::PLAYER_ADMIN));
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ", 'Old pair')", ['id' => $teamId, 'key' => sha1($teamId)]);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }

        $token = $this->enableJoin();
        $bus->dispatch(new JoinOnlineRound(self::COMPETITION, $pairsRound, $token, PlayerFixture::PLAYER_WITH_FAVORITES, null, null, [new OnlineJoinMember('Sarah', PlayerFixture::PLAYER_WITH_STRIPE)], 'Duo', null, null));
        $memberId = self::toStr($database->fetchOne(
            'SELECT entry.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round entry ON entry.id = invite.participant_round_id WHERE invite.invited_player_id = :player',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        ));

        // The bell names who picked, and leads to the answer
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Michael Johnson', $crawler->filter('[data-testid="join-invite-notification"]')->text());
        self::assertSame('/en/team-invite/' . $memberId, $crawler->filter('[data-testid="join-invite-notification-answer"]')->attr('href'));

        $crawler = $browser->request('GET', '/en/team-invite/' . $memberId);
        self::assertResponseIsSuccessful();
        self::assertSame('open', $crawler->filter('[data-join-invite]')->attr('data-join-invite'));
        self::assertStringContainsString('Michael Johnson', $crawler->filter('[data-join-invite]')->text());

        $browser->request('POST', '/en/team-invite/' . $memberId, ['_token' => 'csrf-token', 'answer' => 'accept']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $browser->followRedirect();
        self::assertSame('accepted', $crawler->filter('[data-join-invite]')->attr('data-join-invite'));
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => $memberId]));

        // The joiner's "You're in" shows the partner linked
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/join/' . $token . '?joined=' . $pairsRound);
        self::assertSame('linked', $crawler->filter('[data-joined-partner]')->attr('data-joined-partner'));
    }

    /**
     * Security review: a cookie pointing at a row linked to a player (set before the guests-only rule, or a guest's
     * row claimed later) neither shows their link nor joins as them - and it is cleared
     */
    public function testACookieOfAPlayersRowIsIgnoredAndCleared(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_FAVORITES);
        $token = $this->enableJoin();
        $browser->request('POST', '/en/join/' . $token, $this->fields([]));
        self::assertResponseStatusCodeSame(303);
        $participantToken = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT online_token FROM competition_participant WHERE competition_id = :competition AND player_id = :player AND deleted_at IS NULL',
            ['competition' => self::COMPETITION, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        self::assertIsString($participantToken);

        // The next person on the same browser, signed out, with the old cookie
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set(new Cookie(OnlineJoinCookie::NAME, $participantToken, null, '/en/join/' . $token, 'localhost', true, true));
        $crawler = $browser->request('GET', '/en/join/' . $token);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-online-joined]'));
        self::assertStringNotContainsString($participantToken, self::toStr($browser->getResponse()->getContent()));
        self::assertCount(1, $crawler->filter('input[name="name"]'));
        $cleared = $this->joinCookieOn($browser);
        self::assertNotNull($cleared);
        self::assertTrue($cleared->isCleared());
    }

    private function joinCookieOn(KernelBrowser $browser): null|\Symfony\Component\HttpFoundation\Cookie
    {
        foreach ($browser->getResponse()->headers->getCookies() as $candidate) {
            if ($candidate->getName() === OnlineJoinCookie::NAME) {
                return $candidate;
            }
        }

        return null;
    }

    private function browser(null|string $playerId = null): KernelBrowser
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        return $browser;
    }

    /**
     * The cookie without its expiry: it counts from the test's fixed clock, while the test browser drops cookies by the
     * real one - 60 days after that date (2026-12-13, 12:00 UTC) this test failed everywhere from one hour to the next
     */
    private function keepCookie(KernelBrowser $browser, null|string $value, string $token): void
    {
        self::assertNotNull($value);
        $browser->getCookieJar()->set(new Cookie(OnlineJoinCookie::NAME, $value, null, '/en/join/' . $token, 'localhost', true, true));
    }

    private function enableJoin(): string
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineJoin(self::COMPETITION));

        return $this->token();
    }

    private function token(): string
    {
        $token = self::getContainer()->get(Connection::class)->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => self::COMPETITION]);

        return is_string($token) ? $token : '';
    }

    private function joinedCount(): int
    {
        return self::toInt(self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id AND source = 'join_link'",
            ['id' => self::COMPETITION],
        ));
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function fields(array $fields): array
    {
        return $fields + ['_token' => 'csrf-token', 'action' => 'join', 'round' => self::ROUND, 'country' => 'cz', 'email' => ''];
    }

    private static function toInt(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && is_numeric($value)));

        return (int) $value;
    }

    private static function toStr(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
