<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EditFeaturesOptions;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Hide applause" (docs/features/home-feed/phase-4-comments.md "The opt-out rules"), per path: no reactions row, who
 * list or counts for the player, no bell row; their own results take no new applause; what others gave before stays
 * visible to others as text without the toggle; the story Share and "faster" are untouched; switching back restores
 * everything and brings the old rows back read.
 */
final class ReactionsOptOutTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        $this->browser = self::createClient();

        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . self::TIME)->reset();
        }
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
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

        $crawler = $this->browser->request('GET', '/en/edit-profile');
        self::assertCount(0, $crawler->filter('[name$="[notifyReactions]"]'));
        self::assertCount(1, $crawler->filter('[name$="[notifyFaster]"]'), '"faster" is not applause');
        self::assertCount(1, $crawler->filter('[name$="[reactionsOptedOut]"]'));
    }

    public function testAnOptedOutOwnersResultTakesNoNewApplauseButShowsWhatWasGiven(): void
    {
        $this->seedApplause(self::TIME, PlayerFixture::PLAYER_ADMIN);
        $this->optOut(self::OWNER);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->react(self::TIME);
        self::assertResponseStatusCodeSame(404, 'the same answer as a result that takes no reactions');
        self::assertSame(1, $this->applause(self::TIME));

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        $row = $crawler->filter('.rx-' . self::TIME . '.rx-inline');
        self::assertCount(1, $row, 'what was given stays visible to others');
        self::assertCount(0, $row->filter('button.rx-clap'), 'as text, never a new tap');
        self::assertSame(0, $this->bellRows(self::OWNER));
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

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditFeaturesOptions(
            playerId: self::OWNER,
            streakOptedOut: false,
            rankingOptedOut: false,
            timePredictionsOptedOut: false,
            reactionsOptedOut: false,
        ));

        self::assertSame($badge - 1, $this->badge(self::OWNER), 'the old row is back read');
    }

    public function testAnOptedOutReceiverIsNotTold(): void
    {
        $this->optOut(self::OWNER);
        // The owner's opt-out closes the result, so the receiver check is exercised on a pair: TIME_12 = REGULAR + PRIVATE
        $this->optOut(PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->react(PuzzleSolvingTimeFixture::TIME_12);
        self::assertResponseStatusCodeSame(404, 'one opted-out member closes the pair\'s result (D-pairs)');
        self::assertSame(0, $this->bellRows(PlayerFixture::PLAYER_REGULAR));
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
