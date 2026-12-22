<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\RevealRoundPuzzleNow;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzleLiveUpdates;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The puzzle at GO (docs/features/online-competitions/join-link.md §3.5): the participant's state
 * (`GET /api/compete/{token}/state`) and page carry the round's one puzzle only once RoundPuzzlesVisibleNow shows it to
 * the public - before that neither its name, brand, EAN, catalogue id nor its picture's file, in every hiding mode and
 * every reveal (at the stopwatch start, scheduled, manual); the state hash changes at the reveal and the heartbeat
 * names the same one; the reveal push reaches the phones' stopwatch topic without anything of the puzzle.
 *
 * The fixture's online round (one public puzzle) is made secret here: its round puzzle row's columns, and a picture
 * with a random file name on the puzzle - the canaries.
 */
final class OnlinePuzzleAtGoTest extends WebTestCase
{
    use CompeteApiRequests;
    use ReadsRoundAutomaticReveal;

    private const string TOKEN = OnlineRoundsFixture::TOKEN_CONNECTED;
    private const string NAME = 'Midnight Lighthouse Secret';
    private const string IMAGE = 'puzzles/7c1d9e2a-hidden-file-name.jpg';
    private const string BRAND = 'Trefl';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::forgetCachedAccess($this->browser);
        $this->connection()->executeStatement(
            'UPDATE puzzle SET name = :name, image = :image WHERE id = :id',
            ['name' => self::NAME, 'image' => self::IMAGE, 'id' => PuzzleFixture::PUZZLE_3000],
        );
    }

    public function testAPublicPuzzleIsInTheStateWithItsPictureAndItsHashFollowsTheShownPuzzle(): void
    {
        $round = $this->round();

        self::assertSame(['name' => self::NAME, 'brand' => self::BRAND, 'pieces' => 3000, 'imageUrl' => self::imageUrl()], $round['puzzle']);
        self::assertNull($round['puzzleReveal']);
        self::assertSame(3000, $round['piecesTotal']);
        // A puzzle shown: the hash carries what the page shows, so a swapped puzzle reaches open phones
        self::assertNotSame($this->clockHash(), $round['stateHash']);
        self::assertSame($round['stateHash'], $this->heartbeatHash());

        // The organiser swaps the round's puzzle: another hash, the heartbeat agreeing - no reload needed
        $this->connection()->executeStatement(
            'UPDATE competition_round_puzzle SET puzzle_id = :puzzle WHERE id = :id',
            ['puzzle' => PuzzleFixture::PUZZLE_4000, 'id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::forgetCachedAccess($this->browser);

        $swapped = $this->round();
        self::assertSame(4000, self::puzzleOf($swapped)['pieces'] ?? null);
        self::assertNotSame($round['stateHash'], $swapped['stateHash'], 'another shown puzzle, another hash');
        self::assertSame($swapped['stateHash'], $this->heartbeatHash());
    }

    public function testSeveralPuzzlesShowNone(): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES ('018d0050-0000-7000-8000-00000000d001', :round, :puzzle)",
            ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'puzzle' => PuzzleFixture::PUZZLE_4000],
        );

        $round = $this->round();

        self::assertNull($round['puzzle']);
        self::assertNull($round['puzzleReveal']);
        // Nothing shown, nothing held back: the round clock's own hash, as before the puzzle at GO
        self::assertSame($this->clockHash(), $round['stateHash']);
        self::assertSame($round['stateHash'], $this->heartbeatHash());

        // Both hidden entirely: still nothing - not even a piece count (that is for the round's one puzzle only)
        $this->connection()->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'manual' WHERE round_id = :round", ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::forgetCachedAccess($this->browser);
        $hidden = $this->round();
        self::assertNull($hidden['puzzle']);
        self::assertNull($hidden['puzzleReveal']);
        self::assertNull($hidden['piecesTotal']);
        self::assertSame($this->clockHash(), $hidden['stateHash']);
    }

    /**
     * "When the stopwatch starts" (hide entirely): nothing before the countdown ends - in the state, on the page, in
     * the heartbeat - then the puzzle with its picture, another hash, and the heartbeat agreeing
     */
    public function testHiddenEntirelyUntilTheStopwatchStarts(): void
    {
        $this->makeSecret(PuzzleHideMode::Entirely, RoundPuzzleReveal::Stopwatch);

        $waiting = $this->round();
        $this->assertNothingOfThePuzzle('waiting');
        self::assertNull($waiting['puzzle']);
        self::assertNull($waiting['piecesTotal']);
        self::assertSame(['held' => 'name', 'atMs' => null, 'atGo' => true, 'pieces' => 3000], $waiting['puzzleReveal'], 'its piece count - the one thing of it');
        self::assertNotSame($this->clockHash(), $waiting['stateHash'], 'held back: not the clock\'s own hash');
        self::assertSame($waiting['stateHash'], $this->heartbeatHash());

        // "Start in 1 s" with "Reveal the puzzles"
        $startMs = $this->scheduleStartWithReveal();
        $counting = $this->round();
        $this->assertNothingOfThePuzzle('scheduled - 1 s');
        self::assertSame(['held' => 'name', 'atMs' => $startMs, 'atGo' => true, 'pieces' => 3000], $counting['puzzleReveal']);
        self::assertSame($counting['stateHash'], $this->heartbeatHash());

        self::getContainer()->get(ClockInterface::class)->sleep(1);
        self::forgetCachedAccess($this->browser);

        $running = $this->round();
        self::assertSame(RoundClock::RUNNING, $running['status']);
        self::assertSame(['name' => self::NAME, 'brand' => self::BRAND, 'pieces' => 3000, 'imageUrl' => self::imageUrl()], $running['puzzle']);
        self::assertNull($running['puzzleReveal']);
        self::assertSame(3000, $running['piecesTotal']);
        self::assertNotSame($counting['stateHash'], $running['stateHash'], 'the reveal changes the hash - every phone fetches its state');
        self::assertSame($running['stateHash'], $this->heartbeatHash());
    }

    /**
     * Picture only: the name, brand and pieces before, never the picture - it comes at the start
     */
    public function testPictureOnlyUntilTheStopwatchStarts(): void
    {
        $this->makeSecret(PuzzleHideMode::ImageOnly, RoundPuzzleReveal::Stopwatch);

        $waiting = $this->round();
        self::assertSame(['name' => self::NAME, 'brand' => self::BRAND, 'pieces' => 3000, 'imageUrl' => null], $waiting['puzzle']);
        self::assertSame(['held' => 'image', 'atMs' => null, 'atGo' => true, 'pieces' => null], $waiting['puzzleReveal']);
        $this->assertNoPicture('waiting');
        self::assertNotSame($this->clockHash(), $waiting['stateHash']);
        self::assertSame($waiting['stateHash'], $this->heartbeatHash());

        $this->scheduleStartWithReveal();
        $this->assertNoPicture('scheduled - 1 s');

        self::getContainer()->get(ClockInterface::class)->sleep(1);
        self::forgetCachedAccess($this->browser);

        $running = $this->round();
        self::assertSame(self::imageUrl(), self::puzzleOf($running)['imageUrl'] ?? null);
        self::assertNull($running['puzzleReveal']);
        self::assertNotSame($waiting['stateHash'], $running['stateHash'], 'the picture out: another hash');
        self::assertSame($running['stateHash'], $this->heartbeatHash());
    }

    /**
     * The organiser's own moment: nothing before it (its moment is in the state - the page fetches then), all of it
     * after - with no write in between
     */
    public function testAScheduledRevealWithoutAnyWrite(): void
    {
        $revealAt = TestClock::now()->modify('+5 minutes');
        $this->makeSecret(PuzzleHideMode::Entirely, RoundPuzzleReveal::Scheduled, $revealAt);

        $before = $this->round();
        $this->assertNothingOfThePuzzle('before the moment');
        self::assertSame(['held' => 'name', 'atMs' => RoundClock::milliseconds($revealAt), 'atGo' => false, 'pieces' => 3000], $before['puzzleReveal']);

        self::getContainer()->get(ClockInterface::class)->sleep(300);
        self::forgetCachedAccess($this->browser);

        $after = $this->round();
        self::assertSame(self::NAME, self::puzzleOf($after)['name'] ?? null);
        self::assertNotSame($before['stateHash'], $after['stateHash']);
        self::assertSame($after['stateHash'], $this->heartbeatHash());
    }

    /**
     * The puzzle's site-wide embargo (`puzzle.hide_until`) gives nothing either - not even the piece count, which only
     * the round's own reveal gives: with the round's reveal already past, and with the round hiding it too
     */
    public function testASiteWideEmbargoGivesNoPieceCount(): void
    {
        $this->connection()->executeStatement('UPDATE puzzle SET hide_until = :until WHERE id = :id', [
            'until' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_3000,
        ]);

        $cases = [
            'the round\'s reveal past' => TestClock::now()->modify('-5 minutes'),
            'the round hiding it too' => TestClock::now()->modify('+5 minutes'),
        ];

        foreach ($cases as $case => $revealAt) {
            $this->makeSecret(PuzzleHideMode::Entirely, RoundPuzzleReveal::Scheduled, $revealAt);
            $round = $this->round();

            self::assertNull($round['puzzle'], $case);
            self::assertIsArray($round['puzzleReveal'], $case);
            self::assertNull($round['puzzleReveal']['pieces'], $case);
            $this->assertNothingOfThePuzzle($case);
        }
    }

    /**
     * A manual reveal: hidden with no moment, out after "Reveal now" - whose push reaches the phones' stopwatch topic
     * as a data-free `online.puzzle` message
     */
    public function testAManualRevealAndItsPush(): void
    {
        $this->makeSecret(PuzzleHideMode::Entirely, RoundPuzzleReveal::Manual);

        $before = $this->round();
        $this->assertNothingOfThePuzzle('manual reveal not made');
        self::assertSame(['held' => 'name', 'atMs' => null, 'atGo' => false, 'pieces' => 3000], $before['puzzleReveal']);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RevealRoundPuzzleNow(OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO));
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);
        $hub->reset();
        self::getContainer()->get(OfficialResultsLiveUpdates::class)->puzzlesRevealed(OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        $pushes = array_values(array_filter(
            $hub->getPublishedUpdates(),
            static fn (Update $update): bool => $update->getTopics() === [OfficialResultsSubscription::stopwatchTopic(OnlineRoundsFixture::ROUND_ONLINE_SOLO)],
        ));
        self::assertCount(1, $pushes);
        self::assertFalse($pushes[0]->isPrivate());
        self::assertSame(['type' => OnlineRoundPuzzleLiveUpdates::MESSAGE_TYPE, 'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO], json_decode($pushes[0]->getData(), true));

        // The push dropped the heartbeat's cached hashes - the next beat names the hash of what is visible now
        $after = $this->round();
        self::assertSame(self::NAME, self::puzzleOf($after)['name'] ?? null);
        self::assertNotSame($before['stateHash'], $after['stateHash']);
        self::assertSame($after['stateHash'], $this->heartbeatHash());
    }

    /**
     * No push for a round without online timing (nobody follows its stopwatch topic for a puzzle)
     */
    public function testNoPuzzlePushForARoundWithoutOnlineTiming(): void
    {
        $this->connection()->executeStatement('DELETE FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);
        $hub->reset();

        self::getContainer()->get(OnlineRoundPuzzleLiveUpdates::class)->puzzlesChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        self::assertSame([], $hub->getPublishedUpdates());
    }

    /**
     * A puzzle created for the round (secret everywhere): while a manual or stopwatch reveal waits its site-wide hide
     * dates stand at a far-future stand-in - never a moment in the state (the page would wait for the year 9999). And a
     * start without "Reveal the puzzles" reveals nothing: no "at GO" once it started
     */
    public function testARoundsOwnSecretPuzzleHasNoMomentUntilOneIsKnown(): void
    {
        $container = self::getContainer();
        $bus = $container->get(MessageBusInterface::class);
        $this->connection()->executeStatement('DELETE FROM competition_round_puzzle WHERE id = :id', ['id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO]);
        $roundPuzzleId = Uuid::uuid7();
        $bus->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: 'Round Own Secret Picture',
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf(OnlineRoundsFixture::ROUND_ONLINE_SOLO),
        ));
        $container->get(EntityManagerInterface::class)->clear();

        // Hidden entirely first - picture only publishes the name, which is never hidden again
        foreach ([[PuzzleHideMode::Entirely, 'name'], [PuzzleHideMode::ImageOnly, 'image']] as [$hideMode, $held]) {
            foreach ([[RoundPuzzleReveal::Manual, false], [RoundPuzzleReveal::Stopwatch, true]] as [$reveal, $atGo]) {
                $bus->dispatch(new ChangeRoundPuzzleReveal($roundPuzzleId->toString(), $hideMode, $reveal, namePublicationConfirmed: true));
                $container->get(EntityManagerInterface::class)->clear();
                self::forgetCachedAccess($this->browser);

                $hiddenUntil = $this->connection()->fetchOne('SELECT COALESCE(hide_until, hide_image_until) FROM puzzle p JOIN competition_round_puzzle crp ON crp.puzzle_id = p.id WHERE crp.id = :id', ['id' => $roundPuzzleId->toString()]);
                self::assertIsString($hiddenUntil);
                self::assertStringStartsWith('9999-12-31', $hiddenUntil, 'No canary: the puzzle keeps the far-future stand-in.');

                $round = $this->round();
                self::assertSame(['held' => $held, 'atMs' => null, 'atGo' => $atGo, 'pieces' => $held === 'name' ? 1000 : null], $round['puzzleReveal'], "{$hideMode->value} {$reveal->value}");
            }
        }

        // Started without the tick: nothing is revealed at GO - the organiser reveals it
        $this->connection()->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :id", [
            'at' => TestClock::now()->modify('-1 minute')->format('Y-m-d H:i:s'),
            'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
        ]);
        self::forgetCachedAccess($this->browser);
        $running = $this->round();
        self::assertSame(RoundClock::RUNNING, $running['status']);
        self::assertSame(['held' => 'image', 'atMs' => null, 'atGo' => false, 'pieces' => null], $running['puzzleReveal']);
    }

    private function makeSecret(PuzzleHideMode $hideMode, RoundPuzzleReveal $reveal, null|DateTimeImmutable $revealAt = null): void
    {
        $this->connection()->executeStatement(
            'UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = :hideMode, reveal_mode = :reveal, reveal_at = :revealAt WHERE id = :id',
            [
                'hideMode' => $hideMode->value,
                'reveal' => $reveal->value,
                'revealAt' => $revealAt?->format('Y-m-d H:i:s'),
                'id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO,
            ],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::forgetCachedAccess($this->browser);
    }

    /**
     * @return int the start's moment in ms
     */
    private function scheduleStartWithReveal(): int
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);
        $hash = SecretRevealPreview::stopwatchStartHash($container->get(SecretRevealPreview::class)->byStopwatchStart($round), $round);
        $startsAt = TestClock::now()->modify('+1 second');
        $container->get(MessageBusInterface::class)->dispatch(new ScheduleRoundStart(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $startsAt, PlayerFixture::PLAYER_ADMIN, revealPuzzles: true, revealListHash: $hash));
        $entityManager->clear();
        self::forgetCachedAccess($this->browser);

        return RoundClock::milliseconds($startsAt);
    }

    /**
     * Neither the state nor the page (its state inline) carries anything of the puzzle
     */
    private function assertNothingOfThePuzzle(string $when): void
    {
        // Its brand's id and any code of it too - only its piece count may be there (puzzleReveal.pieces, 2026-12-21)
        $identifiers = $this->connection()->fetchAssociative('SELECT manufacturer_id, identification_number FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_3000]);
        self::assertIsArray($identifiers);
        $secrets = [self::NAME, self::BRAND, self::IMAGE, PuzzleFixture::EAN_PUZZLE_3000, PuzzleFixture::PUZZLE_3000, OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO, 'preset:', '7c1d9e2a'];
        foreach ($identifiers as $value) {
            if (is_string($value) && $value !== '') {
                $secrets[] = $value;
            }
        }

        foreach ($this->surfaces() as $surface => $content) {
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $content, "{$when}: {$surface}");
            }
        }
    }

    private function assertNoPicture(string $when): void
    {
        foreach ($this->surfaces() as $surface => $content) {
            self::assertStringContainsString(self::NAME, $content, "No canary: {$surface} shows no name in picture-only mode.");

            foreach ([self::IMAGE, '7c1d9e2a', 'preset:'] as $secret) {
                self::assertStringNotContainsString($secret, $content, "{$when}: {$surface}");
            }
        }
    }

    /**
     * @return array<string, string> decoded, so an escaped name is found too
     */
    private function surfaces(): array
    {
        $surfaces = [];

        foreach (['state' => self::api(self::TOKEN, 'state'), 'page' => '/en/compete/' . self::TOKEN] as $surface => $url) {
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($surface);
            $content = html_entity_decode((string) $this->browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);
            $surfaces[$surface] = stripslashes($content);
        }

        return $surfaces;
    }

    /**
     * @return array<string, mixed>
     */
    private function round(): array
    {
        $this->browser->request('GET', self::api(self::TOKEN, 'state'));
        self::assertResponseIsSuccessful();
        $round = self::json($this->browser)['round'] ?? null;
        self::assertIsArray($round);

        /** @var array<string, mixed> $round */
        return $round;
    }

    private function heartbeatHash(): mixed
    {
        self::postJson($this->browser, self::api(self::TOKEN, 'heartbeat'), [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            'visible' => true,
            'camera' => ['ok' => true, 'w' => 1920, 'h' => 1080, 'fps' => 30],
            'detector' => ['ok' => false, 'fps' => null, 'mode' => 'off'],
            'clock' => ['offsetMs' => 0, 'rttMs' => 30],
            'outbox' => ['events' => 0, 'media' => 0],
        ]);
        self::assertResponseIsSuccessful();

        return self::json($this->browser)['stateHash'] ?? null;
    }

    private function clockHash(): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);

        return RoundClock::fromRound($round, TestClock::now())->stateHash();
    }

    /**
     * @param array<string, mixed> $round
     * @return array<mixed>
     */
    private static function puzzleOf(array $round): array
    {
        self::assertIsArray($round['puzzle'] ?? null);

        return $round['puzzle'];
    }

    private static function imageUrl(): string
    {
        return sprintf('%s/preset:puzzle_medium/plain/%s', self::getContainer()->getParameter('nginxProxyBaseUrl'), self::IMAGE);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
