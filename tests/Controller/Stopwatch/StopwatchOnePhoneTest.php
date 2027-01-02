<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * One phone on the table is how most people use the stopwatch, and the same clock on several phones must not change a byte of it
 * (docs/features/stopwatch.md "One phone stays as it is"). A whole afternoon on the real page with the real scripts: what the phone sends
 * goes to the real server, each request at its moment. Everything it sent, kept, told the lock screen and showed, what the server
 * answered and stored, and the saved result are compared with a recording.
 *
 * tests/stopwatch-one-phone.json was recorded before the first line of the same clock was written. A difference is a question about the
 * code. Never record it again to make this test pass.
 */
final class StopwatchOnePhoneTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string RECORDING = __DIR__ . '/../../stopwatch-one-phone.json';
    private const string PREPARED = '018d00f0-0000-7000-8000-000000000001';

    private const string START = '[data-stopwatch-target="startBtn"]';
    private const string STOP = '[data-stopwatch-target="pauseBtn"]';
    private const string CONTINUE = '[data-stopwatch-target="resumeBtn"]';

    /**
     * The first hours, half of them without a signal, one with the phone in the pocket
     */
    private const array FIRST_PAGE = [
        ['wait', null, 2_000],
        ['tap', self::START, 65_432],
        ['tap', self::STOP, 5_000],
        ['signal', false, 1_000],
        ['tap', self::CONTINUE, 30_007],
        ['tap', self::STOP, 10_000],
        ['tap', self::CONTINUE, 4_321],
        ['signal', true, 20_005],
        ['tap', '[data-action~="stopwatch#editName"]', 1_500],
        ['name', 'Saturday', 1_000],
        ['look', false, 3_600_000],
        ['look', true, 750],
        ['tap', self::STOP, 2_000],
    ];

    private const array PAGE_AGAIN = [
        ['wait', null, 3_000],
        ['tap', self::CONTINUE, 12_345],
        ['tap', self::STOP, 1_000],
    ];

    private const array BACK_TO_ZERO = [
        ['tap', '[data-action~="stopwatch#backToZero"]', 500],
        ['tap', self::START, 1_250],
        ['look', false, 2_400_000],
        ['look', true, 60_000],
        ['tap', self::STOP, 1_000],
    ];

    /**
     * From the list on another stopwatch's page. Continue leads to its own page, so Stop is another look at the list
     */
    private const array CONTINUE_IN_LIST = [
        ['wait', null, 1_000],
        ['tap', '[data-stopwatch-shelf-continue]', 7_000],
    ];

    private const array STOP_IN_LIST = [
        ['wait', null, 1_000],
        ['tap', '[data-stopwatch-shelf-stop]', 1_000],
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * @param null|list<string> $people
     * @param list<list<array{string, null|bool|string, int}>> $visits
     */
    #[DataProvider('provideAfternoons')]
    public function testNothingChanges(string $recorded, string $sameClock, null|array $people, array $visits): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', $sameClock);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $address = '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01;

        if ($people !== null) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrepareStopwatch(Uuid::fromString(self::PREPARED), PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, PuzzleFixture::PUZZLE_500_01, $people));
            $address = '/en/stopwatch/' . self::PREPARED;
        }

        $now = TestClock::milliseconds();
        $storage = [];
        $afternoon = [];
        $asked = 0;

        foreach ($visits as $steps) {
            $this->clockAt($now);
            $isInList = in_array($steps, [self::CONTINUE_IN_LIST, self::STOP_IN_LIST], true);
            $opened = $isInList ? '/en/stopwatch?new=1' : $address;
            $page = $browser->request('GET', $opened);
            self::assertResponseIsSuccessful();

            $visit = $this->onThePhone($page, $opened, $now + 300, $storage, $steps);
            $now = $visit['phoneMs'];
            $storage = $visit['storage'];
            $address = $isInList ? $address : $visit['address'];
            // "Has anybody joined?", only where somebody could. It is no part of the recording
            $asked += $visit['asked'];
            unset($visit['asked']);
            $answers = [];

            foreach ($visit['requests'] as $request) {
                $this->clockAt($request['at'] + 40);
                $browser->request($request['method'], $request['url'], server: ['CONTENT_TYPE' => $request['headers']['Content-Type']], content: $request['body']);
                self::assertResponseIsSuccessful($request['method'] . ' ' . $request['url']);
                $answers[] = [$browser->getResponse()->getStatusCode(), $browser->getResponse()->getContent()];
            }

            $afternoon[] = [...$visit, 'answers' => $answers, 'stored' => $this->stored()];
        }

        $this->clockAt($now);
        $afternoon[] = $this->saved($browser, $address);
        self::assertSame($sameClock === 'everybody' && $people !== null, $asked > 0);

        /** @var array<string, mixed> $recording */
        $recording = json_decode((string) file_get_contents(self::RECORDING), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->readable($recording[$recorded] ?? null), $this->readable($afternoon));
    }

    /**
     * @return iterable<string, array{string, string, null|list<string>, list<list<array{string, null|bool|string, int}>>}>
     */
    public static function provideAfternoons(): iterable
    {
        yield 'alone' => ['alone', 'everybody', null, [self::FIRST_PAGE, self::PAGE_AGAIN]];
        yield 'with people, switched on and nobody joins' => ['with people', 'everybody', ['#PLAYER4', 'Anna'], [self::FIRST_PAGE, [...self::PAGE_AGAIN, ...self::BACK_TO_ZERO], self::CONTINUE_IN_LIST, self::STOP_IN_LIST]];
        yield 'with people, switched off' => ['with people', 'nobody', ['#PLAYER4', 'Anna'], [self::FIRST_PAGE, [...self::PAGE_AGAIN, ...self::BACK_TO_ZERO], self::CONTINUE_IN_LIST, self::STOP_IN_LIST]];
    }

    /**
     * @param array<string, string> $storage
     * @param list<array{string, null|bool|string, int}> $steps
     *
     * @return array{phoneMs: int, asked: int, requests: list<array{at: int, method: string, url: string, headers: array<string, string>, body: string}>, storage: array<string, string>, address: string}
     */
    private function onThePhone(Crawler $page, string $address, int $now, array $storage, array $steps): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/../../stopwatch-one-phone-harness.mjs'], input: json_encode([
            'page' => $page->filter('.stopwatch-page')->outerHtml(),
            'address' => $address,
            'phoneMs' => $now,
            'storage' => (object) $storage,
            'steps' => $steps,
        ], JSON_THROW_ON_ERROR), timeout: 60);
        $process->mustRun();

        /** @var array{phoneMs: int, asked: int, requests: list<array{at: int, method: string, url: string, headers: array<string, string>, body: string}>, storage: array<string, string>, address: string} $visit */
        $visit = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $visit;
    }

    private function clockAt(int $milliseconds): void
    {
        $clock = $this->clock();
        self::assertInstanceOf(MockClock::class, $clock);
        $moment = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%03d', intdiv($milliseconds, 1000), $milliseconds % 1000));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);
        $clock->modify($moment->format('Y-m-d H:i:s.u'));
    }

    private function clock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }

    /**
     * Every column, a new one too
     *
     * @return list<array<string, mixed>>
     */
    private function stored(): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT * FROM stopwatch WHERE player_id = ? ORDER BY id', [PlayerFixture::PLAYER_WITH_FAVORITES]);

        // A column that came later is empty: it is left out here, so that the recording stays what it was
        return array_map(static fn (array $row): array => array_filter($row, static fn (mixed $value): bool => $value !== null), $rows);
    }

    /**
     * "Add time", as the page's own button leads there
     *
     * @return array<string, mixed>
     */
    private function saved(KernelBrowser $browser, string $address): array
    {
        $href = (string) $browser->request('GET', $address)->filter('[data-stopwatch-target="finishLink"]')->attr('href');
        $form = $browser->request('GET', $href);
        self::assertResponseIsSuccessful();
        $value = static fn (string $field): string => (string) $form->filter('input[name="puzzle_add_form[' . $field . ']"]')->attr('value');
        $people = $form->filter('input[name="group_players[]"]')->extract(['value']);
        $timeId = (string) $form->filter('input[name="time_id"]')->attr('value');

        $browser->request('POST', $href, [
            'puzzle_add_form' => [
                '_token' => $value('_token'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => PuzzleFixture::PUZZLE_500_01,
                'timeHours' => $value('timeHours'),
                'timeMinutes' => $value('timeMinutes'),
                'timeSeconds' => $value('timeSeconds'),
                'finishedAt' => '14.10.2026',
                'collection' => '__system_collection__',
            ],
            'group_players' => $people,
            'time_id' => $timeId,
            'new_puzzle_id' => (string) $form->filter('input[name="new_puzzle_id"]')->attr('value'),
        ]);
        self::assertResponseRedirects('/en/time-added/' . $timeId);

        $result = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT seconds_to_solve, player_id, puzzle_id, created_via, team FROM puzzle_solving_time WHERE id = ?', [$timeId]);
        self::assertIsArray($result);

        return ['address' => $href, 'people' => $people, 'result' => $result, 'stored' => $this->stored()];
    }

    private function readable(mixed $afternoon): string
    {
        return json_encode($afternoon, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
