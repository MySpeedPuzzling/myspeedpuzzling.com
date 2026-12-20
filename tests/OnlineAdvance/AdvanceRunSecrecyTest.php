<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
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

        if ($roundStartedMinutesAgo !== null) {
            $this->scene->roundRan($roundStartedMinutesAgo);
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

        $this->forget($run);
        $without = $this->walk($participantId, $everything);
        self::assertSame(array_keys($with), array_keys($without));
        $different = [];

        foreach ($with as $page => $body) {
            if ($body !== $without[$page]) {
                $different[] = $page;
            }
        }

        // The comparison sees a recording where there is one: the hosts' own page
        self::assertContains('online_advance_runs.en as a host', $different);
        self::assertSame(['online_advance_runs.en as a host'], $different, $this->firstDifference($with, $without, $different));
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

            if (array_intersect($matches[1], ['competitionId', 'roundId', 'token', 'slug', 'participantId']) === [] || array_diff($matches[1], array_keys($known)) !== []) {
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
        $headers = str_starts_with($path, '/internal-api/') ? ['HTTP_AUTHORIZATION' => 'Bearer test-internal-api-token'] : [];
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
