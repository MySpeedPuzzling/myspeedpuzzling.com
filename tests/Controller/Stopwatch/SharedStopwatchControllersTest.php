<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveCardRevision;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One clock on several phones over its addresses: who gets an answer, what stands in it, and who saves the result
 */
final class SharedStopwatchControllersTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string BEN = PlayerFixture::PLAYER_WITH_FAVORITES;

    /** Who is asking, and the clock. A phone without the live connection asks every few seconds: one more is a bug to explain */
    private const int CLOCK_STATEMENTS = 2;
    /** As many as a Stop of one's own stopwatch (StopwatchQueryBudgetTest). For who joined also their place on the list and the blocks */
    private const array TAP_STATEMENTS = ['owner' => 14, 'who joined' => 16];

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testATapAnswersWithTheClockAndNoName(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        $now = TestClock::milliseconds();
        $person = $this->database()->fetchOne('SELECT id FROM stopwatch_person WHERE player_id = ?', [self::EVA]);
        TestingLogin::asPlayer($browser, self::EVA);
        [$start, $stop] = [Uuid::uuid7()->toString(), Uuid::uuid7()->toString()];

        $fresh = $this->clock($browser, $id);
        self::assertSame(self::CLOCK_STATEMENTS, $this->queryCount($browser));
        self::assertStringContainsString('no-store, private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(
            ['stopwatchId' => $id, 'status' => 'not_started', 'laps' => 0, 'totalMs' => 0, 'lastStartAtMs' => null, 'keepsGoing' => false, 'tapId' => null, 'tappedBy' => null, 'tappedAtMs' => null, 'tapLateMs' => null, 'savedBy' => null],
            array_diff_key($fresh, ['mark' => 1, 'serverNowMs' => 1]),
        );
        self::assertEqualsWithDelta($now, $fresh['serverNowMs'], 1_000);

        $answer = $this->tap($browser, $id, ['id' => $start, 'on' => null, 'action' => 'start', 'atMs' => $now - 60_000]);
        self::assertSame(self::TAP_STATEMENTS['who joined'], $this->queryCount($browser));
        self::assertSame([true, 'counted'], [$answer['ok'], $answer['outcome']]);
        $running = $this->clockOf($answer);
        self::assertSame(['running', 1, 0, $now - 60_000, $start, $person], [$running['status'], $running['laps'], $running['totalMs'], $running['lastStartAtMs'], $running['tapId'], $running['tappedBy']]);
        self::assertSame($fresh['mark'], $running['mark'], 'a tap needs no other page');
        self::assertSame($running, $this->clock($browser, $id), 'the other address says the same');

        // The owner's phone, which has never heard the server's clock
        TestingLogin::asPlayer($browser, self::OWNER);
        $stopped = $this->tap($browser, $id, ['id' => $stop, 'on' => $start, 'action' => 'stop', 'agoMs' => 10_200, 'shownTotalMs' => 50_050]);
        self::assertSame(self::TAP_STATEMENTS['owner'], $this->queryCount($browser));
        self::assertSame(['paused', 50_050, null, 'owner'], [$this->clockOf($stopped)['status'], $this->clockOf($stopped)['totalMs'], $this->clockOf($stopped)['lastStartAtMs'], $this->clockOf($stopped)['tappedBy']]);

        foreach (['known' => $stop, 'not_counted' => Uuid::uuid7()->toString()] as $outcome => $tapId) {
            $again = $this->tap($browser, $id, ['id' => $tapId, 'on' => $start, 'action' => 'stop', 'atMs' => $now]);
            self::assertSame([$outcome, $this->clockOf($stopped)], [$again['outcome'], $this->clockOf($again)]);
        }
    }

    /**
     * The mark says "read the page again": also for a name, the puzzle and the people
     */
    public function testTheMarkIsAnotherOneAsSoonAsThePageIs(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], ['Aunt Zoe']);
        TestingLogin::asPlayer($browser, self::EVA);
        $marks = [$this->mark($browser, $id)];
        self::assertSame($marks[0], $this->mark($browser, $id));

        self::assertSame(200, $this->answered($browser, 'POST', "/api/stopwatch/{$id}/rename", ['name' => 'Kitchen table']));
        $marks[] = $this->mark($browser, $id);
        self::assertSame(200, $this->answered($browser, 'POST', "/api/stopwatch/{$id}/puzzle", ['puzzleId' => PuzzleFixture::PUZZLE_500_02]));
        $marks[] = $this->mark($browser, $id);
        $this->database()->executeStatement('UPDATE stopwatch_person SET gone_at = added_at WHERE guest_name IS NOT NULL');
        $marks[] = $this->mark($browser, $id);

        self::assertSame($marks, array_unique($marks));
    }

    /**
     * Every address of it that somebody who joined may use. For everybody else it is not there, and nothing says why
     */
    public function testWhoGetsAnAnswer(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], [$this->code(self::BEN)]);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::EVA_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, null, 60_000));
        $allowed = ['clock' => 200, 'tap' => 200, 'tap of nonsense' => 400, 'rename' => 200, 'puzzle' => 200, 'save form' => 200, 'reset' => 404];
        $nothing = array_fill_keys(array_keys($allowed), 404);

        foreach ([self::EVA => $allowed, self::BEN => $nothing, PlayerFixture::PLAYER_PRIVATE => $nothing] as $player => $expected) {
            TestingLogin::asPlayer($browser, $player);
            self::assertSame($expected, $this->answers($browser, $id), $player);
        }

        foreach ([[self::OWNER, self::EVA], [self::EVA, self::OWNER]] as [$blocker, $blocked]) {
            $this->database()->executeStatement('INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_uuid_v7(), ?, ?, ?)', [$blocker, $blocked, '2026-01-01']);
            TestingLogin::asPlayer($browser, self::EVA);
            self::assertSame($nothing, $this->answers($browser, $id), 'a block, either way');
            $this->database()->executeStatement('DELETE FROM user_block');
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new LeaveStopwatch(Uuid::fromString($id), self::EVA_USER));
        self::assertSame($nothing, $this->answers($browser, $id), 'left');

        // Of one phone, and its owner
        $this->database()->executeStatement("UPDATE stopwatch SET kind = 'own' WHERE id = ?", [$id]);
        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertSame([...$allowed, 'tap' => 404, 'tap of nonsense' => 404, 'reset' => 200], $this->answers($browser, $id));
    }

    /**
     * The page of an own one waits for the first who joins
     */
    public function testAnOwnOneSaysOnlyThatNobodyHasJoinedYet(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, []);

        foreach ([self::OWNER => 200, self::EVA => 404] as $player => $status) {
            TestingLogin::asPlayer($browser, $player);
            self::assertSame($status, $this->answered($browser, 'GET', "/api/stopwatch/{$id}/clock"));
        }

        TestingLogin::asPlayer($browser, self::OWNER);
        $this->answered($browser, 'GET', "/api/stopwatch/{$id}/clock");
        self::assertSame(['stopwatchId' => $id, 'isShared' => false], array_diff_key($this->json($browser), ['serverNowMs' => 1]));
    }

    public function testNobodySignedInGetsNothing(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);

        foreach ([['GET', 'clock'], ['POST', 'taps']] as [$method, $address]) {
            self::assertSame(302, $this->answered($browser, $method, "/api/stopwatch/{$id}/{$address}"));
        }
    }

    public function testAfterBackToZeroWhoJoinedIsLedOn(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $person = $this->database()->fetchOne('SELECT id FROM stopwatch_person WHERE player_id = ?', [self::EVA]);
        self::assertIsString($person);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $start = Uuid::uuid7();
        $bus->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::EVA_USER, $start, null, StopwatchTapAction::Start, null, 60_000));
        $bus->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::EVA_USER, Uuid::uuid7(), $start, StopwatchTapAction::Stop, null));
        $next = Uuid::uuid7();
        $bus->dispatch(new SetStopwatchBackToZero(Uuid::fromString($id), $next, self::OWNER_USER));
        TestingLogin::asPlayer($browser, self::EVA);

        self::assertSame(404, $this->answered($browser, 'GET', "/api/stopwatch/{$id}/clock"));
        self::assertSame(200, $this->answered($browser, 'GET', "/api/stopwatch/{$id}/clock?person={$person}"));
        self::assertSame($next->toString(), $this->json($browser)['stopwatchId']);

        // Somebody else's place leads nobody anywhere
        TestingLogin::asPlayer($browser, self::BEN);
        self::assertSame(404, $this->answered($browser, 'GET', "/api/stopwatch/{$id}/clock?person={$person}"));
    }

    /**
     * @return iterable<string, array{string, string, array<string, array<int|string, string>>, string}> who saves, who else is in the form, what the form says, where the result is
     */
    public static function provideSavers(): iterable
    {
        yield 'who joined' => [self::EVA, self::OWNER, [], 'puzzle_solving_time'];
        yield 'the owner' => [self::OWNER, self::EVA, [], 'puzzle_solving_time'];
        // A solo round of an event: the others are taken out of the form
        yield 'not finished' => [self::EVA, self::OWNER, ['group_players' => [], 'puzzle_add_form' => ['unfinished' => '1', 'piecesPlaced' => '479', 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'competition' => CompetitionFixture::COMPETITION_WJPC_2024, 'finishedAt' => '12.07.2026']], 'puzzle_solving_time'];
        yield 'hidden' => [self::EVA, self::OWNER, ['hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => TestClock::now()->modify('+2 days')->format('Y-m-d\TH:i'), 'timezone' => 'Europe/Prague']], 'hidden_result'];
    }

    /**
     * @param array<string, array<int|string, string>> $beside
     */
    #[DataProvider('provideSavers')]
    public function testAnybodyInItSavesTheResultForAll(string $saver, string $other, array $beside, string $table): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_01);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, null, 3_600_000));
        TestingLogin::asPlayer($browser, $saver);
        $url = '/en/save-stopwatch/' . $id;

        $form = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([$this->code($other), 'Aunt Zoe'], $this->group($form));

        $submission = $this->submission($form, [$this->code($other), 'Aunt Zoe']);
        $timeId = $submission['time_id'];
        $submission = [...$submission, ...$beside, 'puzzle_add_form' => [...$submission['puzzle_add_form'], ...$beside['puzzle_add_form'] ?? []]];
        $browser->request('POST', $url, $submission);
        self::assertResponseRedirects();

        self::assertSame(1, $this->database()->fetchOne("SELECT COUNT(*) FROM {$table} WHERE id = ?", [$timeId]));
        $saved = ['status' => 'finished', 'saved_time_id' => $timeId, 'saved_by_id' => $saver];
        self::assertSame($saved, $this->database()->fetchAssociative('SELECT status, saved_time_id, saved_by_id FROM stopwatch WHERE id = ?', [$id]));

        if ($table === 'puzzle_solving_time') {
            self::assertSame('stopwatch', $this->database()->fetchOne('SELECT created_via FROM puzzle_solving_time WHERE id = ?', [$timeId]));
        }

        // The first answer was lost before the clock was written: sent again it is, and there is still one result
        $this->database()->executeStatement("UPDATE stopwatch SET status = 'paused', saved_time_id = NULL, saved_by_id = NULL WHERE id = ?", [$id]);
        $browser->request('POST', $url, $submission);
        self::assertResponseRedirects($table === 'puzzle_solving_time' ? '/en/time-added/' . $timeId : null);
        self::assertSame($saved, $this->database()->fetchAssociative('SELECT status, saved_time_id, saved_by_id FROM stopwatch WHERE id = ?', [$id]));
        self::assertSame(1, $this->database()->fetchOne("SELECT COUNT(*) FROM {$table} WHERE id = ?", [$timeId]));

        // The other one's form is late: one stopwatch, one result
        TestingLogin::asPlayer($browser, $other);
        $browser->request('GET', $url);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
    }

    /**
     * The result is there before the clock is finished, so whatever goes wrong with the clock must not look as if it was not: people would
     * save it again. Here the database refuses what the handler wrote
     */
    public function testAResultIsSavedWhateverBecomesOfTheClock(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], puzzleId: PuzzleFixture::PUZZLE_500_01);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, null, 3_600_000));
        TestingLogin::asPlayer($browser, self::EVA);
        $url = '/en/save-stopwatch/' . $id;
        $submission = $this->submission($browser->request('GET', $url), [$this->code(self::OWNER)]);
        $timeId = $submission['time_id'];
        // Rolled back with the test's transaction
        $this->database()->executeStatement('ALTER TABLE stopwatch ADD CONSTRAINT test_refuses_the_result CHECK (saved_time_id IS NULL) NOT VALID');
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);

        $browser->request('POST', $url, $submission);

        self::assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = ?', [$timeId]));
        self::assertSame('running', $this->database()->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$id]));
        // What the same request still writes after its answer
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM result_entry WHERE result_id = ?', [$timeId]));
        $told = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => $record->level->value >= Level::Warning->value));
        self::assertSame(['A stopwatch on several phones stays open after its result was saved'], array_column($told, 'message'));
        self::assertInstanceOf(\Throwable::class, $told[0]->context['exception'] ?? null);

        // Sent again once the database takes it: still one result, and the clock is finished
        $this->database()->executeStatement('ALTER TABLE stopwatch DROP CONSTRAINT test_refuses_the_result');
        $browser->request('POST', $url, $submission);
        self::assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = ?', [$timeId]));
        self::assertSame(['status' => 'finished', 'saved_time_id' => $timeId], $this->database()->fetchAssociative('SELECT status, saved_time_id FROM stopwatch WHERE id = ?', [$id]));
    }

    /**
     * The form as it is opened, sent with a puzzle and these people
     *
     * @param list<string> $people
     *
     * @return array{puzzle_add_form: array<string, string>, time_id: string, group_players: list<string>}
     */
    private function submission(Crawler $form, array $people): array
    {
        return [
            'puzzle_add_form' => [
                '_token' => (string) $form->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => PuzzleFixture::PUZZLE_500_01,
                'timeHours' => '1',
                'timeMinutes' => '0',
                'timeSeconds' => '13',
                'finishedAt' => TestClock::now()->format('d.m.Y'),
            ],
            'time_id' => (string) $form->filter('input[name="time_id"]')->attr('value'),
            'group_players' => $people,
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWhoIsNotNamed(): iterable
    {
        yield 'private' => [PlayerFixture::PLAYER_PRIVATE];
        yield 'blocked' => [self::BEN];
    }

    /**
     * Three people saved as a pair would be a wrong result. So as soon as somebody would be missing in the form of who joined, the owner
     * saves, and a form that stood open meanwhile is refused before anything of it is written
     */
    #[DataProvider('provideWhoIsNotNamed')]
    public function testTheOwnerSavesWhenSomebodyWouldBeMissing(string $notNamed): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], ['Aunt Zoe']);
        $bus->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, null, 60_000));
        $this->database()->executeStatement('INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_uuid_v7(), ?, ?, ?)', [self::EVA, self::BEN, '2026-01-01']);
        $url = '/en/save-stopwatch/' . $id;
        TestingLogin::asPlayer($browser, self::EVA);
        $form = $browser->request('GET', $url);
        self::assertSame([$this->code(self::OWNER), 'Aunt Zoe'], $this->group($form));

        $code = $this->code($notNamed);
        $bus->dispatch(new AddStopwatchPeople(Uuid::fromString($id), self::OWNER_USER, [$code]));

        // Opened by its address, and sent from before they were added: with the puzzle written as a new one, which would be saved first
        $browser->request('GET', $url);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
        $submission = $this->submission($form, [$this->code(self::OWNER), 'Aunt Zoe']);
        $submission['puzzle_add_form'] = [...$submission['puzzle_add_form'], 'puzzle' => 'Axolotlburg', 'puzzlePiecesCount' => '500'];
        $browser->request('POST', $url, $submission);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = ?', [$submission['time_id']]));
        self::assertSame(0, $this->database()->fetchOne("SELECT COUNT(*) FROM puzzle WHERE name = 'Axolotlburg'"));
        self::assertSame('running', $this->database()->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$id]));
        $notice = $browser->followRedirect()->filter('[data-flash="warning"]')->text();
        self::assertStringContainsString('Nothing was saved. Your time is still here.', $notice);
        self::assertStringNotContainsString('saves the result', $notice, 'the page says that, once');

        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertEqualsCanonicalizing([$this->code(self::EVA), 'Aunt Zoe', $code], $this->group($browser->request('GET', $url)));
    }

    /**
     * @return list<string>
     */
    private function group(Crawler $form): array
    {
        self::assertResponseIsSuccessful();

        return array_values(array_filter($form->filter('input[name="group_players[]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value'))));
    }

    /**
     * The owner organises the event and may time its secret puzzle. Who joined reads neither its name nor its picture, and it is not
     * in the form they save
     */
    public function testASecretPuzzleStaysSecretForWhoJoined(): void
    {
        // Without our pushes this clock has no card that could name anything
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', true);
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], puzzleId: PuzzleFixture::PUZZLE_500_02);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new TapSharedStopwatch(Uuid::fromString($id), self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, null, 60_000));
        $name = $this->database()->fetchOne("UPDATE puzzle SET name = 'Axolotlburg' WHERE id = ? RETURNING name", [PuzzleFixture::PUZZLE_500_02]);
        self::assertSame('Axolotlburg', $name);
        $revision = LiveCardRevision::ofStopwatch(1, true);
        TestingLogin::asPlayer($browser, self::EVA);
        $read = function () use ($browser, $id, $revision): string {
            $browser->request('GET', '/en/save-stopwatch/' . $id);
            self::assertResponseIsSuccessful();
            $form = (string) $browser->getResponse()->getContent();
            $browser->request('GET', "/api/stopwatch/{$id}/clock");

            return $form . $browser->getResponse()->getContent() . json_encode(self::getContainer()->get(StopwatchCards::class)->push($id, self::EVA, 'en', $revision, false));
        };
        self::assertSame(2, min(2, substr_count($read(), 'Axolotlburg')), 'Not named before it is secret - no canary.');

        $this->database()->executeStatement("UPDATE puzzle SET hide_until = '2100-01-01', approved = false, added_by_user_id = NULL WHERE id = ?", [PuzzleFixture::PUZZLE_500_02]);
        $secret = $read();
        self::assertStringNotContainsString('Axolotlburg', $secret);
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_02, $secret);
    }

    /**
     * @return array<string, int>
     */
    private function answers(KernelBrowser $browser, string $id): array
    {
        $api = '/api/stopwatch/' . $id;

        return [
            'clock' => $this->answered($browser, 'GET', $api . '/clock'),
            'tap' => $this->answered($browser, 'POST', $api . '/taps', ['id' => Uuid::uuid7()->toString(), 'on' => null, 'action' => 'stop', 'agoMs' => 0]),
            'tap of nonsense' => $this->answered($browser, 'POST', $api . '/taps', ['id' => 'x', 'action' => 'jump', 'atMs' => '1']),
            'rename' => $this->answered($browser, 'POST', $api . '/rename', ['name' => 'Kitchen table']),
            'puzzle' => $this->answered($browser, 'POST', $api . '/puzzle', ['puzzleId' => PuzzleFixture::PUZZLE_500_02]),
            'save form' => $this->answered($browser, 'GET', '/en/save-stopwatch/' . $id),
            'reset' => $this->answered($browser, 'POST', $api . '/reset'),
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function answered(KernelBrowser $browser, string $method, string $address, array $body = []): int
    {
        $browser->request($method, $address, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode((object) $body));

        return $browser->getResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function clock(KernelBrowser $browser, string $id): array
    {
        $this->startCountingQueries($browser);
        self::assertSame(200, $this->answered($browser, 'GET', "/api/stopwatch/{$id}/clock"));
        self::assertSame([], array_filter($browser->getResponse()->headers->getCookies(), static fn (Cookie $cookie): bool => str_contains(strtolower($cookie->getName()), 'mercure')), 'the page keeps its own');

        return $this->json($browser);
    }

    /**
     * @phpstan-impure
     */
    private function mark(KernelBrowser $browser, string $id): string
    {
        $mark = $this->clock($browser, $id)['mark'];
        self::assertIsString($mark);

        return $mark;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function tap(KernelBrowser $browser, string $id, array $body): array
    {
        $this->startCountingQueries($browser);
        self::assertSame(200, $this->answered($browser, 'POST', "/api/stopwatch/{$id}/taps", $body));

        return $this->json($browser);
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    private function clockOf(array $answer): array
    {
        self::assertIsArray($answer['clock']);

        /** @var array<string, mixed> */
        return $answer['clock'];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function code(string $playerId): string
    {
        $code = $this->database()->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
