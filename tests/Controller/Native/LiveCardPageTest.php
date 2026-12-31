<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\EditLockScreenSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultScenario;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What the pages hand the apps for the lock screen (docs/features/mobile-apps/lock-screen.md): the lock screen is read by
 * whoever holds the phone. The putting together of the card and the taps: LiveCardScriptTest.
 */
final class LiveCardPageTest extends WebTestCase
{
    use HiddenResultScenario;
    use ReadsRoundAutomaticReveal;

    private const string APP = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [top-bar push live-card]';
    private const string OLDER_APP = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.5.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [top-bar push]';
    private const string ELEMENT = '[data-controller~="native-live-card"]';
    private const string SECRET_NAME = 'Lighthouse Secret';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient([], ['HTTP_USER_AGENT' => self::APP]);
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    public function testOnlyAnAppWithTheCardsGetsThem(): void
    {
        // The stopwatch's own element beside the one of every page
        foreach (['/en/stopwatch?new=1' => 2, '/en/hub' => 1] as $url => $elements) {
            $this->browser->setServerParameter('HTTP_USER_AGENT', self::APP);
            self::assertCount($elements, $this->browser->request('GET', $url)->filter(self::ELEMENT), $url);

            foreach ([self::OLDER_APP, 'Mozilla/5.0 (Macintosh)'] as $userAgent) {
                $this->browser->setServerParameter('HTTP_USER_AGENT', $userAgent);
                self::assertCount(0, $this->browser->request('GET', $url)->filter(self::ELEMENT), $url . ' ' . $userAgent);
            }
        }
    }

    public function testTheStopwatchCarriesItsPuzzleAndThePlayersOwnBestTime(): void
    {
        $facts = $this->facts('/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        $own = $facts[StopwatchFixture::STOPWATCH_PAUSED];

        // The player's own 29:10; another player's 25 minutes are the puzzle's best
        self::assertSame(1750, $own['bestSeconds']);
        self::assertSame(self::text($own['shortTitle']) . ', 500 pieces', $own['title']);
        self::assertIsInt($own['stoppedAtMs']);

        // The one without a puzzle is only a stopwatch
        self::assertSame('Stopwatch', $facts[StopwatchFixture::STOPWATCH_RUNNING]['title']);
        self::assertNull($facts[StopwatchFixture::STOPWATCH_RUNNING]['bestSeconds']);
        self::assertNull($facts[StopwatchFixture::STOPWATCH_RUNNING]['stoppedAtMs']);
    }

    /** The best time is a solo time: nothing to beat for several people */
    public function testForSeveralPeopleThereIsNoBestTime(): void
    {
        $this->bus()->dispatch(new AddStopwatchPeople(Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED), PlayerFixture::PLAYER_REGULAR_USER_ID, ['Anna']));
        $facts = $this->facts('/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);

        self::assertNull($facts[StopwatchFixture::STOPWATCH_PAUSED]['bestSeconds']);
        self::assertNull($facts['']['bestSeconds'], 'the same one after "Back to 0:00", under its new id');
        self::assertSame(1750, $this->facts('/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01 . '?new=1')['']['bestSeconds']);
    }

    public function testAHiddenResultIsNoBestTimeBeforeItsMoment(): void
    {
        $url = '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_1500_02;
        $before = $this->facts($url)['']['bestSeconds'];
        $this->saveHidden(payloadOverrides: ['time' => '00:13:57']);

        self::assertSame($before, $this->facts($url)['']['bestSeconds']);
        self::assertStringNotContainsString('837', (string) $this->browser->getCrawler()->filter(self::ELEMENT)->attr('data-native-live-card-facts-value'));
    }

    public function testASecretPuzzleIsNotNamedEvenForItsOrganiser(): void
    {
        $puzzleId = $this->secretPuzzle();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($player);
        self::assertNotNull($puzzle);
        $stopwatch = new Stopwatch(Uuid::uuid7(), $player, $puzzle);
        $stopwatch->start(TestClock::now()->modify('-20 minutes'));
        $entityManager->persist($stopwatch);
        $entityManager->flush();
        $entityManager->clear();

        foreach (['/en/stopwatch/' . $stopwatch->id, '/en/stopwatch', '/en/puzzle-stopwatch/' . $puzzleId] as $url) {
            $this->browser->request('GET', $url);
            if ($this->browser->getResponse()->isRedirect()) {
                $this->browser->followRedirect();
            }
            self::assertResponseIsSuccessful($url);
            $element = $this->browser->getCrawler()->filter(self::ELEMENT);
            self::assertStringNotContainsString(self::SECRET_NAME, $element->outerHtml(), $url);
            self::assertSame('Stopwatch', self::factsOf($this->browser->getCrawler())[$stopwatch->id->toString()]['title'] ?? 'Stopwatch', $url);
        }
        // The organiser sees it on the page itself
        self::assertStringContainsString(self::SECRET_NAME, (string) $this->browser->request('GET', '/en/stopwatch/' . $stopwatch->id)->html());
    }

    public function testTheSwitchesTakeTheBestTimeOrTheWholeCardAway(): void
    {
        $url = '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;

        $this->bus()->dispatch(new EditLockScreenSettings(PlayerFixture::PLAYER_REGULAR, ['best_time' => false]));
        self::assertNull($this->facts($url)[StopwatchFixture::STOPWATCH_PAUSED]['bestSeconds']);
        self::assertSame('true', $this->browser->getCrawler()->filter(self::ELEMENT)->attr('data-native-live-card-shown-value'));

        $this->bus()->dispatch(new EditLockScreenSettings(PlayerFixture::PLAYER_REGULAR, ['stopwatch' => false]));
        $facts = $this->facts($url);
        self::assertSame([''], array_keys($facts), 'nothing about the stopwatches is handed out');
        self::assertSame('false', $this->browser->getCrawler()->filter(self::ELEMENT)->attr('data-native-live-card-shown-value'));
    }

    public function testThePageAfterASaveEndsTheCardOnce(): void
    {
        $url = '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;
        $form = $this->browser->request('GET', $url);
        $timeId = $form->filter('input[name="time_id"]')->attr('value');
        $submission = [
            '_token' => $form->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_01,
            'timeHours' => '0',
            'timeMinutes' => '',
            'timeSeconds' => '',
            'finishedAt' => TestClock::now()->modify('+2 days')->format('d.m.Y'),
        ];

        // Refused: the stopwatch still waits
        $this->browser->request('POST', $url, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('[]', $this->browser->request('GET', '/en/hub')->filter(self::ELEMENT)->attr('data-native-live-card-ended-value'));

        $submission = [...$submission, 'timeMinutes' => '41', 'timeSeconds' => '13', 'finishedAt' => TestClock::now()->format('d.m.Y')];
        $this->browser->request('POST', $url, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        self::assertResponseRedirects('/en/time-added/' . $timeId);

        $ended = fn (): null|string => $this->browser->getCrawler()->filter(self::ELEMENT)->attr('data-native-live-card-ended-value');
        $this->browser->followRedirect();
        self::assertSame('["stopwatch-' . StopwatchFixture::STOPWATCH_PAUSED . '"]', $ended());
        $this->browser->request('GET', '/en/hub');
        self::assertSame('[]', $ended());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function facts(string $url): array
    {
        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return self::factsOf($crawler);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function factsOf(Crawler $crawler): array
    {
        /** @var array<string, array<string, mixed>> $facts */
        $facts = json_decode((string) $crawler->filter(self::ELEMENT)->attr('data-native-live-card-facts-value'), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }

    private function secretPuzzle(): string
    {
        $roundPuzzleId = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: CompetitionApiFixture::ROUND_FUTURE,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: self::SECRET_NAME,
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            shownAutomaticRevealAt: self::automaticRevealOf(CompetitionApiFixture::ROUND_FUTURE),
        ));

        return self::text($this->db()->fetchOne('SELECT puzzle_id FROM competition_round_puzzle WHERE id = :id', ['id' => $roundPuzzleId->toString()]));
    }
}
