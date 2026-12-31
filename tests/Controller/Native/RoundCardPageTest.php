<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The card of a competition round on the pages of the site (docs/features/mobile-apps/lock-screen.md "A round"): what an open page
 * hands the app, and where a tap at an online event leads. What our server sends: RoundCardsTest.
 */
final class RoundCardPageTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string APP = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [top-bar push live-card]';
    private const string OWN_ROUND = '/en/my-round/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', true);
        $this->browser = self::createClient([], ['HTTP_USER_AGENT' => self::APP]);
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAnOpenPageShowsTheCardOfTodaysRoundToItsPeopleOnly(): void
    {
        $this->roundOfToday();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $card = $this->cardOn('/en/hub');
        self::assertNotNull($card);
        self::assertSame(['round-' . CompetitionRoundFixture::ROUND_CZECH_FINAL, 7, 'round'], [$card['id'], $card['rev'], $card['kind']]);

        // The pages of an online event stay as they are
        self::assertNull($this->cardOn('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED));

        // Not a draft's, and not before the reminder or the start brought one
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = ?', [CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024]);
        self::assertNull($this->cardOn('/en/hub'));
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = ?', [CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024]);
        self::assertNotNull($this->cardOn('/en/hub'));
        $this->database->executeStatement('UPDATE round_card SET said_phase = NULL');
        self::assertNull($this->cardOn('/en/hub'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNull($this->cardOn('/en/hub'));
    }

    public function testSwitchedOffByTheOperatorsNoPageHasIt(): void
    {
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', false);
        $this->roundOfToday();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        self::assertNull($this->cardOn('/en/hub'));
    }

    public function testATapAtAnOnlineEventOpensTheOwnCompetitionPageOfWhoeverIsSignedIn(): void
    {
        $this->database->executeStatement('UPDATE competition_participant SET connected_at = ' . TestClock::SQL_NOW . ', online_link_confirmed_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', [OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $playerId = $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertIsString($playerId);

        $this->browser->request('GET', self::OWN_ROUND);
        self::assertStringNotContainsString(OnlineRoundsFixture::TOKEN_CONNECTED, (string) $this->browser->getResponse()->headers->get('Location'), 'nobody is signed in');

        TestingLogin::asPlayer($this->browser, $playerId);
        $this->browser->request('GET', self::OWN_ROUND);
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, Response::HTTP_FOUND);
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('noindex', $this->browser->getResponse()->headers->get('X-Robots-Tag'));

        // A link they never opened themselves is not theirs yet: the event's page
        $this->database->executeStatement('UPDATE competition_participant SET online_link_confirmed_at = NULL WHERE id = ?', [OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = ?', [OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        $this->browser->request('GET', self::OWN_ROUND);
        self::assertStringEndsWith('#round-' . OnlineRoundsFixture::ROUND_ONLINE_SOLO, (string) $this->browser->getResponse()->headers->get('Location'));

        // Somebody who only guessed the address learns nothing of a draft
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = ?', [OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);

        foreach ([self::OWN_ROUND, '/en/my-round/' . Uuid::uuid7()->toString(), '/en/my-round/nothing'] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
        }
    }

    /**
     * The regular player's round starts in ten minutes, and its card is out
     */
    private function roundOfToday(): void
    {
        $now = TestClock::now();
        $roundId = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $this->database->executeStatement('UPDATE competition SET date_from = :day, date_to = :day WHERE id = :id', ['day' => $now->format('Y-m-d'), 'id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024]);
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ?, day_known = true, start_time_known = true WHERE id = ?', [$now->modify('+10 minutes')->format('Y-m-d H:i:s'), $roundId]);
        $participantId = $this->database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, PlayerFixture::PLAYER_REGULAR]);

        if ($participantId === false) {
            $participantId = Uuid::uuid7()->toString();
            $this->database->insert('competition_participant', ['id' => $participantId, 'name' => 'Regular', 'competition_id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'player_id' => PlayerFixture::PLAYER_REGULAR, 'source' => 'self_joined']);
        }

        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [$participantId, $roundId]);
        $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $participantId, 'round_id' => $roundId]);
        $this->database->insert('round_card', [
            'id' => Uuid::uuid7()->toString(),
            'round_id' => $roundId,
            'revision' => 7,
            'said_phase' => 'waiting',
            'next_look_at' => $now->modify('+1 minute')->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return null|array<string, mixed>
     */
    private function cardOn(string $url): null|array
    {
        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $element = $crawler->filter('[data-controller~="native-live-card"]:not([data-native-live-card-mode-value])');
        $card = $element->count() > 0 ? $element->attr('data-native-live-card-round-value') : null;

        if ($card === null) {
            return null;
        }

        self::assertMatchesRegularExpression('/^\d{13}$/D', (string) $element->attr('data-native-live-card-server-now-value'));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($card, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
