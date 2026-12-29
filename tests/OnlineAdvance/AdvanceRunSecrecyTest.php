<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * THE rule of a solve recorded in advance (venue-parts.md §7 "The secret"): until the round is over nobody but its person
 * and the hosts on their own page learns that it exists. Not by searching for a word, but by comparing: every page and
 * answer of the event is read with the recording in the database and once more without it - at the same moment of the same
 * clock - and the two must be the same, letter by letter. The routes come from the router, so a new page of a round or an
 * event is walked without anybody adding it here.
 */
final class AdvanceRunSecrecyTest extends WebTestCase
{
    use CompeteApiRequests;
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;


    // A number for the hosts, nothing else: taken out before the comparison
    private const string HOSTS_LINE = '~<p[^>]*data-advance-held.*?</p>~s';

    private KernelBrowser $browser;
    private string $videoId = '';
    private string $apiToken = '';
    private string $personsApiToken = '';
    private AdvanceRunScene $scene;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
        $this->scene = $this->scene();
        OnlineVenueScene::build($this->database(), self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class));
        $this->scene->allow();
        $this->apiToken = PatTestHelper::createToken($this->browser, AdvanceRunScene::HOST);
        $this->personsApiToken = PatTestHelper::createToken($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    /**
     * @return iterable<string, array{string, OnlineAdvanceRunStatus, null|int}>
     */
    public static function provideRuns(): iterable
    {
        // Somebody whose phone was never there before, and somebody signed in whose phone made contact already
        yield 'accepted, the round waits' => [OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineAdvanceRunStatus::Accepted, null];
        yield 'accepted, the round runs' => [OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineAdvanceRunStatus::Accepted, 30];
        yield 'sent, the round runs' => [OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineAdvanceRunStatus::Sent, 30];
        yield 'refused, the round is over' => [OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineAdvanceRunStatus::Refused, 61];
        yield 'running, the round waits' => [OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineAdvanceRunStatus::Running, null];
    }

    #[DataProvider('provideRuns')]
    public function testNoPageAndNoAnswerOfTheEventIsAnyDifferent(string $participantId, OnlineAdvanceRunStatus $status, null|int $roundStartedMinutesAgo): void
    {
        $run = $this->make($participantId, $status);
        $this->videoId = $this->videoOf($run);

        if ($roundStartedMinutesAgo !== null) {
            $this->scene->roundRan($roundStartedMinutesAgo);
        }

        // Published without it: nothing but the filter by run keeps a refused recording's video from the results page
        if ($status === OnlineAdvanceRunStatus::Refused) {
            $this->database()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :round', ['round' => AdvanceRunScene::ROUND]);
        }

        $traces = $this->traces($run);
        // Every route once; the other moments on the pages of the round itself
        $everything = $status === OnlineAdvanceRunStatus::Accepted && $roundStartedMinutesAgo !== null;
        // A player's first page opens an announcement once - not in the comparison
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->read('/en');
        $this->read('/en/events');
        $with = $this->walk($participantId, $everything);

        foreach ($with as $page => $body) {
            foreach ($traces as $what => $trace) {
                if (str_contains($page, 'online_advance_runs') === false) {
                    self::assertStringNotContainsString($trace, $body, $page . ' prints ' . $what);
                }
            }
        }

        // Two refusals would be equal as well: these have to answer
        foreach (['event_detail.en as a guest', 'compete_api_state as a guest', 'compete_api_board as a guest', 'compete_api_people as a guest', 'online_control_room.en as a host', 'online_live.en as a host', 'event_round_clock.en as a host', 'online_stage.en as a host', 'online_review.en as a host', 'speedpuzzling_web_internalapi_roundresults__invoke as a host', 'api_rounds as a host', 'api_my_results as a host', 'api_my_statistics as a host', 'api_competition as a host'] as $page) {
            self::assertArrayHasKey($page, $with);
            self::assertStringStartsWith('200', $with[$page], $page);
        }

        // The finished video, shared by its owner: there, and nobody else may watch it
        self::assertStringStartsWith('404', $with['online_timelapse_watch.en as a guest']);
        $this->forget($run);
        $without = $this->walk($participantId, $everything);
        self::assertSame(array_keys($with), array_keys($without));
        $different = [];
        // The hosts' control room says it instead of "Offline" - that one word, and nothing else of it (the rest is compared)
        $controlRoom = ['online_control_room.en as a host', 'online_live.en as a host'];
        $mark = $status === OnlineAdvanceRunStatus::Running ? ',"ahead":"solving"' : ',"ahead":"solved"';

        foreach ($with as $page => $body) {
            self::assertSame(in_array($page, $controlRoom, true) ? 1 : 0, substr_count($body, $mark), $page);

            if (str_replace($mark, '', $body) !== $without[$page]) {
                $different[] = $page;
            }
        }

        // The comparison sees a recording where there is one: the hosts' own page
        self::assertContains('online_advance_runs.en as a host', $different);
        self::assertSame(['online_advance_runs.en as a host'], $different, $this->firstDifference($with, $without, $different));
    }

    /**
     * Who was allowed and who asked by the private address, before anybody recorded anything: the rows change no page but the
     * hosts' own - and the address itself answers a name of the event, a name of somebody allowed already and a name nobody
     * has with the same page, letter by letter
     */
    public function testWhoIsAllowedAndWhoAskedIsNowhereElse(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $database = $this->database();
        $address = $database->fetchOne('SELECT advance_token FROM online_round WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        self::assertIsString($address);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $traces = [];
        $waiting = [];

        foreach (['known' => 'Olivia Online', 'allowed' => 'Arthur Anonymous', 'unknown' => 'Somebody Unknown', 'answered' => 'Nobody Either'] as $who => $name) {
            $request = Uuid::uuid7()->toString();
            $waiting[$name] = OnlineToken::generate();
            $bus->dispatch(new AskToSolveInAdvance($request, AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $name, null, $waiting[$name]));
            $traces['the request of ' . $who] = $request;
            $traces['the waiting address of ' . $who] = $waiting[$name];

            if ($who === 'allowed') {
                $bus->dispatch(new AnswerAdvanceRequest(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $request, AdvanceRunScene::HOST, true, AdvanceRunScene::PERSON));
                // Asked for again: still the same answer as for anybody
                $waiting[$name] = OnlineToken::generate();
                $bus->dispatch(new AskToSolveInAdvance(Uuid::uuid7()->toString(), AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $name, null, $waiting[$name]));
            } elseif ($who === 'answered') {
                $bus->dispatch(new AnswerAdvanceRequest(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $request, AdvanceRunScene::HOST, false));
                unset($waiting[$name]);
            }
        }

        $permission = $database->fetchOne('SELECT id FROM online_advance_permission WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        self::assertIsString($permission);
        $traces['the permission'] = $permission;
        $this->browser->getCookieJar()->clear();
        $answers = [];

        foreach ($waiting as $name => $waitToken) {
            $answer = $this->read('/en/solve-ahead/wait/' . $waitToken);
            self::assertStringStartsWith('200', $answer, $name);
            self::assertStringContainsString($name, $answer);
            $answers[] = str_replace([$name, $waitToken], ['NAME', 'WAIT'], $answer);
        }

        self::assertCount(1, array_unique($answers), 'the waiting page tells one name from another');
        $asked = $this->read('/en/solve-ahead/' . $address);
        self::assertStringStartsWith('200', $asked);

        // The personal page of the walk is Olivia's: she asked, and nobody answered
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->read('/en');
        $this->read('/en/events');
        $with = $this->walk(AdvanceRunScene::PERSON, false);

        foreach ($with as $page => $body) {
            foreach ($traces as $what => $trace) {
                if (str_contains($page, 'online_advance_runs') === false) {
                    self::assertStringNotContainsString($trace, $body, $page . ' prints ' . $what);
                }
            }
        }

        $database->executeStatement('DELETE FROM online_advance_request WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        $database->executeStatement('DELETE FROM online_advance_permission WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $without = $this->walk(AdvanceRunScene::PERSON, false);
        self::assertSame(array_keys($with), array_keys($without));
        $different = array_values(array_filter(array_keys($with), static fn (string $page): bool => $with[$page] !== $without[$page]));
        self::assertSame(['online_advance_runs.en as a host'], $different, $this->firstDifference($with, $without, $different));
        $this->browser->getCookieJar()->clear();
        self::assertSame($asked, $this->read('/en/solve-ahead/' . $address));
    }

    /**
     * From the first picture to the host's yes: no push to any page, no line in the feed, no result, nobody told
     */
    public function testNothingIsToldWhileItHappens(): void
    {
        $before = $this->counts();
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $hub->reset();
        $run = $this->scene->accept($this->scene->sent(participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED));

        self::assertSame(OnlineAdvanceRunStatus::Accepted, $run->status);
        // Only the organisers' own bell counts (private topics) move
        $topics = array_merge(...array_map(static fn (\Symfony\Component\Mercure\Update $update): array => $update->getTopics(), $hub->getPublishedUpdates()));
        self::assertSame([], array_values(array_filter($topics, static fn (mixed $topic): bool => is_string($topic) === false || str_starts_with($topic, '/notifications-count/') === false)));
        self::assertSame($before, $this->counts());
        // Only the organisers know, from a line naming nobody
        self::assertGreaterThan(0, $this->database()->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'AdvanceRecordingSent' AND actor_player_id IS NULL"));
    }

    private function make(string $participantId, OnlineAdvanceRunStatus $status): OnlineAdvanceRun
    {
        $run = $this->scene->running($participantId);

        if ($status === OnlineAdvanceRunStatus::Running) {
            return $run;
        }

        $this->scene->done($run, participantId: $participantId);
        $this->scene->pass(15);
        $run = $this->scene->send($run, participantId: $participantId);

        return match ($status) {
            OnlineAdvanceRunStatus::Accepted => $this->scene->accept($run),
            OnlineAdvanceRunStatus::Refused => $this->scene->refuse($run),
            default => $run,
        };
    }

    /**
     * The recording made into a video, its owner sharing it - as far as a time-lapse of the live round ever comes
     */
    private function videoOf(OnlineAdvanceRun $run): string
    {
        $id = Uuid::uuid7()->toString();
        $values = ['id' => $id, 'entry' => $run->onlineEntry->id->toString(), 'run' => $run->id->toString(), 'started' => $run->startedAtMs, 'key' => 'online/advance/' . $id . '.mp4'];
        $this->database()->executeStatement(
            "INSERT INTO online_entry_media (id, online_entry_id, kind, taken_ms, store, object_key, content_type, declared_bytes, created_at, run_started_at_ms, uploaded_at_ms, verified_bytes, advance_run_id)
             VALUES (:id, :entry, 'timelapse_video', :started, 'dedicated', :key, 'video/mp4', 5, " . TestClock::SQL_NOW . ', :started, :started, 5, :run)',
            $values,
        );
        $this->database()->executeStatement('DELETE FROM online_timelapse_video WHERE advance_run_id = :run', ['run' => $values['run']]);
        unset($values['key']);
        $this->database()->executeStatement(
            "INSERT INTO online_timelapse_video (id, online_entry_id, run_started_at_ms, status, attempts, claimed_at, claim_token, finished_at, media_id, frames, duration_ms, shared_at, advance_run_id)
             VALUES (:id, :entry, :started, 'ready', 1, " . TestClock::SQL_NOW . ", '0123456789abcdef', " . TestClock::SQL_NOW . ', :id, 40, 4334, ' . TestClock::SQL_NOW . ', :run)',
            $values,
        );

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function traces(OnlineAdvanceRun $run): array
    {
        $database = $this->database();
        $traces = ['the run' => $run->id->toString(), 'the note' => AdvanceRunScene::NOTE];

        foreach (['online_entry_media' => 'advance_run_id', 'online_advance_event' => 'run_id'] as $table => $column) {
            foreach ($database->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE %s = :run', $table, $column), ['run' => $run->id->toString()]) as $index => $id) {
                self::assertIsString($id);
                $traces[$table . ' ' . $index] = $id;
            }
        }

        return $traces;
    }

    /**
     * As if it had never been recorded - the clock stands still
     */
    private function forget(OnlineAdvanceRun $run): void
    {
        $database = $this->database();
        $entryId = $run->onlineEntry->id->toString();
        $database->executeStatement('DELETE FROM online_advance_run WHERE id = :id', ['id' => $run->id->toString()]);

        if ($entryId !== OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED) {
            $database->executeStatement('DELETE FROM online_entry WHERE id = :id', ['id' => $entryId]);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * Every GET route of the event, its round and its people - as a host, and what others may open as a guest and as
     * somebody else of the round
     *
     * @return array<string, string> "route as whom" => the answer, comparable
     */
    private function walk(string $participantId, bool $everything): array
    {
        $cache = self::getContainer()->get('cache.app');
        $cache->clear();
        $otherToken = $participantId === OnlineRoundsFixture::PARTICIPANT_ANONYMOUS ? OnlineRoundsFixture::TOKEN_CONNECTED : OnlineRoundsFixture::TOKEN_ANONYMOUS;
        $values = [
            '_locale' => 'en',
            'competitionId' => AdvanceRunScene::COMPETITION,
            'roundId' => AdvanceRunScene::ROUND,
            'participantId' => $participantId,
            'token' => $otherToken,
            'roundSlug' => 'online-round',
            'playerId' => PlayerFixture::PLAYER_REGULAR,
            'videoId' => $this->videoId,
        ];
        $hosts = [];
        $public = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            if (($route->getMethods() !== [] && in_array('GET', $route->getMethods(), true) === false) || preg_match('/\.(?:cs|de|es|fr|ja)$/', $name) === 1) {
                continue;
            }

            preg_match_all('/\{!?(\w+)[^}]*\}/', $route->getPath(), $matches);
            $slugs = ['slug' => str_contains($route->getPath(), '/play/') ? OnlineVenueScene::SLUG : 'online-test-cup'];
            $known = [...$values, ...$slugs];

            if (array_intersect($matches[1], ['competitionId', 'roundId', 'token', 'slug', 'participantId', 'videoId']) === [] || array_diff($matches[1], array_keys($known)) !== []) {
                continue;
            }

            $path = (string) preg_replace_callback('/\{!?(\w+)[^}]*\}/', static fn (array $match): string => $known[$match[1]], $route->getPath());

            if (str_starts_with($path, '/api/compete/') || str_contains($path, '/compete/') || preg_match('~^/en/(?:events|play|time-lapse|online-rounds/[^/]+/watch)|^/play|stopwatch~', $path) === 1) {
                $public[$name] = $path;
            }

            if ($everything || preg_match('/^(?:online_|compete|official_results|event_detail|event_round|results_desk|live_results|participants_sheet_state|round_seating|competition_display|export_|speedpuzzling_web_internalapi)/', $name) === 1) {
                $hosts[$name] = $path;
            }
        }

        $public['home'] = '/en';
        $public['events'] = '/en/events';
        $public['profile'] = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;
        // API v1 names its parameters its own way; /me is the signed-in person of the round (PLAYER_REGULAR)
        $hosts['api_competition'] = '/api/v1/competitions/' . AdvanceRunScene::COMPETITION;
        $hosts['api_rounds'] = '/api/v1/competitions/' . AdvanceRunScene::COMPETITION . '/manage/rounds';
        $hosts['api_my_results'] = '/api/v1/me/results';
        $hosts['api_my_statistics'] = '/api/v1/me/statistics';
        self::assertGreaterThan($everything ? 100 : 40, count($hosts));
        $answers = [];

        $this->browser->getCookieJar()->clear();

        foreach ($public as $name => $path) {
            $answers[$name . ' as a guest'] = $this->read($path);
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach (['home', 'profile', 'events'] as $name) {
            $answers[$name . ' as a player'] = $this->read($public[$name]);
        }

        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);

        foreach ($hosts as $name => $path) {
            $answers[$name . ' as a host'] = $this->read($path);
        }

        return $answers;
    }

    private function read(string $path): string
    {
        $headers = match (true) {
            str_starts_with($path, '/internal-api/') => ['HTTP_AUTHORIZATION' => 'Bearer test-internal-api-token'],
            str_starts_with($path, '/api/v1/me/') => ['HTTP_AUTHORIZATION' => 'Token ' . $this->personsApiToken],
            str_starts_with($path, '/api/v1/') => ['HTTP_AUTHORIZATION' => 'Token ' . $this->apiToken],
            default => [],
        };
        // A streamed answer (a CSV) is read as it is sent
        ob_start();
        $this->browser->request('GET', $path, server: $headers);
        ob_end_clean();
        $response = $this->browser->getInternalResponse();

        // The framework's own error page (with a trace in tests) - the status is what it says
        if ($response->getStatusCode() >= 400 && str_contains($response->getContent(), '<!DOCTYPE html>') && str_contains($response->getContent(), 'trace-file-path')) {
            return (string) $response->getStatusCode();
        }

        $content = $response->getContent();

        // Only what is made anew for every answer is taken out: tokens, the rendering's moment, ids of forms not sent yet
        // (an id of the recording itself is looked for by traces())
        return $response->getStatusCode() . "\n" . preg_replace(
            [self::HOSTS_LINE, '/name="(?:msp-rendered-at|form_key)" (?:content|value)="[^"]*"/', '/name="[\w\[\]]*_token\]?" value="[^"]*"/', '/(csrf[\w-]*(?:&quot;|"|\x27)?(?:\s*[:=]\s*|&quot;:)(?:&quot;|"|\x27))[^"&\x27]+/i', '/[A-Za-z0-9]+\.[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}/', '/nonce="[^"]*"/', '/\b[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}\b/', '/\s+/'],
            ['', '', '', '$1', 'JWT', '', 'UUID7', ' '],
            str_starts_with($content, 'PK') ? self::sheetOf($content) : $content,
        );
    }

    /**
     * The cells of an XLSX - the file itself carries the moment it was written
     */
    private static function sheetOf(string $xlsx): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'advance');

        try {
            file_put_contents($file, $xlsx);
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($file));
            $cells = $zip->getFromName('xl/worksheets/sheet1.xml') . $zip->getFromName('xl/sharedStrings.xml');
            $zip->close();

            return $cells;
        } finally {
            unlink($file);
        }
    }

    /**
     * @param array<string, string> $with
     * @param array<string, string> $without
     * @param list<string> $pages
     */
    private function firstDifference(array $with, array $without, array $pages): string
    {
        $said = [];

        foreach ($pages as $page) {
            if (str_contains($page, 'online_advance_runs')) {
                continue;
            }

            $same = strspn($with[$page] ^ $without[$page], "\0");
            $said[] = $page . "\n  with:    " . substr($with[$page], max(0, $same - 120), 260) . "\n  without: " . substr($without[$page], max(0, $same - 120), 260);
        }

        return implode("\n", $said);
    }

    /**
     * @return array<string, mixed>
     */
    private function counts(): array
    {
        $counts = [];

        $counts['notification'] = $this->database()->fetchOne("SELECT COUNT(*) FROM notification WHERE type <> 'AdvanceRecordingSent'");

        foreach (['feed_event', 'puzzle_solving_time', 'online_entry_event', 'online_message'] as $table) {
            $counts[$table] = $this->database()->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        $counts['results'] = $this->database()->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE result_seconds IS NOT NULL OR result_pieces_placed IS NOT NULL');

        return $counts;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
