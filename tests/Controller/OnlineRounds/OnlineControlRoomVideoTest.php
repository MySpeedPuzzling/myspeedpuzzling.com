<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The control room with live video (docs/features/online-competitions/contracts/phase-1b.md stream VM): only with a
 * media server configured (REALTIMEKIT_*) and the round's video on does the page carry the console - the video value
 * (the hall's token, the day's stage - its state and its acts for "Bring to the stage" -, the CSRF token), the state
 * beside the top bar's Stage link, the push-to-talk panel and the console's texts. Without it the page is the Phase 1 page: no trace of video, the same with the server off as
 * with the round's switch off, and the parts with video are its only differences. Video costs no statement.
 */
final class OnlineControlRoomVideoTest extends WebTestCase
{
    use LiveVideoTesting;
    use QueryCountAssertions;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string PAGE = '/en/online-rounds/' . self::ROUND . '/control';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testWithoutLiveVideoTheControlRoomIsThePhaseOnePage(): void
    {
        // A media server, the round's video off
        $roundOff = $this->page(roundVideo: false);
        self::assertWithoutVideo($roundOff);

        // No media server, the round's video on
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $serverOff = $this->page(roundVideo: true);
        self::assertWithoutVideo($serverOff);

        self::assertSame(self::normalised($roundOff), self::normalised($serverOff), 'the same page either way');
    }

    public function testWithLiveVideoTheControlRoomHasTheConsole(): void
    {
        $html = $this->page(roundVideo: true);
        $crawler = new Crawler($html);
        $room = $crawler->filter('[data-controller="online-control"]');

        $video = json_decode((string) $room->attr('data-online-control-video-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($video);
        $stageDay = $video['stageDay'] ?? null;
        self::assertIsString($stageDay);
        // The round's day of the stage: its hall's scope (StageDays)
        self::assertMatchesRegularExpression('/^hall:' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . ':\d{4}-\d{2}-\d{2}$/', $stageDay);
        $stage = '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage';
        self::assertSame([
            'token' => '/en/online-rounds/' . self::ROUND . '/video-token',
            'people' => '/en/online-rounds/' . self::ROUND . '/people.json',
            'stageState' => $stage . '/state?day=' . $stageDay,
            'stageAct' => $stage . '/act',
        ], $video['urls'] ?? null);
        self::assertIsString($video['csrfToken'] ?? null);
        self::assertNotSame('', $video['csrfToken']);
        self::assertSame(25, $video['pageSize'] ?? null);

        // The day's Stage in the top bar (design/stage-and-broadcast.md §4.1), beside the control room in a new tab; its state
        // (live, how many on it) drawn by the console, empty and hidden until the stage answered. Nothing about the studio
        $link = $crawler->filter('.online-control-bar [data-online-tool="stage"]');
        self::assertCount(1, $link);
        self::assertSame($stage . '?round=' . self::ROUND, $link->attr('href'));
        self::assertSame('_blank', $link->attr('target'));
        self::assertSame('stageLink', $link->attr('data-online-console'));
        self::assertSame('Stage', trim($link->text()));
        $state = $link->filter('[data-online-console="stageState"]');
        self::assertCount(1, $state);
        self::assertNotNull($state->attr('hidden'));
        self::assertCount(1, $state->filter('.bi-mic-mute-fill + [data-online-console="stageWords"]'));
        // Who may not hear: first the pages that wait for a tap (the number counts these), then who turned the sound off
        self::assertSame(['hearingWaiting', 'hearingSilenced'], $crawler->filter('[data-online-console="hearing"] p')->extract(['data-online-console']));
        self::assertCount(0, $crawler->filter('[data-online-tool="studio"]'));
        self::assertStringNotContainsString('/studio', $html);

        // The host talks on the Stage alone: here the sign that says what they are now - nothing claimed before the first
        // answer - and the one way on, which says that everybody hears them and that it leads on
        foreach (['connection', 'retry', 'liveWord', 'liveLine', 'liveOpen', 'liveElsewhere', 'hearing', 'othersTalking'] as $part) {
            self::assertCount(1, $crawler->filter(sprintf('[data-online-console="%s"]', $part)), $part);
        }

        self::assertSame('unknown', $crawler->filter('[data-online-console="live"]')->attr('data-sign'));
        self::assertSame('', trim($crawler->filter('[data-online-console="liveWord"]')->text()));
        self::assertSame('Go live', trim($crawler->filter('[data-online-console="liveOpen"]')->text()));
        self::assertSame($stage . '?round=' . self::ROUND, $crawler->filter('[data-online-console="liveOpen"]')->attr('href'));
        self::assertSame('Opens the Stage in a new tab. Go live there and everybody hears you.', trim($crawler->filter('[data-online-console="liveHelp"]')->text()));
        self::assertTrue($video['tabs'] ?? null);
        self::assertStringNotContainsString('Hold to talk', $html);

        // The round's puzzle as its puzzlers see it (join-link.md "As built: the puzzle card on the hosts' pages"): the
        // public read, empty and hidden until painted - nothing of the puzzle in the markup
        $puzzle = $crawler->filter('[data-online-console-panel] .online-host-puzzle[data-host-puzzle]');
        self::assertCount(1, $puzzle);
        self::assertSame('/en/online-rounds/' . self::ROUND . '/watch/puzzle', $puzzle->attr('data-host-puzzle-url'));
        self::assertNotSame('', (string) $puzzle->attr('data-host-puzzle-zone'));
        // The round has its one puzzle: a card, its room kept from the first paint (nothing under it jumps at the first read)
        self::assertStringContainsString('online-host-puzzle--reserved', (string) $puzzle->attr('class'));
        $words = json_decode((string) $puzzle->attr('data-host-puzzle-texts'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($words);
        self::assertSame('Secret puzzle', $words['puzzle_secret'] ?? null);
        $card = $puzzle->filter('.compete-puzzle--card[data-puzzle-card="card"]');
        self::assertCount(1, $card);
        self::assertNotNull($card->attr('hidden'));
        self::assertSame('', trim($card->text()));

        $texts = json_decode((string) $room->attr('data-online-control-texts-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertSame('Bring to the stage', $texts['video_stage_bring'] ?? null);
        self::assertSame('Asked to the stage - %time% left to answer', $texts['video_stage_asked'] ?? null);
        self::assertSame('Live', $texts['video_stage_link_live'] ?? null);
        self::assertSame([], array_filter(array_keys($texts), static fn (string $key): bool => str_starts_with($key, 'video_studio')));
        self::assertSame('No video from this phone', $texts['video_tile_no_camera'] ?? null);
    }

    /**
     * Without the video parts the page with video is the page without it - nothing else moves
     */
    public function testTheVideoPartsAreTheOnlyDifference(): void
    {
        $without = $this->page(roundVideo: false);
        self::ensureKernelShutdown();
        $with = $this->page(roundVideo: true);

        $stripped = (string) preg_replace([
            '/ data-online-control-video-value="[^"]*"/',
            // The top bar's Stage link: its state beside it
            '/ data-online-console="stageLink"/',
            '/<span class="online-control-stage-state"[^>]*><i [^>]*><\/i><span [^>]*><\/span><\/span>/',
            '/<section class="mng-card online-console".*?<\/section>/s',
        ], '', $with);

        self::assertSame(self::normalised($without, collapse: true), self::normalised($stripped, collapse: true));

        // The texts: Phase 1's, then the console's
        $textsWithout = self::texts($without);
        $textsWith = self::texts($with);
        self::assertSame($textsWithout, array_slice($textsWith, 0, count($textsWithout), true));
        self::assertSame([], array_filter(array_keys(array_slice($textsWith, count($textsWithout), null, true)), static fn (string $key): bool => !str_starts_with($key, 'video_')));
    }

    public function testTheVideoCostsNoStatement(): void
    {
        $browser = $this->signedIn();
        $without = $this->statementsOf($browser);

        self::turnRoundVideoOn($this->connection($browser));
        $with = $this->statementsOf($browser);

        self::assertStringContainsString('data-online-control-video-value', (string) $browser->getResponse()->getContent());
        self::assertSame($without, $with, implode("\n", $this->executedSql($browser)));
    }

    private function page(bool $roundVideo): string
    {
        $browser = $this->signedIn();

        if ($roundVideo) {
            self::turnRoundVideoOn($this->connection($browser));
        }

        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return (string) $browser->getResponse()->getContent();
    }

    private function statementsOf(KernelBrowser $browser): int
    {
        // Warm-up: whatever the page caches, the counted request finds it cached - but the board, kept for 2 real seconds
        // only (OnlineBoard::TTL_SECONDS): on a slow machine one view found it and the other did not. Read anew by both
        $browser->request('GET', self::PAGE);
        self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        $this->startCountingQueries($browser);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }

    private static function assertWithoutVideo(string $html): void
    {
        foreach (['data-online-control-video-value', 'data-online-console', 'data-online-tool="studio"', '/studio', 'video_studio', 'online-console', 'data-host-puzzle', 'compete-puzzle'] as $trace) {
            self::assertStringNotContainsString($trace, $html, $trace);
        }

        self::assertSame([], array_filter(array_keys(self::texts($html)), static fn (string $key): bool => str_starts_with($key, 'video_')));
    }

    /**
     * @return array<string, mixed>
     */
    private static function texts(string $html): array
    {
        $texts = json_decode((string) (new Crawler($html))->filter('[data-controller="online-control"]')->attr('data-online-control-texts-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);

        /** @var array<string, mixed> $texts */
        return $texts;
    }

    /**
     * The page without what differs per request: the state (times, the Mercure token), the CSRF tokens, the suggested
     * start, the texts (compared on their own)
     */
    private static function normalised(string $html, bool $collapse = false): string
    {
        $html = (string) preg_replace('/<script type="application\/json" data-online-control-target="initialState">.*?<\/script>/s', '<STATE/>', $html);
        $html = (string) preg_replace('/(data-online-control-texts-value|data-online-control-csrf-token-value|(?<=\s)value|(?<=\s)min|(?<=\s)content|(?<=\s)nonce)="[^"]*"/', '$1="X"', $html);

        return $collapse ? (string) preg_replace('/\s+/', ' ', $html) : $html;
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
