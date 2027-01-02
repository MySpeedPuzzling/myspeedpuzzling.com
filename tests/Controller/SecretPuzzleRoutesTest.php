<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Value\DuplicateDetectedBy;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use SpeedPuzzling\Web\Services\DuplicateResults\DailyDuplicateDetection;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderPartsTest;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Entity\UnlistedPuzzle;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\AddPuzzleToWishList;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\AnalyticsStudio\AnalyticsStudioSignals;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use Symfony\Component\Mercure\Update;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Every page and every write of one puzzle: a secret competition puzzle does not exist for a guest, another player
 * or a community moderator - only for the event's maintainers and admins.
 */
final class SecretPuzzleRoutesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use ReadsRoundAutomaticReveal;

    private const string SECRET_NAME = 'Secret Puzzle Alpha';
    private const string SECRET_EAN = '4005556175512';

    /**
     * @return iterable<string, array{string, bool}> path (with {id}), whether its organisers reach it
     */
    public static function guardedRoutes(): iterable
    {
        yield 'puzzle page' => ['/en/puzzle/{id}', true];
        yield 'the further rows of its times' => ['/en/puzzle/{id}/times-rows/{category}', true];
        yield 'the puzzle\'s card' => ['/en/puzzle-card/{id}', true];
        yield 'marketplace puzzle page' => ['/en/marketplace/puzzle/{id}', true];
        yield 'suggest a change' => ['/en/puzzle/{id}/suggest-change', true];
        yield 'same box' => ['/en/puzzle/{id}/same-box', true];
        yield 'the same puzzle twice' => ['/en/puzzle/{id}/same-puzzle', true];
        yield 'pending proposals' => ['/en/puzzle/{id}/pending-proposals', true];
        yield 'QR code' => ['/en/puzzle/{id}/qr-code', true];
        yield 'photos from players' => ['/en/puzzle/{id}/photos', true];
        yield 'suggest a name' => ['/en/puzzle/{id}/suggest-name', false];
        yield 'add to a collection' => ['/en/collections/{id}/add', true];
        yield 'add to the wishlist' => ['/en/wishlist/{id}/add', true];
        yield 'sell or swap' => ['/en/sell-swap/{id}/add', true];
        yield 'lend' => ['/en/lend/{id}', true];
        yield 'borrow' => ['/en/borrow/{id}', true];
        yield 'stopwatch' => ['/en/puzzle-stopwatch/{id}', true];
        yield 'start a stopwatch' => ['/en/start-stopwatch/{id}', true];
        yield 'add a time' => ['/en/puzzle-add/{id}', true];
        yield 'one of its bags' => ['/en/bag-question/{id}', true];
        yield 'move in the collections' => ['/en/collections/{id}/move', true];
        // Pair/team estimates (docs/features/pair-team-predictions/README.md) - the chooser and "Estimates for" are for
        // members only, so a free organiser gets 404 there anyway
        yield 'estimate card frame' => ['/en/puzzle/{id}/estimate-card', true];
        yield 'line-up chooser' => ['/en/puzzle/{id}/line-ups', false];
        yield 'estimates for a puzzle' => ['/en/estimates-for?puzzle={id}', false];
        yield 'all pairs and teams, from a puzzle' => ['/en/estimates-for?puzzle={id}&all=1', false];
        yield 'choose people, from a puzzle' => ['/en/estimates-for?puzzle={id}&people=1', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('guardedRoutes')]
    public function testSecretPuzzleExistsOnlyForItsOrganisers(string $path, bool $organisersReachIt): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        $url = str_replace(['{id}', '{category}'], [$puzzleId, 'solo'], $path);

        // A guest: nothing (404, or the sign-in page - never the puzzle)
        $browser->request('GET', $url);
        self::assertNotSame(200, $browser->getResponse()->getStatusCode(), 'guest');
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());

        foreach ([PlayerFixture::PLAYER_PRIVATE => 'another player', PlayerFixture::PLAYER_WITH_STRIPE => 'a moderator'] as $playerId => $who) {
            TestingLogin::asPlayer($browser, $playerId);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $who);
        }

        if ($organisersReachIt === false) {
            return;
        }

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES => 'a maintainer of the event', PlayerFixture::PLAYER_ADMIN => 'an admin'] as $playerId => $who) {
            TestingLogin::asPlayer($browser, $playerId);
            $browser->request('GET', $url);
            self::assertNotSame(404, $browser->getResponse()->getStatusCode(), $who);
            self::assertLessThan(500, $browser->getResponse()->getStatusCode(), $who);
        }
    }

    /**
     * The puzzle page's one-tap collection switch and its Undo (puzzle-page.md "The four switches"): not there for anybody
     * but the organisers, and for them neither has the page the switches nor does the puzzle take anything before its reveal
     */
    public function testTheCollectionSwitchTakesNoSecretPuzzle(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);
        $forged = ['itemId' => Uuid::uuid7()->toString(), 'collectionId' => '', 'addedAt' => '2026-01-01 10:00:00', 'wishedAt' => '2026-01-01 10:00:00'];

        foreach (['/en/collections/{id}/add-at-once', '/en/collections/{id}/add-at-once/undo', '/en/collections/{id}/remove-at-once/undo', '/en/remove-from-wish-list/{id}/undo'] as $path) {
            foreach ([PlayerFixture::PLAYER_PRIVATE => true, PlayerFixture::PLAYER_WITH_STRIPE => true, PlayerFixture::PLAYER_WITH_FAVORITES => false, PlayerFixture::PLAYER_ADMIN => false] as $playerId => $isUnknown) {
                TestingLogin::asPlayer($browser, $playerId);
                $browser->request('POST', str_replace('{id}', $puzzleId, $path), ['undoFor' => $playerId, ...$forged], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
                self::assertSame($isUnknown, $browser->getResponse()->getStatusCode() === 404, $path . ' ' . $playerId);
            }
        }

        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM collection_item WHERE puzzle_id = :id', ['id' => $puzzleId]));
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE puzzle_id = :id', ['id' => $puzzleId]));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $page = $browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('.puzzle-status-toggles'));
    }

    /**
     * "When the stopwatch starts" with a countdown started with "Reveal the puzzles" ticked (toolkit/R-review-and-plan.md
     * §2.1.2): one second before the countdown ends the puzzle's page does not exist for anybody but its organisers, at
     * the start it is public
     */
    public function testAStopwatchRevealOpensThePuzzleOnlyWhenTheCountdownEnds(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $puzzleId = $this->secretPuzzle();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $roundPuzzle = $entityManager->getRepository(CompetitionRoundPuzzle::class)->findOneBy(['puzzle' => $puzzleId]);
        self::assertNotNull($roundPuzzle);
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new ChangeRoundPuzzleReveal($roundPuzzle->id->toString(), PuzzleHideMode::Entirely, RoundPuzzleReveal::Stopwatch));
        $entityManager->clear();

        // The countdown ends one second after the frozen now - the test runs at scheduled - 1 s
        $startsAt = TestClock::now()->modify('+1 second');
        $round = $entityManager->find(CompetitionRound::class, CompetitionApiFixture::ROUND_FUTURE);
        self::assertNotNull($round);
        $hash = SecretRevealPreview::stopwatchStartHash($container->get(SecretRevealPreview::class)->byStopwatchStart($round), $round);
        $bus->dispatch(new ScheduleRoundStart(CompetitionApiFixture::ROUND_FUTURE, $startsAt, PlayerFixture::PLAYER_ADMIN, revealPuzzles: true, revealListHash: $hash));
        $entityManager->clear();

        $browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertNotSame(200, $browser->getResponse()->getStatusCode(), 'a guest at scheduled - 1 s');
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseStatusCodeSame(404, 'another player at scheduled - 1 s');

        // The test container's clock is a MockClock (config/services_test.php) - it moves on at once
        $container->get(ClockInterface::class)->sleep(1);

        $browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseIsSuccessful('at the start');
        self::assertStringContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());
    }

    /**
     * A competition display's state (toolkit D3, the public rule of R-review-and-plan.md §1.5): the secret is not in it
     * for anybody - not for a maintainer of the event or an admin with the link either; the full reveal-mode matrix is
     * DisplaySecretPuzzleTest
     */
    public function testACompetitionDisplayNeverCarriesTheSecretBeforeTheReveal(): void
    {
        $browser = self::createClient();
        $this->secretPuzzle();
        $token = 'DispSecret111111111111';
        self::getContainer()->get(Connection::class)->insert('competition_display', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => CompetitionApiFixture::COMPETITION_API,
            'kind' => 'overlay',
            'name' => 'Stream',
            'token' => $token,
            'locale' => 'en',
            'design' => '{"schema": 1, "elements": [{"id": "puzzle01", "type": "puzzle", "hidden": false, "when": {"phases": ["idle"]}, "props": {}}]}',
            'created_at' => TestClock::FROZEN_NOW,
            'updated_at' => TestClock::FROZEN_NOW,
            'follow_mode' => 'pinned',
            'pinned_round_id' => CompetitionApiFixture::ROUND_FUTURE,
        ]);

        foreach ([[null, 'a guest'], [PlayerFixture::PLAYER_WITH_FAVORITES, 'a maintainer of the event'], [PlayerFixture::PLAYER_ADMIN, 'an admin']] as [$playerId, $who]) {
            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            // The state answer and the display page with the same state inline (toolkit D4), read decoded
            foreach (['/display/' . $token . '/state', '/display/' . $token] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($who);
                $content = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);
                self::assertStringContainsString('API Visible', $content, 'No canary: the display shows no puzzle at all.');
                self::assertStringNotContainsString(self::SECRET_NAME, $content, "{$who} {$url}");
            }
        }
    }

    /**
     * The public competitor page and its state JSON (toolkit B4, the public rule of R-review-and-plan.md §1.5): the
     * secret is not on them for anybody - a maintainer of the event and an admin neither - not its name, puzzle id or
     * EAN; with "When the stopwatch starts" and a countdown it stays out at scheduled - 1 s and is there at the start.
     */
    public function testACompetitorPageNeverCarriesTheSecretBeforeTheReveal(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $puzzleId = $this->secretPuzzle();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $competitionId = CompetitionApiFixture::COMPETITION_API;
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => $competitionId]);
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, 'Sam Scanner', 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'competition' => $competitionId],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, table_number) VALUES (:id, :participant, :round, 7)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => CompetitionApiFixture::ROUND_FUTURE],
        );
        // The competitor list (toolkit v2) reads no puzzle at all - for nobody, organisers included
        foreach ([null, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN] as $playerId) {
            $browser->restart();
            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            $browser->request('GET', '/en/competitor/' . $competitionId);
            self::assertResponseIsSuccessful();
            $content = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);
            self::assertStringContainsString('Sam Scanner', $content, 'No canary: the list does not show the competitor.');

            foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN, 'API Visible'] as $puzzle) {
                self::assertStringNotContainsString($puzzle, $content, 'the competitor list');
            }
        }

        $urls = [
            '/en/competitor/' . $competitionId . '/p/' . $participantId,
            '/en/competitor/' . $competitionId . '/t/7',
            '/competitor-state/' . $competitionId . '/p/' . $participantId,
        ];
        $assertSecret = function (bool $revealed, string $when) use ($browser, $urls, $puzzleId): void {
            foreach ([[null, 'a guest'], [PlayerFixture::PLAYER_WITH_FAVORITES, 'a maintainer of the event'], [PlayerFixture::PLAYER_ADMIN, 'an admin']] as [$playerId, $who]) {
                $browser->restart();
                if ($playerId !== null) {
                    TestingLogin::asPlayer($browser, $playerId);
                }

                foreach ($urls as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseIsSuccessful("{$who} {$url}");
                    $content = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);
                    self::assertStringContainsString('API Visible', $content, 'No canary: the page shows no puzzle at all.');

                    if ($revealed) {
                        self::assertStringContainsString(self::SECRET_NAME, $content, "{$when}: {$who} {$url}");
                        continue;
                    }

                    foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN] as $secret) {
                        self::assertStringNotContainsString($secret, $content, "{$when}: {$who} {$url}");
                    }
                }
            }
        };

        $assertSecret(false, 'manual reveal not made');

        $entityManager = $container->get(EntityManagerInterface::class);
        $roundPuzzle = $entityManager->getRepository(CompetitionRoundPuzzle::class)->findOneBy(['puzzle' => $puzzleId]);
        self::assertNotNull($roundPuzzle);
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new ChangeRoundPuzzleReveal($roundPuzzle->id->toString(), PuzzleHideMode::Entirely, RoundPuzzleReveal::Stopwatch));
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, CompetitionApiFixture::ROUND_FUTURE);
        self::assertNotNull($round);
        $hash = SecretRevealPreview::stopwatchStartHash($container->get(SecretRevealPreview::class)->byStopwatchStart($round), $round);
        $bus->dispatch(new ScheduleRoundStart(CompetitionApiFixture::ROUND_FUTURE, TestClock::now()->modify('+1 second'), PlayerFixture::PLAYER_ADMIN, revealPuzzles: true, revealListHash: $hash));
        $entityManager->clear();

        $assertSecret(false, 'scheduled - 1 s');

        $container->get(ClockInterface::class)->sleep(1);
        $assertSecret(true, 'at the start');
    }

    /**
     * "Puzzles this season" of a league (league-division-puzzles): a night of the league holding a secret - the public
     * page and its fragment never carry it before the reveal, for anybody, and the league's puzzles page neither (its
     * organisers and the event's maintainers included - the public rule for every surface showing a round's puzzles).
     */
    public function testALeaguesPuzzlesNeverCarryTheSecretBeforeTheReveal(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgs_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-secret')));
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (:id, :week, :round, :division, false)',
            ['id' => Uuid::uuid7()->toString(), 'week' => LeagueFixture::week(1), 'round' => CompetitionApiFixture::ROUND_FUTURE, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
        $public = ['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS];
        $manage = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/puzzles';

        $assertSecret = function (bool $revealed, string $when) use ($browser, $public, $manage, $puzzleId): void {
            foreach ([[null, 'a guest', false], [PlayerFixture::PLAYER_WITH_FAVORITES, 'a maintainer of the event', false], [PlayerFixture::PLAYER_WITH_STRIPE, 'the league\'s organiser', true], [PlayerFixture::PLAYER_ADMIN, 'an admin', true]] as [$playerId, $who, $editsLeague]) {
                $browser->restart();
                if ($playerId !== null) {
                    TestingLogin::asPlayer($browser, $playerId);
                }

                foreach ($editsLeague ? [...$public, $manage] : $public as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseIsSuccessful("{$who} {$url}");
                    $content = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);
                    self::assertStringContainsString('API Visible', $content, "No canary: the league shows the night's puzzles nowhere - {$who} {$url}");

                    if ($revealed) {
                        self::assertStringContainsString(self::SECRET_NAME, $content, "{$when}: {$who} {$url}");
                        continue;
                    }

                    foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN] as $secret) {
                        self::assertStringNotContainsString($secret, $content, "{$when}: {$who} {$url}");
                    }
                }
            }
        };

        $assertSecret(false, 'manual reveal not made');

        // Revealed a minute ago (the round puzzle and the puzzle's site-wide hide)
        $connection->executeStatement("UPDATE competition_round_puzzle SET reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE puzzle_id = :puzzle", ['puzzle' => $puzzleId]);
        $connection->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL WHERE id = :puzzle', ['puzzle' => $puzzleId]);
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
        $assertSecret(true, 'after the reveal');
    }

    /**
     * A league with a table for every side (side-tables.md): North has solved the puzzle South still waits for - North's
     * table keeps it back until South's reveal as well.
     */
    public function testASidesTableNeverCarriesThePuzzleAnotherSideStillKeepsSecret(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgs_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-secret')));
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);
        // Only South's night keeps it, not the puzzle's own site-wide hide
        $connection->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL WHERE id = :puzzle', ['puzzle' => $puzzleId]);
        LeagueReaderPartsTest::puzzleOfVenue($connection, LeagueFixture::VENUE_A, $puzzleId);
        $connection->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (:id, :week, :round, :division, false)',
            ['id' => Uuid::uuid7()->toString(), 'week' => LeagueFixture::week(1), 'round' => CompetitionApiFixture::ROUND_FUTURE, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        LeagueReaderPartsTest::sidesByVenue($connection);

        foreach ([false, true] as $revealed) {
            if ($revealed) {
                $connection->executeStatement("UPDATE competition_round_puzzle SET reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE puzzle_id = :puzzle AND round_id = :round", ['puzzle' => $puzzleId, 'round' => CompetitionApiFixture::ROUND_FUTURE]);
            }

            self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);

            foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $playerId) {
                $browser->restart();
                if ($playerId !== null) {
                    TestingLogin::asPlayer($browser, $playerId);
                }

                foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                    foreach (['north', 'south', 'everybody'] as $part) {
                        $browser->request('GET', $url . '?table=' . $part);
                        self::assertResponseIsSuccessful();
                        $content = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

                        if ($revealed === false) {
                            self::assertStringNotContainsString(self::SECRET_NAME, $content, $url . ' ' . $part);
                            self::assertStringNotContainsString($puzzleId, $content, $url . ' ' . $part);
                        } elseif ($part === 'north') {
                            self::assertStringContainsString(self::SECRET_NAME, $content, 'No canary: ' . $url);
                        }
                    }
                }
            }
        }
    }

    /**
     * "Your puzzle" of a league's plan (leagues/puzzle-plan.md "Who sees the plan"): open to the teams before the night, and
     * still nothing to the team's own player before the reveal - another night of the league hides the puzzle.
     */
    public function testYourPuzzleOfALeagueNeverCarriesTheSecretBeforeTheReveal(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);

        foreach (LeagueFixture::yourPuzzle(LeagueFixture::VENUE_A, LeagueFixture::ENTRANT_TEA_AND_TILES, PlayerFixture::PLAYER_WITH_FAVORITES) as $statement) {
            $connection->executeStatement($statement);
        }

        $connection->executeStatement('UPDATE league_planned_puzzle SET puzzle_id = :puzzle WHERE league_id = :league', ['puzzle' => $puzzleId, 'league' => LeagueFixture::LEAGUE_PAIRS]);
        $connection->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (:id, :week, :round, :division, false)',
            ['id' => Uuid::uuid7()->toString(), 'week' => LeagueFixture::week(1), 'round' => CompetitionApiFixture::ROUND_FUTURE, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $page = static function () use ($browser): string {
            $browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG);
            self::assertResponseIsSuccessful();

            return html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);
        };

        // The site-wide hide gone, the night's own reveal not made yet
        $connection->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL WHERE id = :puzzle', ['puzzle' => $puzzleId]);
        $content = $page();

        foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN, 'data-league-your-puzzle'] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }

        $connection->executeStatement("UPDATE competition_round_puzzle SET reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE puzzle_id = :puzzle", ['puzzle' => $puzzleId]);
        $content = $page();
        self::assertStringContainsString('data-league-your-puzzle', $content, 'No canary: the block is not there after the reveal either.');
        self::assertStringContainsString('/en/puzzle/' . $puzzleId, $content);
    }

    /**
     * The analytics studio's JSON (docs/features/competitions-management/analytics-studio.md §5, the public rule of
     * R-review-and-plan.md §1.5): before the reveal not one answer carries the secret - not its name, id or EAN, for
     * anybody (no viewer); the full swap test is AnalyticsStudioSecretPuzzleTest. After the reveal it is there.
     */
    public function testTheAnalyticsStudioNeverCarriesTheSecretBeforeTheReveal(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE competition_round SET slug = 'future-round' WHERE id = :id", ['id' => CompetitionApiFixture::ROUND_FUTURE]);
        $base = '/analytics-studio/' . CompetitionApiFixture::ROUND_FUTURE;
        $read = function (string $answer) use ($browser, $base): string {
            $cache = self::getContainer()->get('analytics_studio_cache');
                $cache->clear();
            $browser->request('GET', $base . '/' . $answer);
            self::assertResponseIsSuccessful($answer);

            return (string) $browser->getResponse()->getContent();
        };

        foreach ([[null, 'a guest'], [PlayerFixture::PLAYER_WITH_FAVORITES, 'a maintainer of the event'], [PlayerFixture::PLAYER_ADMIN, 'an admin']] as [$playerId, $who]) {
            $browser->restart();
            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            self::assertStringContainsString('API Visible', $read('state'), 'No canary: the studio shows no puzzle at all.');
            // The page (S3) carries no slot at all - the organisers' link leads to it
            $browser->request('GET', '/en/analytics-studio/' . CompetitionApiFixture::ROUND_FUTURE);
            $page = (string) $browser->getResponse()->headers->get('Location');
            self::assertStringContainsString('/analytics-studio/future-round', $page);
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful($who . ' page');
            foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN, 'API Visible'] as $secret) {
                self::assertStringNotContainsString($secret, (string) $browser->getResponse()->getContent(), "{$who} page");
            }
            foreach (['state', 'analytics', 'predictions'] as $answer) {
                $content = $read($answer);
                foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN] as $secret) {
                    self::assertStringNotContainsString($secret, $content, "{$who} {$answer}");
                }
            }
        }

        $connection->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = false WHERE puzzle_id = :puzzle', ['puzzle' => $puzzleId]);
        $connection->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL WHERE id = :puzzle', ['puzzle' => $puzzleId]);
        self::assertStringContainsString(self::SECRET_NAME, $read('state'), 'revealed');
    }

    /**
     * The studio's public signal (analytics-studio.md R21): the reveal push of a watched round with a secret carries only
     * its type and round - never the puzzle, before or at its reveal.
     */
    public function testTheAnalyticsStudioSignalCarriesOnlyItsTypeAndRound(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE competition_round SET slug = 'future-round' WHERE id = :id", ['id' => CompetitionApiFixture::ROUND_FUTURE]);
        self::getContainer()->get('analytics_studio_cache')->clear();
        $browser->request('GET', '/analytics-studio/' . CompetitionApiFixture::ROUND_FUTURE . '/state');
        self::assertResponseIsSuccessful();

        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);
        $hub->reset();
        self::getContainer()->get(OfficialResultsLiveUpdates::class)->puzzlesRevealed(CompetitionApiFixture::ROUND_FUTURE);

        $signals = array_values(array_filter(
            $hub->getPublishedUpdates(),
            static fn (Update $update): bool => $update->getTopics() === [AnalyticsStudioSignals::topic(CompetitionApiFixture::ROUND_FUTURE)],
        ));
        self::assertCount(1, $signals);
        self::assertFalse($signals[0]->isPrivate());
        self::assertSame(json_encode(AnalyticsStudioSignals::payload(CompetitionApiFixture::ROUND_FUTURE), JSON_THROW_ON_ERROR), $signals[0]->getData());
        foreach ([self::SECRET_NAME, $puzzleId, self::SECRET_EAN] as $secret) {
            self::assertStringNotContainsString($secret, $signals[0]->getData());
        }
    }

    public function testAdminPagesOfASecretPuzzleAreForAdminsOnly(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();

        foreach (['/admin/puzzles/{id}/edit', '/admin/puzzles/{id}/history'] as $path) {
            $url = str_replace('{id}', $puzzleId, $path);

            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, 'a moderator: ' . $path);

            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful('an admin: ' . $path);
        }
    }

    public function testOnlyAnAdminSeesABoxTextMismatchOfASecretPuzzle(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();

        foreach ([$puzzleId, PuzzleFixture::PUZZLE_500_01] as $mismatchPuzzleId) {
            $connection->executeStatement(
                "INSERT INTO box_text_mismatch (puzzle_id, field, value_key, box_values, catalogue_value, evidence, analysis_received_at, detected_at)
                 VALUES (?, 'pieces', '999', '[\"999\"]', '1000', '[]', '2026-10-01 10:00:00', '2026-10-01 10:00:00')",
                [$mismatchPuzzleId],
            );
        }

        // The list is admins-only while experimental - a moderator reaches neither it nor the dismissal
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/admin/box-text-mismatches');
        self::assertResponseStatusCodeSame(403);
        $browser->request('POST', str_replace('{id}', $puzzleId, '/admin/box-text-mismatches/{id}/dismiss'), ['field' => 'pieces', 'value' => '999']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $connection->fetchOne('SELECT count(*) FROM box_text_mismatch_decision WHERE puzzle_id = ?', [$puzzleId]));

        // An admin sees it, marked
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/box-text-mismatches');
        self::assertCount(2, $crawler->filter('[data-testid="box-text-mismatch"]'));
        self::assertSelectorTextContains('body', 'Hidden now');
    }

    public function testAModeratorNeitherSeesNorDecidesNorRestoresASecretPuzzlesPicture(): void
    {
        $browser = self::createClient();
        $secretPuzzleId = $this->secretPuzzle();
        $secretProposal = $this->pictureProposal($secretPuzzleId);
        $publicProposal = $this->pictureProposal(PuzzleFixture::PUZZLE_1000_04);

        // The picture review lists only the public puzzle's proposal to a moderator (an admin sees both)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertResponseIsSuccessful();
        self::assertSame(['picture-proposal-' . $publicProposal], $crawler->filter('[data-testid="picture-proposal"]')->extract(['id']));
        $token = $crawler->filter('#picture-proposal-' . $publicProposal . ' input[name="_token"]')->attr('value');

        // Deciding it with a valid token: no such request for a moderator
        $browser->request('POST', '/admin/puzzle-change-requests/' . $secretProposal . '/picture-decision', [
            '_token' => $token,
            'decision' => 'reject',
        ]);
        self::assertResponseStatusCodeSame(404);

        // "Restore this picture", "Use as the box picture" and "Put both pictures back" neither, on a line of its history that really has a picture
        $database = self::getContainer()->get(Connection::class);
        self::getContainer()->get(Filesystem::class)->write('secret-earlier.jpg', 'an earlier picture');
        $decisionId = Uuid::uuid7()->toString();
        $database->insert('puzzle_moderation_decision', [
            'id' => $decisionId,
            'action' => PuzzleModerationAction::PuzzleEdited->value,
            'decided_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'decided_by_id' => PlayerFixture::PLAYER_ADMIN,
            'puzzle_id' => $secretPuzzleId,
            'details' => json_encode(['image' => 'upload', 'before' => ['image' => 'secret-earlier.jpg'], 'after' => ['image' => 'secret-now.jpg']], JSON_THROW_ON_ERROR),
            'source' => MergeDecisionSource::AdminUi->value,
        ]);
        $state = static fn (): array => [
            $database->fetchOne('SELECT image FROM puzzle WHERE id = ?', [$secretPuzzleId]),
            $database->fetchOne('SELECT count(*) FROM puzzle_picture'),
            $database->fetchOne('SELECT count(*) FROM puzzle_moderation_decision WHERE puzzle_id = ?', [$secretPuzzleId]),
        ];
        $before = $state();

        foreach (['/admin/puzzles/{id}/history/{decisionId}/restore-image', '/admin/puzzles/{id}/history/{decisionId}/use-as-box-picture', '/admin/puzzles/{id}/history/{decisionId}/put-both-pictures-back'] as $path) {
            $browser->request('POST', str_replace(['{id}', '{decisionId}'], [$secretPuzzleId, $decisionId], $path));
            self::assertResponseStatusCodeSame(404, $path);
            self::assertSame($before, $state(), $path);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertSelectorExists('#picture-proposal-' . $secretProposal);
    }

    public function testWritesRefuseASecretPuzzleWhoeverSendsThem(): void
    {
        self::createClient();
        $puzzleId = $this->secretPuzzle();
        $bus = self::getContainer()->get(MessageBusInterface::class);

        try {
            $bus->dispatch(new AddPuzzleToWishList(PlayerFixture::PLAYER_PRIVATE, $puzzleId));
            self::fail('Another player cannot use a secret puzzle (form, API or multiscan)');
        } catch (PuzzleNotFound) {
        }

        // Its adder neither - nothing personal before the reveal (SecretPuzzleWritesTest has every write)
        try {
            $bus->dispatch(new AddPuzzleToWishList(PlayerFixture::PLAYER_REGULAR, $puzzleId));
            self::fail('Nobody records anything on a secret puzzle before its reveal');
        } catch (PuzzleNotRevealedYet) {
        }

        self::assertFalse(self::getContainer()->get(\Doctrine\DBAL\Connection::class)->fetchOne(
            'SELECT 1 FROM wish_list_item WHERE puzzle_id = :puzzleId',
            ['puzzleId' => $puzzleId],
        ));
    }

    public function testCheckYourResultsNamesASecretPuzzleButNeverLeadsToIt(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $browser->getContainer()->get(DailyDuplicateDetection::class)->run(DuplicateDetectedBy::Cron);
        $database = $browser->getContainer()->get(Connection::class);

        // Her teammate deleted their copy: the case is settled without her
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => DuplicateResultsFixture::TIME_TEAMMATE_B]);
        $database->executeStatement(
            "UPDATE result_duplicate_case SET status = 'gone', resolved_at = :now WHERE player_id = :playerId AND :id IN (time_a_id, time_b_id)",
            ['now' => TestClock::now()->format('Y-m-d H:i:s'), 'playerId' => DuplicateResultsFixture::PLAYER_TWINS, 'id' => DuplicateResultsFixture::TIME_TEAMMATE_B],
        );
        TestingLogin::asPlayer($browser, DuplicateResultsFixture::PLAYER_TWINS);

        $lists = ['duplicate-set', 'review-results-settled', 'review-results-removal'];
        $page = $browser->request('GET', '/en/review-results');
        $puzzleIds = [];

        foreach ($lists as $list) {
            $links = $page->filter('[data-testid="' . $list . '"] a[href^="/en/puzzle/"]');
            self::assertGreaterThan(0, $links->count(), $list);
            $puzzleIds[$list] = basename((string) $links->first()->attr('href'));
        }

        $database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01'");
        $page = $browser->request('GET', '/en/review-results');

        foreach ($lists as $list) {
            $rows = $page->filter('[data-testid="' . $list . '"]');
            self::assertGreaterThan(0, $rows->count(), $list);
            self::assertStringNotContainsString($puzzleIds[$list], $rows->first()->outerHtml(), $list);
        }

        self::assertCount(0, $page->filter('#main-content a[href^="/en/puzzle/"]'));
    }

    public function testAnOrganiserIsToldWhenTheSecretOpens(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A modal (Turbo Frame): the message takes the frame's place
        $browser->request('POST', '/en/wishlist/' . $puzzleId . '/add', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseStatusCodeSame(422);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-frame id="modal-frame">', $content);
        self::assertStringContainsString('This puzzle is still secret until', $content);
        self::assertStringContainsString('you can add it after the reveal', $content);

        // A full page: back where it came from, with the message
        $browser->request('POST', '/en/wishlist/' . $puzzleId . '/add', server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('This puzzle is still secret until', $crawler->text());
    }

    public function testReportingADuplicateOfASecretPuzzleIsRefusedUnseen(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle(PuzzleHideMode::ImageOnly);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        // Image only - the name is public, but a report shows and proposes codes
        $browser->request('POST', str_replace('{id}', $puzzleId, '/en/puzzle/{id}/report-duplicate'), ['duplicate_puzzle_ids' => [PuzzleFixture::PUZZLE_500_05]]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * "Take it back" of the player's own waiting suggestion, sent before the puzzle became a competition's secret: only the
     * secret stands in the way, and nothing is taken back.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hideModes')]
    public function testASuggestionOfASecretPuzzleIsNotTakenBack(PuzzleHideMode $hideMode): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle($hideMode);
        $own = $this->pictureProposal($puzzleId, PlayerFixture::PLAYER_PRIVATE);
        // Another one of theirs, where the page with the button opens: its token is good for both
        $this->pictureProposal(PuzzleFixture::PUZZLE_500_05, PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $token = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_05 . '/suggest-change')
            ->filter('#take-back-forms input[name="_token"]')->attr('value');

        $browser->request('POST', str_replace(['{id}', '{changeRequestId}'], [$puzzleId, $own], '/en/puzzle/{id}/suggest-change/{changeRequestId}/take-back'), ['_token' => $token]);

        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());
        self::assertSame('pending', self::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM puzzle_change_request WHERE id = ?', [$own]));
    }

    /**
     * "Scan barcode" on Puzzles needing improvement (LinkScannedBarcodeController) - a secret puzzle gets no code and
     * the answer names nothing of it
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hideModes')]
    public function testAScannedBarcodeNeverGoesOnASecretPuzzle(PuzzleHideMode $hideMode): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle($hideMode);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=ean');
        $token = (string) $crawler->filter('[data-improvement-scan-token-value]')->attr('data-improvement-scan-token-value');
        self::assertNotSame('', $token);

        $browser->request('POST', str_replace('{id}', $puzzleId, '/en/puzzle/{id}/scanned-barcode'), [
            'ean' => PuzzleFixture::EAN_UNKNOWN,
            '_token' => $token,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        self::assertContains($browser->getResponse()->getStatusCode(), [404, 422]);
        self::assertStringNotContainsString('improvement-ean-' . $puzzleId, (string) $browser->getResponse()->getContent());
        $ean = self::getContainer()->get(Connection::class)->fetchOne('SELECT ean FROM puzzle WHERE id = ?', [$puzzleId]);
        self::assertTrue($ean === null || (is_string($ean) && str_contains($ean, PuzzleFixture::EAN_UNKNOWN) === false));
    }

    /**
     * "Scan it" on the page of a puzzle without a barcode, while the scanned one is on a puzzle nobody may know about: the
     * answer stays the short message of ever, without the card "Is it the same puzzle?" and without a way to a report - and the
     * report window asked for that barcode by hand is the one of a barcode nobody has.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hideModes')]
    public function testTheCardOfAScannedBarcodeNeverShowsAPuzzleNobodyMayKnowAbout(PuzzleHideMode $hideMode): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $secret = $this->secretPuzzle($hideMode);
        // Hidden by hand, no competition's secret (the Ravensburger placeholders)
        $byHand = PuzzleFixture::PUZZLE_1500_01;
        $column = $hideMode === PuzzleHideMode::Entirely ? 'hide_until' : 'hide_image_until';
        $connection->executeStatement("UPDATE puzzle SET name = 'Zq By Hand', {$column} = :until WHERE id = :id", ['id' => $byHand, 'until' => TestClock::now()->modify('+1 month')->format('Y-m-d H:i:s')]);
        $carries = static fn (string $id, null|string $ean): int|string => $connection->executeStatement(
            'UPDATE puzzle SET ean = :ean, search_codes = :codes WHERE id = :id',
            ['id' => $id, 'ean' => $ean, 'codes' => $ean === null ? '' : "\ne:{$ean}\n"],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $scanner = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000)->filter('[data-controller~="improvement-scan"]');
        $url = str_replace('__PUZZLE__', PuzzleFixture::PUZZLE_9000, (string) $scanner->attr('data-improvement-scan-url-value'));
        $scan = static function () use ($browser, $url, $scanner): string {
            $browser->request('POST', $url, ['ean' => self::SECRET_EAN, '_token' => (string) $scanner->attr('data-improvement-scan-token-value')], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

            return (string) $browser->getResponse()->getContent();
        };
        $window = static function (string $ean, string $other) use ($browser): string {
            $pane = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000 . '/suggest-change?tab=report&ean=' . $ean . '&other=' . $other)->filter('#report-pane');
            self::assertResponseIsSuccessful();

            return (string) preg_replace('/(_token\]"[^>]* value=")[^"]*/', '$1', $pane->html());
        };
        $ofNobody = $window(PuzzleFixture::EAN_UNKNOWN, PuzzleFixture::PUZZLE_300);
        $carries($byHand, null);

        foreach ([$secret => 'The barcode could not be saved', $byHand => 'already belongs to another puzzle'] as $owner => $message) {
            $carries($secret, null);
            $carries($owner, self::SECRET_EAN);
            $answer = $scan();
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString($message, $answer);
            self::assertStringContainsString('floating-message', $answer);
            self::assertStringNotContainsString('improvement-', $answer);
            self::assertStringNotContainsString('suggest-change', $answer);
            self::assertSame($ofNobody, $window(self::SECRET_EAN, $owner));

            // A puzzle everybody sees has the same barcode: only that one is shown
            $carries(PuzzleFixture::PUZZLE_300, self::SECRET_EAN);
            self::assertSame($ofNobody, $window(self::SECRET_EAN, $owner));
            $both = $scan() . $window(self::SECRET_EAN, PuzzleFixture::PUZZLE_300);
            self::assertStringContainsString('Is it the same puzzle?', $both);
            self::assertStringContainsString(PuzzleFixture::PUZZLE_300, $both);

            foreach ([$answer, $both] as $told) {
                self::assertStringNotContainsString($owner, $told);
                self::assertStringNotContainsString(self::SECRET_NAME, $told);
                self::assertStringNotContainsString('Zq By Hand', $told);
            }

            $carries(PuzzleFixture::PUZZLE_300, null);
            $carries($owner, null);
        }

        // A puzzle of somebody's own spreadsheet is theirs alone: its barcode is free, the scan goes through as ever
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertNotNull($player);
        $unlisted = new UnlistedPuzzle(Uuid::uuid7(), $player, '1:' . hash('sha256', 'own'), 'Zq Only Mine', TestClock::now());
        $unlisted->eans = [self::SECRET_EAN];
        $entityManager->persist($unlisted);
        $entityManager->flush();
        self::assertSame($ofNobody, $window(self::SECRET_EAN, $unlisted->id->toString()));
        $answer = $scan();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Zq Only Mine', $answer);
    }

    /**
     * "Yes, the same" after a scanned barcode, sent by hand with a good token: a secret puzzle takes no report and is joined
     * with nothing, and as the other puzzle it is one the barcode does not know - the answer names nothing of it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hideModes')]
    public function testASecretPuzzleIsNeverTheSameAsAnother(PuzzleHideMode $hideMode): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $secret = $this->secretPuzzle($hideMode);
        $connection->executeStatement('UPDATE puzzle SET ean = :ean, search_codes = :codes WHERE id = :id', ['id' => $secret, 'ean' => self::SECRET_EAN, 'codes' => "\ne:" . self::SECRET_EAN . "\n"]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $seen = PuzzleFixture::PUZZLE_9000;
        $token = $browser->request('GET', '/en/puzzle/' . $seen . '/same-puzzle?ean=' . PuzzleFixture::EAN_PUZZLE_300 . '&other=' . PuzzleFixture::PUZZLE_300, server: ['HTTP_TURBO_FRAME' => 'modal-frame'])
            ->filter('input[name="_token"]')->attr('value');
        $requests = $connection->fetchOne('SELECT COUNT(*) FROM puzzle_merge_request');

        foreach (['/en/puzzle/{id}/same-puzzle', '/en/puzzle/{id}/same-puzzle/join'] as $path) {
            foreach ([[$secret, $seen, true], [$seen, $secret, false]] as [$puzzle, $other, $isSecret]) {
                $browser->request('POST', str_replace('{id}', $puzzle, $path), ['_token' => $token, 'ean' => self::SECRET_EAN, 'other' => $other], server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
                $answer = $browser->getResponse();

                self::assertContains($answer->getStatusCode(), $isSecret ? [404] : [303, 422], $path);
                self::assertStringNotContainsString(self::SECRET_NAME, (string) $answer->getContent());
                self::assertStringNotContainsString($isSecret ? self::SECRET_NAME : $secret, $answer->getContent() . $answer->headers->get('Location'));
            }
        }

        self::assertSame($requests, $connection->fetchOne('SELECT COUNT(*) FROM puzzle_merge_request'));
    }

    /**
     * An online participant's state (`/api/compete/{token}/state`) and page (its state inline), and the public watch
     * page with its puzzle card's read (`online_watch_puzzle`, also the control room's), and the hosts' stage tab's card
     * (`online_stage_state` `puzzle`) - the puzzle at GO,
     * docs/features/online-competitions/join-link.md §3.5: before the stopwatch start with "Reveal the puzzles" ends its
     * countdown neither carries the secret's name (hidden entirely), its EAN, catalogue id or picture; at the start
     * they do. The full reveal matrix (scheduled, manual, the hash, the push) is OnlinePuzzleAtGoTest.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hideModes')]
    public function testAnOnlineParticipantsStateNeverCarriesTheSecretBeforeTheReveal(PuzzleHideMode $hideMode): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $image = 'puzzles/5e3b8f10-secret-online-picture.jpg';
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name, ean = :ean, image = :image WHERE id = :id',
            ['name' => self::SECRET_NAME, 'ean' => self::SECRET_EAN, 'image' => $image, 'id' => PuzzleFixture::PUZZLE_3000],
        );
        $connection->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = :mode, reveal_mode = 'stopwatch', reveal_at = NULL WHERE id = :id",
            ['mode' => $hideMode->value, 'id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );
        $forget = static function () use ($container): void {
            $cache = $container->get(\Symfony\Contracts\Cache\CacheInterface::class);
            $container->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            $cache->delete(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::roundHashKey(OnlineRoundsFixture::ROUND_ONLINE_SOLO));
        };
        $forget();
        // The watch page's puzzle card read (join-link.md "As built: the puzzle card on the watch page" - the control
        // room's card reads it too) is anybody's once the event is published; the page itself moved to "Watch the stage"
        $connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        $watch = '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/watch';

        $read = function () use ($browser, $watch): string {
            $content = '';

            // The live board (venue-parts.md §2) carries no puzzle at all - here so it never starts to
            foreach (['/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/state', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/board', $watch . '/puzzle'] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $content .= stripslashes(html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5));
            }

            // The hosts' pages show the card by the public rule too (join-link.md "As built: the puzzle card on the hosts'
            // pages"): the control room reads `…/watch/puzzle` as above, the stage tab gets it with its state. The rest of
            // those pages may name the puzzle to a host (the reveal list) - only the card's answer is checked here
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
            $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage/state');
            self::assertResponseIsSuccessful('stage state');
            $state = json_decode((string) $browser->getResponse()->getContent(), true);
            self::assertIsArray($state);
            self::assertIsArray($state['puzzle'] ?? null, 'stage state: the card');
            $content .= json_encode($state['puzzle'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $browser->request('GET', $watch . '/puzzle');
            $content .= stripslashes((string) $browser->getResponse()->getContent());
            $browser->getCookieJar()->clear();

            return $content;
        };
        $assertSecret = function (string $content, string $when) use ($hideMode, $image): void {
            $secrets = [self::SECRET_EAN, PuzzleFixture::PUZZLE_3000, $image];

            if ($hideMode === PuzzleHideMode::Entirely) {
                $secrets[] = self::SECRET_NAME;
            } else {
                self::assertStringContainsString(self::SECRET_NAME, $content, 'No canary: picture only shows the name.');
            }

            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $content, "{$when}: {$hideMode->value}");
            }
        };

        $assertSecret($read(), 'before the start');

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);
        $hash = SecretRevealPreview::stopwatchStartHash($container->get(SecretRevealPreview::class)->byStopwatchStart($round), $round);
        $container->get(MessageBusInterface::class)->dispatch(new ScheduleRoundStart(OnlineRoundsFixture::ROUND_ONLINE_SOLO, TestClock::now()->modify('+1 second'), PlayerFixture::PLAYER_ADMIN, revealPuzzles: true, revealListHash: $hash));
        $entityManager->clear();
        $forget();

        $assertSecret($read(), 'scheduled - 1 s');

        $container->get(ClockInterface::class)->sleep(1);
        $forget();

        $revealed = $read();
        self::assertStringContainsString(self::SECRET_NAME, $revealed, 'at the start');
        // The watch page's own read shows it too, and the stage tab's card (the day's round now = the one running)
        $browser->request('GET', $watch . '/puzzle');
        self::assertStringContainsString(self::SECRET_NAME, stripslashes((string) $browser->getResponse()->getContent()), 'the watch page at the start');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage/state');
        $state = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($state);
        $card = $state['puzzle'] ?? null;
        self::assertIsArray($card);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $card['roundId'] ?? null);
        self::assertStringContainsString(self::SECRET_NAME, (string) json_encode($card, JSON_UNESCAPED_UNICODE), 'the stage tab at the start');
        self::assertStringContainsString($image, $revealed, 'at the start');
        self::assertStringNotContainsString(self::SECRET_EAN, $revealed, 'the page never needs the EAN');
    }

    /**
     * The online venue's stage (venue-parts.md §3): a slide held back until the start is a secret like a puzzle - the
     * stage a participant's page reads (`/api/compete/{token}/stage`) and the page itself never carry it before every
     * round of the day started, even when it is stored on air, nor the next slide of the deck.
     */
    public function testTheStageNeverCarriesAHeldBackOrTheNextSlide(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $connection->executeStatement('UPDATE online_round SET video_enabled = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement(
            "INSERT INTO online_stage_settings (id, competition_id, spectators_allowed, broadcast_enabled, stage_screen_share, changed_at) VALUES (:id, :c, true, false, false, '2026-10-14 12:00:00')",
            ['id' => Uuid::uuid7()->toString(), 'c' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP],
        );
        $slides = [];

        foreach (['open' => false, 'next' => false, 'held' => true] as $name => $held) {
            $slides[$name] = Uuid::uuid7()->toString();
            $connection->executeStatement(
                "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (:id, :c, :p, :held, :path, 1, 16, 9, '2026-10-14 12:00:00')",
                ['id' => $slides[$name], 'c' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'p' => count($slides), 'held' => $held ? 'true' : 'false', 'path' => 'private/online-slides/secret-' . $name . '-' . $slides[$name] . '.jpg'],
            );
        }

        $round = $container->get(EntityManagerInterface::class)->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $container->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\SetOnlineStage(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, PlayerFixture::PLAYER_ADMIN, \SpeedPuzzling\Web\Value\StageAct::Slide, 0, slideId: $slides['open']));
        $read = function () use ($browser, $container, $scope): string {
            $container->get(EntityManagerInterface::class)->clear();
            $container->get(\SpeedPuzzling\Web\Services\Stage\OnlineStageView::class)->forget($scope);
            $content = '';

            // "Watch the stage" (venue-parts.md §3 "As built: S"): the public page and its state, spectators allowed
            $watch = '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage/watch';

            foreach (['/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $watch, $watch . '/state'] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $content .= stripslashes(html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5));
            }

            return $content;
        };

        $content = $read();
        self::assertStringContainsString($slides['open'], $content, 'No canary: the slide on air is in the answer.');

        foreach (['next', 'held'] as $name) {
            self::assertStringNotContainsString($slides[$name], $content, $name);
            self::assertStringNotContainsString('secret-' . $name, $content, $name);
        }

        // Stored on air by any way at all: still nothing of it before the start
        $connection->executeStatement('UPDATE online_stage SET slide_id = :slide', ['slide' => $slides['held']]);
        $content = $read();
        self::assertStringNotContainsString($slides['held'], $content);
        self::assertStringNotContainsString('secret-held', $content);

        // Every round of the day started (and ended - while it runs Olivia, entered and solving, gets no stage at all): it shows
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:50:00', stopwatch_stopped_at = '2026-10-14 11:58:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertStringContainsString($slides['held'], $read());
    }

    public function testTheMarketplaceFilterIsNoWayToASecretPuzzle(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();

        // The puzzle filter is a writable prop - anybody can send any id in a Live request
        $render = function (string $playerId) use ($browser, $puzzleId): string {
            TestingLogin::asPlayer($browser, $playerId);
            $component = $this->createLiveComponent('MarketplaceListing', ['puzzleId' => $puzzleId], $browser);
            $component->setRouteLocale('en');

            return $component->render()->toString();
        };

        self::assertStringNotContainsString(self::SECRET_NAME, $render(PlayerFixture::PLAYER_PRIVATE));
        // Its organisers do get the filter
        self::assertStringContainsString(self::SECRET_NAME, $render(PlayerFixture::PLAYER_REGULAR));
    }

    public function testThePuzzlePickerListsACompetitionsSecretsOnlyForItsOrganisers(): void
    {
        $browser = self::createClient();
        $this->secretPuzzle();
        $picker = '/en/puzzle-by-brand-autocomplete/?brand=' . ManufacturerFixture::MANUFACTURER_RAVENSBURGER . '&competition=' . CompetitionApiFixture::COMPETITION_API;

        // Naming the competition opens nothing for somebody who does not organise it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', $picker);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());

        // A maintainer of it gets its secret puzzles
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', $picker);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());
    }

    public function testAnotherEventsOrganiserCannotPutAPictureSecretIntoTheirRound(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle(PuzzleHideMode::ImageOnly);

        // PLAYER_PRIVATE organises WJPC 2024, nothing of the competition keeping the picture secret
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $wjpc = $entityManager->find(Competition::class, CompetitionFixture::COMPETITION_WJPC_2024);
        $organiser = $entityManager->find(Player::class, PlayerFixture::PLAYER_PRIVATE);
        self::assertNotNull($wjpc);
        self::assertNotNull($organiser);
        $wjpc->maintainers->add($organiser);
        $entityManager->flush();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);
        self::assertResponseIsSuccessful();
        // The page's own form - the layout's members modal carries a free trial form after it
        $form = $crawler->filter('#main-content form')->last()->form();
        $prefix = (string) $crawler->filter('input[name$="[puzzle]"]')->attr('name');
        $prefix = substr($prefix, 0, (int) strpos($prefix, '['));

        $browser->submit($form, [
            $prefix . '[brand]' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            $prefix . '[puzzle]' => $puzzleId,
        ]);
        self::assertResponseStatusCodeSame(404);

        self::assertFalse(self::getContainer()->get(\Doctrine\DBAL\Connection::class)->fetchOne(
            'SELECT 1 FROM competition_round_puzzle WHERE puzzle_id = :puzzleId AND round_id = :roundId',
            ['puzzleId' => $puzzleId, 'roundId' => CompetitionRoundFixture::ROUND_WJPC_FINAL],
        ));
    }

    public function testBarcodeSearchDoesNotFindAPicturelessSecret(): void
    {
        $browser = self::createClient();
        $this->secretPuzzle(PuzzleHideMode::ImageOnly);

        $browser->request('GET', '/en/puzzle-by-ean-search/' . self::SECRET_EAN);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());
    }

    /**
     * docs/features/artists/README.md "Secrets": an artist page never lists nor counts a secret puzzle - whoever looks,
     * its organisers too (the page is the same for everybody) - and an artist only secret puzzles have has no page and
     * is not in the A-Z list nor the sitemap.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hideModes')]
    public function testAnArtistPageNeverCarriesTheSecret(PuzzleHideMode $hideMode): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle($hideMode);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        $artist = $entityManager->find(Artist::class, ArtistFixture::ARTIST_ONDREJ);
        self::assertNotNull($puzzle);
        self::assertNotNull($artist);
        $puzzle->changeArtists([$artist]);
        $entityManager->flush();

        foreach ([[null, 'a guest'], [PlayerFixture::PLAYER_PRIVATE, 'another player'], [PlayerFixture::PLAYER_WITH_FAVORITES, 'a maintainer of the event'], [PlayerFixture::PLAYER_ADMIN, 'an admin']] as [$playerId, $who]) {
            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            // An artist only the secret puzzle has does not exist yet - for anybody, like in the picker
            $browser->request('GET', '/en/puzzle/artist/ondrej-paletka');
            self::assertResponseStatusCodeSame(404, $who);
            self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent(), $who);

            $browser->request('GET', '/en/puzzle/artists');
            self::assertStringNotContainsString(ArtistFixture::ARTIST_ONDREJ_NAME, (string) $browser->getResponse()->getContent(), $who);

            $browser->request('GET', '/sitemap-artists.xml');
            self::assertStringNotContainsString('ondrej-paletka', (string) $browser->getResponse()->getContent(), $who);
        }
    }

    /**
     * @return iterable<string, array{PuzzleHideMode}>
     */
    public static function hideModes(): iterable
    {
        yield 'hidden entirely' => [PuzzleHideMode::Entirely];
        yield 'picture hidden' => [PuzzleHideMode::ImageOnly];
    }

    /**
     * A pending proposal of a new picture (an artwork crop) of the puzzle - nothing is decided with it here.
     */
    private function pictureProposal(string $puzzleId, string $reporterId = PlayerFixture::PLAYER_ADMIN): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        $reporter = $entityManager->find(Player::class, $reporterId);
        self::assertNotNull($puzzle);
        self::assertNotNull($reporter);
        $id = Uuid::uuid7();

        $entityManager->persist(new PuzzleChangeRequest(
            id: $id,
            puzzle: $puzzle,
            reporter: $reporter,
            submittedAt: TestClock::now(),
            proposedName: $puzzle->name,
            proposedManufacturer: $puzzle->manufacturer,
            proposedPiecesCount: $puzzle->piecesCount,
            proposedEan: $puzzle->ean,
            proposedIdentificationNumber: $puzzle->identificationNumber,
            proposedImage: 'proposal-' . $id->toString() . '.jpg',
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            originalEan: $puzzle->ean,
            originalIdentificationNumber: $puzzle->identificationNumber,
            originalImage: $puzzle->image,
            tags: ['artwork_crop'],
            confidence: 0.9,
        ));
        $entityManager->flush();

        return $id->toString();
    }

    private function secretPuzzle(PuzzleHideMode $hideMode = PuzzleHideMode::Entirely): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // A maintainer of the event who did not add the puzzle, and a community moderator
        $competition = $entityManager->find(Competition::class, CompetitionApiFixture::COMPETITION_API);
        $maintainer = $entityManager->find(Player::class, PlayerFixture::PLAYER_WITH_FAVORITES);
        $moderator = $entityManager->find(Player::class, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotNull($competition);
        self::assertNotNull($maintainer);
        self::assertNotNull($moderator);
        $competition->maintainers->add($maintainer);
        $moderator->moderatorSince = TestClock::now()->modify('-1 year');
        $entityManager->flush();

        $roundPuzzleId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: CompetitionApiFixture::ROUND_FUTURE,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: self::SECRET_NAME,
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(self::SECRET_EAN),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: $hideMode,
            shownAutomaticRevealAt: self::automaticRevealOf(CompetitionApiFixture::ROUND_FUTURE),
        ));
        $entityManager->clear();

        $roundPuzzle = $entityManager->find(CompetitionRoundPuzzle::class, $roundPuzzleId);
        self::assertNotNull($roundPuzzle);

        return $roundPuzzle->puzzle->id->toString();
    }

    /**
     * Puzzles people bring to an event (docs/features/collections/event-collections.md): the event's secret puzzle is not
     * found by the adding page, is refused like one that does not exist, and an entry of it (added before it was hidden) is
     * on no page and in no "Pick one for us" - for its organisers neither. Revealed, it is there.
     */
    public function testAnEventsCollectionNeitherOffersNorTakesNorShowsTheSecret(): void
    {
        $browser = self::createClient();
        $puzzleId = $this->secretPuzzle();
        $connection = self::getContainer()->get(Connection::class);
        $collectionId = EventCollectionSeeding::ofEvent($connection, CompetitionApiFixture::COMPETITION_API, 'everybody');
        EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_WITH_FAVORITES, $puzzleId);
        EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_WITH_FAVORITES, PuzzleFixture::PUZZLE_9000);
        $list = '/en/event-puzzles/' . $collectionId;
        $urls = [
            '/en/events/api-reveal-test-competition',
            $list,
            $list . '/add',
            $list . '/add?q=' . rawurlencode(self::SECRET_NAME),
            $list . '/add?q=' . self::SECRET_EAN,
            '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234',
        ];

        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN] as $playerId) {
            TestingLogin::asPlayer($browser, $playerId);

            foreach ($urls as $url) {
                $crawler = $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                // The event's own page names the secret to its organisers among the rounds - that is not this list
                $content = str_contains($url, '/events/') ? $crawler->filter('[data-event-collection]')->outerHtml() : (string) $browser->getResponse()->getContent();
                self::assertStringNotContainsString($puzzleId, $content, $url);
                self::assertStringNotContainsString('>' . self::SECRET_NAME . '<', $content, $url);
            }

            $answers = [];
            foreach ([$puzzleId, Uuid::uuid7()->toString()] as $tried) {
                $browser->request('POST', $list . '/add', ['puzzleId' => $tried, '_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
                self::assertResponseStatusCodeSame(422);
                $answers[] = str_replace($tried, '', (string) $browser->getResponse()->getContent());
            }
            self::assertSame($answers[0], $answers[1]);
        }

        $connection->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => $puzzleId]);
        $browser->request('GET', $list);
        self::assertStringContainsString($puzzleId, (string) $browser->getResponse()->getContent(), 'Revealed - or the test proves nothing');
    }
}
