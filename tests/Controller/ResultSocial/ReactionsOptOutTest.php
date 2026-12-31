<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EditFeaturesOptions;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\PushPhoneSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Hide applause" (docs/features/home-feed/phase-4-comments.md "The opt-out rules"), per path: no reactions row, who
 * list or counts for the player, no bell row. It never closes their results (Jan 2026-12-10, D-optout-reach): others
 * applaud there as on any result, also on a pair with one opted-out member, whose other members are told as usual; the
 * story Share and "faster" are untouched; switching back shows everything and brings the old rows back read.
 */
final class ReactionsOptOutTest extends WebTestCase
{
    use HomeFeedSeeding;
    use PushPhoneSeeding;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();

        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . self::TIME)->reset();
        }
    }

    public function testAnOptedOutViewerSeesNoApplauseAnywhereAndCannotApplaud(): void
    {
        $this->optOut(PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.rx-' . self::TIME));

        $this->react(self::TIME);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->applause(self::TIME));

        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertResponseStatusCodeSame(404);

        $this->browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertSame('{"counts":{}}', (string) $this->browser->getResponse()->getContent());

        // Neither the switch nor the word: the topic's line speaks of what is left in it
        $crawler = $this->browser->request('GET', '/en/notification-settings');
        self::assertStringNotContainsString('Reactions', $crawler->filter('[data-testid="notification-topics"]')->text());
        $crawler = $this->browser->request('GET', '/en/notification-settings/puzzling');
        self::assertCount(0, $crawler->filter('[name$="[notifyReactions]"]'));
        $crawler = $this->browser->request('GET', '/en/notification-settings/puzzlers');
        self::assertCount(1, $crawler->filter('[name$="[notifyFaster]"]'), '"faster" is not applause');

        $crawler = $this->browser->request('GET', '/en/settings/features');
        self::assertCount(1, $crawler->filter('[name="feature_switches_form[reactions]"]:not([checked])'));
    }

    public function testAnOptedOutOwnersResultStillTakesApplauseFromOthers(): void
    {
        $this->seedApplause(self::TIME, PlayerFixture::PLAYER_ADMIN);
        $this->optOut(self::OWNER);

        // Others see the toggle and applaud as on any result
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertCount(1, $crawler->filter('.rx-' . self::TIME . '.rx-inline button.rx-clap'));

        $this->react(self::TIME);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->applause(self::TIME));
        self::assertStringContainsString('rx-clap', (string) $this->browser->getResponse()->getContent(), 'the toggle stays in the answer');

        // The owner sees none of it and is told nothing
        self::assertSame(0, $this->bellRows(self::OWNER), 'no bell row, so no push either');
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.rx-' . self::TIME));

        // Switched back on: the count shows again, with the applause given meanwhile
        $this->switchBackOn(self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        $row = $crawler->filter('.rx-' . self::TIME . '.rx-inline');
        self::assertCount(1, $row);
        self::assertStringContainsString('2', $row->text(''));
    }

    public function testAPairWithOneOptedOutMemberTakesApplauseAndTellsTheOtherMember(): void
    {
        // TIME_12: a pair of PLAYER_REGULAR and PLAYER_PRIVATE
        self::getContainer()->get('limiter.reaction_notify_per_reactor')->create(strtolower(PlayerFixture::PLAYER_ADMIN) . '|' . PuzzleSolvingTimeFixture::TIME_12)->reset();
        $this->optOut(PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->react(PuzzleSolvingTimeFixture::TIME_12);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->applause(PuzzleSolvingTimeFixture::TIME_12));
        self::assertSame(1, $this->bellRows(PlayerFixture::PLAYER_REGULAR), 'the member who did not opt out is told');
        self::assertSame(0, $this->bellRows(PlayerFixture::PLAYER_PRIVATE), 'the opted-out member is not');
    }

    public function testRowsDisappearWhileOptedOutAndComeBackRead(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->react(self::TIME);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->bellRows(self::OWNER));
        $badge = $this->badge(self::OWNER);

        $this->optOut(self::OWNER);
        self::assertSame($badge - 1, $this->badge(self::OWNER));

        $this->switchBackOn(self::OWNER);

        self::assertSame($badge - 1, $this->badge(self::OWNER), 'the old row is back read');
    }

    public function testTheFeedPostHasNoApplauseWhileOptedOutButKeepsItsFooter(): void
    {
        $time = $this->feedTime();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.rx-' . $time)->count(), 'No applause before the opt-out - no test.');

        $this->optOut(PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.rx-row'));
        self::assertGreaterThan(0, $crawler->filter('.post-footer')->count(), 'Share and the stamp stay - they are not applause.');
    }

    public function testThePushPageHidesTheReactionsCategoryAndKeepsItsValue(): void
    {
        $this->browser->setServerParameter('HTTP_USER_AGENT', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu push]');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::seedPhone(PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/notification-settings/puzzling');
        self::assertCount(1, $crawler->filter('#push-category-reactions'), 'Not listed while shown - no test.');

        $this->storePush(PlayerFixture::PLAYER_REGULAR, '{"reactions": false}');
        $this->optOut(PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', '/en/notification-settings/puzzling');
        self::assertCount(0, $crawler->filter('#push-category-reactions'));
        self::assertCount(1, $crawler->filter('#push-category-stopwatch_running'), 'The others stay.');
        $this->browser->submit($crawler->filter('form[name="notification_topic"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertFalse($this->storedPush(PlayerFixture::PLAYER_REGULAR)['reactions']);
    }

    /**
     * A finish in the viewer's feed (the fixture finishes of these players, logged now)
     */
    private function feedTime(): string
    {
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES]);
        $time = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT solving_time_id::text FROM feed_event WHERE kind = 'finish' AND actor_id = :actor ORDER BY occurred_at DESC LIMIT 1",
            ['actor' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        self::assertIsString($time, 'No finish in the feed - no test.');

        return $time;
    }

    private function storePush(string $playerId, string $json): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO push_settings (player_id, categories) VALUES (:id, CAST(:categories AS jsonb)) ON CONFLICT (player_id) DO UPDATE SET categories = EXCLUDED.categories',
            ['id' => $playerId, 'categories' => $json],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function storedPush(string $playerId): array
    {
        $categories = self::getContainer()->get(Connection::class)->fetchOne('SELECT categories FROM push_settings WHERE player_id = :id', ['id' => $playerId]);
        self::assertIsString($categories);
        $saved = json_decode($categories, true);
        self::assertIsArray($saved);

        /** @var array<string, mixed> $saved */
        return $saved;
    }

    private function switchBackOn(string $playerId): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditFeaturesOptions(
            playerId: $playerId,
            streakOptedOut: false,
            rankingOptedOut: false,
            timePredictionsOptedOut: false,
            reactionsOptedOut: false,
        ));
    }

    private function optOut(string $playerId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET reactions_opted_out = true WHERE id = :id', ['id' => $playerId]);
    }

    private function react(string $timeId): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
    }

    private function seedApplause(string $timeId, string $playerId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $timeId, 'player' => $playerId],
        );
    }

    private function applause(string $timeId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM result_reaction WHERE solving_time_id = :time AND kind = 'applause'", ['time' => $timeId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    private function bellRows(string $playerId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :player AND type = 'ResultReactions'", ['player' => $playerId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    private function badge(string $playerId): int
    {
        return self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($playerId);
    }
}
