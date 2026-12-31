<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\Player;
use Ramsey\Uuid\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\Native\NativeWidgetToken;
use SpeedPuzzling\Web\Query\GetPlayerCard;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\LiveCard\SaysRoundCards;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\PuzzleTimesOnScreen;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TrackerlessTimeSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A hidden result is nowhere before its moment (docs/features/hidden-results.md): a guest, another player and a player
 * the owner's group does not know see nothing of it on the puzzle page, the leaderboards, Records, the owner's
 * profile, Home's feed, Recent activity, the result detail (404), API v1 and the Android widget's "Puzzlers I follow" -
 * the owner sees it in "Hidden for now" and in "My attempts" on the puzzle page only. After the release it is a normal
 * result everywhere. A new surface listing results belongs here too.
 */
final class HiddenResultCanaryTest extends WebTestCase
{
    use SaysRoundCards;
    use ComparisonSeeding;
    use HiddenResultScenario;
    use TrackerlessTimeSeeding;

    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_04;
    // A marker nothing else in the fixtures shows: the time as the pages print it
    private const string MARKER = '13:57';
    // The same time as the widget's JSON carries it (seconds)
    private const string WIDGET_MARKER = '"seconds":837';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    /**
     * The organiser's results of a round say how far behind the others somebody is (list-of-times.md "Results of a round"):
     * a waiting result of the same round, faster than all of them, moves no gap and no place.
     */
    public function testAWaitingResultMovesNoGapOnTheRoundPage(): void
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE);
        $this->seedTrackerlessTime($round, self::PUZZLE, 'Corner Crew', 1200);
        $this->seedTrackerlessTime($round, self::PUZZLE, 'Night Owls', 1300);
        $id = $this->saveHidden($this->inDays(1), playerId: self::OWNER, puzzleId: self::PUZZLE, payloadOverrides: [
            'time' => '00:13:57',
            'finishedAt' => TestClock::now(),
            'competitionId' => $round->competition->id->toString(),
            'roundId' => $round->id->toString(),
        ]);

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $this->viewAs($viewer);
            $content = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringNotContainsString(self::MARKER, $content);
            self::assertStringNotContainsString($id, $content);
            $crawler = $this->browser->getCrawler();
            self::assertSame(['1', '2'], $crawler->filter('[data-round-result-rank]')->each(static fn (Crawler $rank): string => $rank->text()));
            self::assertSame(['', '', '1:40', '1:40'], $crawler->filter('tbody .times-gap')->each(static fn (Crawler $gap): string => $gap->text()));
        }
    }

    /**
     * "Which try" on the compare page numbers a player's times: while the first one waits, nothing says that the next one is
     * a 2nd try
     */
    public function testAWaitingFirstTryDoesNotShowThroughTheNumberOfTheNextOne(): void
    {
        $puzzle = $this->seedPuzzle(500, 'Quiet first try');
        $next = $this->seedTime(self::OWNER, $puzzle, 1500, TestClock::now()->modify('-1 day'));
        $until = $this->inDays(1);
        $id = $this->saveHidden($until, playerId: self::OWNER, puzzleId: $puzzle, payloadOverrides: ['time' => '00:33:57', 'firstAttempt' => true, 'finishedAt' => TestClock::now()->modify('-3 days')]);
        $url = '/en/compare?kind=solo&show=all&with=p-' . PlayerFixture::PLAYER_WITH_STRIPE . ',p-' . self::OWNER . '&times=';

        $this->viewAs(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertStringContainsString($next, $this->page($url . 'repeats'), 'The next one is there, without a number');

        foreach (['', 'first', 'second', 'third', 'repeats'] as $times) {
            self::assertStringNotContainsString($id, $this->page($url . $times), $times);
        }

        self::assertStringNotContainsString($next, $this->page($url . 'second'));

        $this->moveClockTo($until->releaseAt->modify('+1 second'));
        $this->bus()->dispatch(new ReleaseHiddenResult($id));

        $this->viewAs(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertStringContainsString($id, $this->page($url . 'first'), 'after the release');
        self::assertStringContainsString($next, $this->page($url . 'second'), 'after the release');
    }

    /**
     * The card on the lock screen (docs/features/mobile-apps/lock-screen.md) has the player's own best time for the puzzle, and
     * whoever holds the phone reads it: what the stopwatch page hands the app, and what a push says
     */
    public function testTheLockScreenHasNoBestTimeThatStillWaits(): void
    {
        $this->browser->disableReboot();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $entityManager->find(Player::class, self::OWNER);
        $puzzle = $entityManager->find(Puzzle::class, self::PUZZLE);
        self::assertNotNull($owner);
        self::assertNotNull($puzzle);
        $stopwatch = new Stopwatch(Uuid::uuid7(), $owner, $puzzle);
        $stopwatch->start(TestClock::now()->modify('-20 minutes'));
        $entityManager->persist($stopwatch);
        $entityManager->flush();
        $stopwatchId = $stopwatch->id->toString();

        $until = $this->inDays(1);
        $id = $this->saveHidden($until, playerId: self::OWNER, puzzleId: self::PUZZLE, payloadOverrides: ['time' => '00:13:57', 'finishedAt' => TestClock::now()]);

        $lockScreen = function () use ($stopwatchId): string {
            $this->viewAs(self::OWNER);
            $this->browser->request('GET', '/en/stopwatch/' . $stopwatchId, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [live-card]']);
            self::assertResponseIsSuccessful();
            $facts = (string) $this->browser->getCrawler()->filter('[data-native-live-card-mode-value="stopwatch"]')->attr('data-native-live-card-facts-value');
            self::assertStringContainsString($stopwatchId, $facts);

            return $facts . json_encode(self::getContainer()->get(StopwatchCards::class)->push($stopwatchId, self::OWNER, 'en', 2, false));
        };

        $waiting = $lockScreen();
        self::assertStringNotContainsString(':837', $waiting);
        self::assertStringNotContainsString(self::MARKER, $waiting);

        $this->moveClockTo($until->releaseAt->modify('+1 second'));
        $this->bus()->dispatch(new ReleaseHiddenResult($id));
        $released = $lockScreen();
        self::assertStringContainsString('"bestSeconds":837', $released, 'after the release: the page');
        self::assertStringContainsString(self::MARKER, $released, 'after the release: a push');
    }

    public function testNowhereWhileWaitingEverywhereAfterTheRelease(): void
    {
        $surfaces = [
            'puzzle page' => '/en/puzzle/' . self::PUZZLE,
            'owner\'s profile' => '/en/player-profile/' . self::OWNER,
            'owner\'s results' => '/en/player-results/' . self::OWNER,
            'owner\'s results, the next rows' => '/en/player-result-rows/' . self::OWNER . '?offset=0',
            'owner\'s calendar' => '/en/activity-calendar/' . self::OWNER,
            'recent activity' => '/en/recent-activity',
            'solo 500 leaderboard' => '/en/ladder/solo/500-pieces',
            // Records live on the Times boards (/en/records redirects here)
            'solo 500 leaderboard, all time' => '/en/ladder/solo/500-pieces?period=all',
        ];

        // Somebody faster: the rows a tap on the puzzle page's "Show more" brings begin after the first one
        $this->seedTime(PlayerFixture::PLAYER_WITH_STRIPE, self::PUZZLE, 600, TestClock::now()->modify('-2 days'));
        $addedRows = fn (): string => PuzzleTimesOnScreen::rowsAfterTheFirst($this->browser, self::PUZZLE);
        self::assertStringNotContainsString(self::MARKER, $addedRows(), 'Baseline: the rows a tap brings');

        // The marker is unique before anything happens - else the test proves nothing
        foreach ($surfaces as $name => $url) {
            self::assertStringNotContainsString(self::MARKER, $this->page($url), "Baseline: {$name}");
        }

        // A follower's home-screen widget (widget.md "Personal widget"): PLAYER_REGULAR follows the owner
        $this->browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET favorite_players = :favorites WHERE id = :id',
            ['favorites' => json_encode([self::OWNER]), 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        $widgetToken = $this->widgetTokenOf(PlayerFixture::PLAYER_REGULAR);
        self::assertStringNotContainsString(self::WIDGET_MARKER, $this->widget($widgetToken), 'Baseline: widget');

        // The owner's own "My puzzling" numbers: no result yet, so not counted - as on their Statistics page
        $ownerToken = $this->widgetTokenOf(self::OWNER);
        $ownStats = $this->widgetStats($ownerToken);

        // The player card's "puzzles you've both solved", for somebody who solved the puzzle
        $this->seedTime(PlayerFixture::PLAYER_REGULAR, self::PUZZLE, 1500, TestClock::now()->modify('-2 days'));
        $bothSolved = static fn (): int => self::getContainer()->get(GetPlayerCard::class)
            ->byPlayerId(self::OWNER, withActivity: false, viewerId: PlayerFixture::PLAYER_REGULAR)->bothSolvedCount;
        $bothSolvedBefore = $bothSolved();

        $until = $this->inDays(1);
        $id = $this->saveHidden($until, playerId: self::OWNER, puzzleId: self::PUZZLE, payloadOverrides: ['time' => '00:13:57', 'comment' => 'Quiet canary', 'finishedAt' => TestClock::now()]);

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE] as $viewer) {
            $this->viewAs($viewer);
            $who = $viewer ?? 'guest';

            foreach ($surfaces as $name => $url) {
                $content = $this->page($url);
                self::assertStringNotContainsString(self::MARKER, $content, "{$name} for {$who} while waiting");
                self::assertStringNotContainsString($id, $content, "{$name} for {$who} while waiting");
            }

            self::assertStringNotContainsString(self::MARKER, $addedRows(), "the puzzle page's added rows for {$who} while waiting");
            self::assertStringNotContainsString($id, $addedRows(), "the puzzle page's added rows for {$who} while waiting");

            $this->browser->request('GET', '/en/result/' . $id);
            self::assertResponseStatusCodeSame(404, "result detail for {$who} while waiting");

            if ($viewer !== null) {
                $feed = $this->page('/en/hub/feed?chip=all');
                self::assertStringNotContainsString($id, $feed, "Home feed for {$who} while waiting");
                self::assertStringNotContainsString('Quiet canary', $feed, "Home feed for {$who} while waiting");
            }
        }

        $this->viewAs(PlayerFixture::PLAYER_REGULAR);
        self::assertStringNotContainsString($id, $this->apiResultsOf(PlayerFixture::PLAYER_REGULAR), 'API v1 while waiting');
        // API v1's own list of waiting results (P2) is the owner's - and their registered co-puzzlers' - only
        self::assertStringNotContainsString($id, $this->apiHiddenResultsOf(PlayerFixture::PLAYER_REGULAR), 'API v1 hidden results of another player');
        self::assertStringContainsString($id, $this->apiHiddenResultsOf(self::OWNER), 'API v1 hidden results of the owner');
        $this->viewAs(PlayerFixture::PLAYER_REGULAR);
        self::assertStringNotContainsString(self::WIDGET_MARKER, $this->widget($widgetToken), 'widget of a follower while waiting');
        self::assertStringNotContainsString('Quiet canary', $this->widget($widgetToken), 'widget of a follower while waiting');

        // The owner: in "Hidden for now" on their own profile and in "My attempts" on the puzzle page (P4), never on
        // the leaderboard
        $this->viewAs(self::OWNER);
        $own = $this->page('/en/player-profile/' . self::OWNER);
        self::assertStringContainsString('id="hidden-results"', $own);
        self::assertStringContainsString('data-hidden-result-id="' . $id . '"', $own);
        $puzzlePage = $this->page('/en/puzzle/' . self::PUZZLE);
        $mine = $this->browser->getCrawler()->filter('[data-testid="my-hidden-attempt"][data-hidden-result-id="' . $id . '"]');
        self::assertCount(1, $mine, 'puzzle page "My attempts" for the owner');
        self::assertSame(substr_count($puzzlePage, $id), substr_count((string) $mine->outerHtml(), $id), 'The owner\'s puzzle page names the hidden result in its "My attempts" row only.');

        self::assertSame($ownStats, $this->widgetStats($ownerToken), 'the owner\'s own widget while waiting');
        self::assertSame([false, false, false], $this->isAmongTheirSolvedPuzzles(), 'the owner\'s solved puzzles, what their page fetches and the list on paper while waiting');

        self::assertSame($bothSolvedBefore, $bothSolved(), 'player card while waiting');

        // The moment comes
        $this->moveClockTo($until->releaseAt->modify('+1 second'));
        $this->bus()->dispatch(new ReleaseHiddenResult($id));

        self::assertSame($bothSolvedBefore + 1, $bothSolved(), 'player card after the release');

        $this->viewAs(null);
        self::assertStringContainsString(self::MARKER, $this->page('/en/puzzle/' . self::PUZZLE), 'puzzle page after the release');
        self::assertStringContainsString(self::MARKER, $addedRows(), 'the puzzle page\'s added rows after the release');
        self::assertStringContainsString(self::MARKER, $this->page('/en/player-profile/' . self::OWNER), 'owner\'s profile after the release');
        self::assertStringContainsString(self::MARKER, $this->page('/en/player-results/' . self::OWNER), 'owner\'s results after the release');
        self::assertStringContainsString(self::MARKER, $this->page('/en/activity-calendar/' . self::OWNER), 'owner\'s calendar after the release');
        self::assertStringContainsString(self::MARKER, $this->page('/en/result/' . $id), 'result detail after the release');

        $this->viewAs(PlayerFixture::PLAYER_REGULAR);
        self::assertStringContainsString($id, $this->apiResultsOf(PlayerFixture::PLAYER_REGULAR), 'API v1 after the release');
        self::assertStringContainsString(self::WIDGET_MARKER, $this->widget($widgetToken), 'widget of a follower after the release');
        self::assertNotSame($ownStats, $this->widgetStats($ownerToken), 'the owner\'s own widget after the release');

        $this->viewAs(self::OWNER);
        self::assertStringNotContainsString('data-hidden-result-id="' . $id . '"', $this->page('/en/player-profile/' . self::OWNER));
        self::assertSame([true, true, true], $this->isAmongTheirSolvedPuzzles(), 'the owner\'s solved puzzles after the release');
    }

    /**
     * @return list<bool>
     */
    private function isAmongTheirSolvedPuzzles(): array
    {
        $url = '/en/solved-puzzles/' . self::OWNER;

        return array_map(
            static fn (string $content): bool => str_contains($content, self::PUZZLE),
            [$this->page($url), CollectionListAnswers::everything($this->browser, $url, [self::PUZZLE]), $this->page('/en/solved-puzzles-print')],
        );
    }

    private function viewAs(null|string $playerId): void
    {
        $this->browser->getCookieJar()->clear();
        $this->browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }
    }

    private function page(string $url): string
    {
        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(200, $url);

        return (string) $this->browser->getResponse()->getContent();
    }

    private function widgetTokenOf(string $playerId): string
    {
        $container = $this->browser->getContainer();
        $userId = $container->get(Connection::class)->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($userId);
        $account = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);

        return $container->get(NativeWidgetToken::class)->issue($account);
    }

    private function widget(string $token): string
    {
        $this->browser->request('GET', '/native/widget/me_v1.json', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        $this->browser->setServerParameter('HTTP_AUTHORIZATION', '');

        return $content;
    }

    private function widgetStats(string $token): string
    {
        $payload = json_decode($this->widget($token), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['stats']);

        // The numbers only: the moment of the release is another day
        return json_encode([$payload['stats']['month'], $payload['stats']['year']], JSON_THROW_ON_ERROR);
    }

    private function apiHiddenResultsOf(string $viewer): string
    {
        $token = OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $viewer, ['results:read']);
        OAuth2TestHelper::addBearerToken($this->browser, $token);
        $this->browser->request('GET', '/api/v1/me/hidden-results');
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        $this->browser->setServerParameter('HTTP_AUTHORIZATION', '');

        return $content;
    }

    private function apiResultsOf(string $viewer): string
    {
        $token = OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $viewer, ['results:read']);
        OAuth2TestHelper::addBearerToken($this->browser, $token);
        $this->browser->request('GET', '/api/v1/players/' . self::OWNER . '/results');
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        $this->browser->setServerParameter('HTTP_AUTHORIZATION', '');

        return $content;
    }

    /**
     * The card of a round has the time the judges entered, never the one its player keeps back
     */
    public function testTheCardOfARoundHasNoTimeThatStillWaits(): void
    {
        $this->browser->disableReboot();
        $this->pairInARound(self::OWNER, PlayerFixture::PLAYER_REGULAR, 'Partner');
        $id = $this->saveHidden($this->inDays(1), playerId: self::OWNER, puzzleId: self::PUZZLE, payloadOverrides: [
            'time' => '00:13:57',
            'finishedAt' => TestClock::now(),
            'competitionId' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024,
            'roundId' => CompetitionRoundFixture::ROUND_CZECH_FINAL,
        ]);
        $said = $this->everythingTheRoundCardSaysTo(self::OWNER);

        self::assertStringNotContainsString('13:57', $said);
        self::assertStringNotContainsString(self::MARKER, $said);
        self::assertStringNotContainsString($id, $said);
    }
}
