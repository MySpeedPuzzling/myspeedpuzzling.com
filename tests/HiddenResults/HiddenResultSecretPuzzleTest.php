<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Message\RevealRoundPuzzleNow;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\MessageHandler\ReleaseHiddenResultWhenDueHandler;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Secret competition puzzles (docs/features/hidden-results.md §8): an organiser who may see a round puzzle before its
 * reveal saves their test result hidden - shown no earlier than the reveal, whatever moment they chose; anybody else
 * is refused without learning the puzzle exists, and the normal add still refuses everybody. The row waits quietly
 * (no notification, nothing at warning) and is shown with its stored id + the bell on the first try after the reveal
 * - a stored reveal moment by the delayed message, a manual one by the sweep. The owner sees the row named, with
 * "Hidden until the puzzle is revealed"; a co-puzzler who may not see the puzzle sees it masked, without the moment.
 * The suite's clock: 2026-10-14 12:00 UTC; the round starts in 5 days, the puzzle is revealed 10 minutes later.
 */
final class HiddenResultSecretPuzzleTest extends WebTestCase
{
    use HiddenResultScenario;
    use ReadsRoundAutomaticReveal;

    private const string ORGANISER = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_PRIVATE;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // One container for the whole test: the clock moves on and the requests see it
        $this->browser->disableReboot();
    }

    public function testAnOrganiserSavesItHiddenAndItIsShownRightAfterTheStoredReveal(): void
    {
        [$puzzleId] = $this->secretPuzzle();
        $revealsAt = $this->revealOf($puzzleId);
        self::assertNotNull($revealsAt);
        $logs = $this->captureLogs();

        // A moment well before the reveal - kept as chosen, the release waits for the reveal
        $until = $this->inDays(1);
        $id = $this->saveHidden($until, playerId: self::ORGANISER, puzzleId: $puzzleId);
        self::assertSame($until->releaseAt->format('Y-m-d H:i:s'), $this->hiddenRow($id)['release_at'] ?? null);

        // Its moment comes: the live delayed message finds the puzzle still secret - quietly waiting, one more message
        // queued for just after the reveal
        $this->moveClockTo($until->releaseAt->modify('+1 second'));
        $this->handleLiveMessage($id, $until->releaseAt);
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);
        self::assertNull($this->resultRow($id));
        $chained = $this->liveMessageOf($id, $revealsAt->modify('+1 second'));

        // The sweep runs meanwhile - still waiting, the delayed message is not queued again from there
        self::assertStringContainsString('1 due, 0 failed', $this->sweep());
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);
        self::assertCount(1, $this->releaseMessagesOf($id, $revealsAt->modify('+1 second')));

        // Show now: it waits for the reveal too
        self::assertSame(HiddenResultReleaseOutcome::WaitingForReveal, $this->release($id, evenIfNotDue: true));

        // Nothing told, nothing loud
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM notification WHERE type IN ('HiddenResultShown', 'HiddenResultNeedsAttention') AND player_id = :p", ['p' => self::ORGANISER]));
        self::assertFalse($logs->hasRecordThatPasses(static fn ($record): bool => $record->level->isHigherThan(Level::Info), Level::Warning), 'Waiting for a reveal is not worth a warning');

        // The reveal: the chained message shows it, with the stored id, and rings the owner's bell
        $this->moveClockTo($revealsAt->modify('+1 second'));
        $this->handle($chained);

        self::assertNull($this->hiddenRow($id));
        $result = $this->resultRow($id);
        self::assertNotNull($result);
        self::assertSame(self::ORGANISER, $result['player_id']);
        self::assertSame($puzzleId, $result['puzzle_id']);
        self::assertSame(1, $this->rowCount(
            "SELECT COUNT(*) FROM notification WHERE type = 'HiddenResultShown' AND player_id = :p AND target_solving_time_id = :t",
            ['p' => self::ORGANISER, 't' => $id],
        ));
    }

    public function testAManualRevealIsShownByTheSweepAfterTheOrganiserReveals(): void
    {
        [$puzzleId] = $this->secretPuzzle(RoundPuzzleReveal::Manual);
        self::assertNull($this->revealOf($puzzleId), 'A manual reveal has no moment');

        $until = $this->inDays(1);
        $id = $this->saveHidden($until, playerId: self::ORGANISER, puzzleId: $puzzleId);
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        // No moment to wait for: the delayed message queues nothing more - the sweep is the way
        $this->handleLiveMessage($id, $until->releaseAt);
        self::assertSame([], array_values(array_filter(
            $this->releaseMessagesOf($id),
            static fn (ReleaseHiddenResultWhenDue $message): bool => $message->dueAt->getTimestamp() !== $until->releaseAt->getTimestamp(),
        )));
        self::assertStringContainsString('1 due, 0 failed', $this->sweep());
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);

        // "Reveal now" - the next sweep shows it
        $this->bus()->dispatch(new RevealRoundPuzzleNow($this->roundPuzzleIdOf($puzzleId)));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->moveClockTo($this->clock()->now()->modify('+1 second'));
        $this->sweep();

        self::assertNull($this->hiddenRow($id));
        self::assertNotNull($this->resultRow($id));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM notification WHERE type = 'HiddenResultShown' AND target_solving_time_id = :t", ['t' => $id]));
    }

    /**
     * A stopwatch reveal with the round's delay (A-round-formats.md §4): the start with the tick writes start + delay, so
     * a result saved hidden until a moment between the start and the reveal still waits - and is shown right after the
     * delayed reveal, not at the start
     */
    public function testAStopwatchRevealWithADelayShowsItAfterTheDelayNotAtTheStart(): void
    {
        [$puzzleId] = $this->secretPuzzle(RoundPuzzleReveal::Stopwatch);
        self::assertNull($this->revealOf($puzzleId), 'No moment before the start');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, CompetitionApiFixture::ROUND_FUTURE);
        self::assertNotNull($round);
        $round->changeStopwatchRevealDelay(10);
        $entityManager->flush();
        $revealed = self::getContainer()->get(SecretRevealPreview::class)->byStopwatchStart($round);
        $hash = SecretRevealPreview::stopwatchStartHash($revealed, $round);
        $entityManager->clear();

        $start = $this->clock()->now();
        $this->bus()->dispatch(new StartRoundStopwatch(CompetitionApiFixture::ROUND_FUTURE, revealPuzzles: true, revealListHash: $hash));
        $entityManager->clear();

        $revealsAt = $this->revealOf($puzzleId);
        self::assertNotNull($revealsAt);
        self::assertSame($start->setTimestamp($start->getTimestamp())->modify('+10 minutes')->getTimestamp(), $revealsAt->getTimestamp());

        // Hidden until 2 minutes after the start - the stopwatch runs, the puzzle is still secret
        $now = $this->clock()->now();
        $until = HiddenUntil::at($now->modify('+2 minutes'), 'Europe/Prague', $now);
        $id = $this->saveHidden($until, playerId: self::ORGANISER, puzzleId: $puzzleId);

        $this->moveClockTo($until->releaseAt->modify('+1 second'));
        $this->handleLiveMessage($id, $until->releaseAt);
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);
        self::assertNull($this->resultRow($id));
        self::assertSame(HiddenResultReleaseOutcome::WaitingForReveal, $this->release($id, evenIfNotDue: true));
        $chained = $this->liveMessageOf($id, $revealsAt->modify('+1 second'));

        $this->moveClockTo($revealsAt->modify('+1 second'));
        $this->handle($chained);

        self::assertNull($this->hiddenRow($id));
        self::assertNotNull($this->resultRow($id));
    }

    public function testAMomentAfterTheRevealIsShownAtThatMoment(): void
    {
        [$puzzleId] = $this->secretPuzzle();
        $id = $this->saveHidden($this->inDays(10), playerId: self::ORGANISER, puzzleId: $puzzleId);

        $row = $this->ownRows(self::ORGANISER)[$id];
        self::assertFalse($row->waitsForReveal, 'The reveal comes first - the badge names the moment chosen');
        self::assertFalse($row->secretPuzzle);
    }

    public function testNobodyElseSavesItHiddenAndTheNormalAddStillRefusesTheOrganiser(): void
    {
        [$puzzleId] = $this->secretPuzzle();

        // Another player: the puzzle does not exist for them
        $refusal = $this->refusalOf(fn () => $this->saveHidden(playerId: self::OTHER, puzzleId: $puzzleId));
        self::assertInstanceOf(PuzzleNotFound::class, $refusal);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM hidden_result WHERE puzzle_id = :id', ['id' => $puzzleId]));

        // The organiser's normal add: refused exactly as before
        $refusal = $this->refusalOf(fn () => $this->bus()->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $puzzleId,
            competitionId: null,
            time: '00:41:17',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        )));
        self::assertInstanceOf(PuzzleNotRevealedYet::class, $refusal);
        self::assertFalse($this->db()->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE puzzle_id = :id', ['id' => $puzzleId]));
    }

    public function testTheOwnerSeesItNamedAndACoPuzzlerWhoMayNotSeeThePuzzleSeesItMasked(): void
    {
        [$puzzleId, $name] = $this->secretPuzzle();
        $revealsAt = $this->revealOf($puzzleId);
        self::assertNotNull($revealsAt);
        $coPuzzler = PlayerFixture::PLAYER_WITH_FAVORITES;
        $id = $this->saveHidden(playerId: self::ORGANISER, puzzleId: $puzzleId, payloadOverrides: [
            'groupPlayers' => ['#' . self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $coPuzzler]))],
        ]);

        // The owner: named, waiting for the reveal (its moment in the round's zone)
        $row = $this->ownRows(self::ORGANISER)[$id];
        self::assertFalse($row->secretPuzzle);
        self::assertSame($name, $row->puzzleName);
        self::assertTrue($row->waitsForReveal);
        self::assertEquals($revealsAt, $row->revealsAt);

        $own = $this->ownBlockOf(self::ORGANISER);
        self::assertStringContainsString($name, $own);
        self::assertStringContainsString('Hidden until the puzzle is revealed (', $this->badgeOf($own));

        // The co-puzzler: masked - no name, picture, puzzle id nor the reveal's moment (it names the round)
        $masked = $this->ownRows($coPuzzler)[$id];
        self::assertTrue($masked->secretPuzzle);
        self::assertFalse($masked->waitsForReveal);
        self::assertNull($masked->revealsAt);

        $block = $this->ownBlockOf($coPuzzler);
        self::assertStringContainsString('data-hidden-result-id="' . $id . '"', $block);
        self::assertStringContainsString('A puzzle kept secret for now', $block);
        self::assertStringNotContainsString($name, $block);
        self::assertStringNotContainsString($puzzleId, $block);
        self::assertStringNotContainsString('<img', $block);
        self::assertStringNotContainsString('revealed', $block);
    }

    public function testTheAddFormOffersToSaveItHiddenUntilTheReveal(): void
    {
        [$puzzleId, $name] = $this->secretPuzzle();
        $url = '/en/puzzle-add/' . $puzzleId;
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('you can save your result now with “Don\'t show this result yet”', $crawler->filter('[data-secret-puzzle-notice]')->text());
        // The switch the offer points to is on the page
        self::assertCount(1, $crawler->filter('input[type="checkbox"][name="hidden_until[on]"]'));
        $form = [
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $puzzleId,
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '17',
            'finishedAt' => '14.10.2026',
            'comment' => 'Tested before the event',
            'collection' => '__system_collection__',
        ];
        $timeId = (string) $crawler->filter('input[name="time_id"]')->attr('value');

        // Without the switch: refused as always, everything kept, nothing saved
        $this->browser->request('POST', $url, ['puzzle_add_form' => $form, 'time_id' => $timeId]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This puzzle is still secret until', (string) $this->browser->getResponse()->getContent());
        self::assertFalse($this->hiddenExists($timeId));

        // With it: a waiting row - at the round's start, 10 minutes before the reveal
        $this->browser->request('POST', $url, [
            'puzzle_add_form' => $form,
            'hidden_until' => ['on' => '1', 'mode' => 'round', 'round' => CompetitionApiFixture::ROUND_FUTURE],
            'time_id' => $timeId,
        ]);
        self::assertResponseRedirects('/en/my-profile#hidden-results');
        self::assertTrue($this->hiddenExists($timeId));
        self::assertNull($this->resultRow($timeId));
        self::assertSame(CompetitionApiFixture::ROUND_FUTURE, $this->hiddenRow($timeId)['release_round_id'] ?? null);

        $this->browser->followRedirects();
        $crawler = $this->browser->request('GET', '/en/my-profile');
        $this->browser->followRedirects(false);
        self::assertStringContainsString('Saved. Hidden until the puzzle is revealed (', $crawler->text());
        self::assertStringContainsString($name, $crawler->filter('#hidden-results')->text());
    }

    public function testTheOrganisersStopwatchIsSavedHiddenAndFinished(): void
    {
        [$puzzleId] = $this->secretPuzzle();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, self::ORGANISER);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($player);
        self::assertNotNull($puzzle);
        $stopwatch = new Stopwatch(Uuid::uuid7(), $player, $puzzle);
        $stopwatch->start($this->clock()->now()->modify('-41 minutes'));
        $entityManager->persist($stopwatch);
        $entityManager->flush();
        $entityManager->clear();
        $url = '/en/save-stopwatch/' . $stopwatch->id->toString();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $crawler = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('you can save your result now with', $crawler->filter('[data-secret-puzzle-notice]')->text());
        self::assertCount(1, $crawler->filter('input[type="checkbox"][name="hidden_until[on]"]'));
        $timeId = (string) $crawler->filter('input[name="time_id"]')->attr('value');

        $this->browser->request('POST', $url, [
            'puzzle_add_form' => [
                '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => $puzzleId,
                'timeHours' => '0',
                'timeMinutes' => '41',
                'timeSeconds' => '0',
                'finishedAt' => '14.10.2026',
                'collection' => '__system_collection__',
            ],
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            'time_id' => $timeId,
        ]);

        self::assertResponseRedirects('/en/my-profile#hidden-results');
        self::assertTrue($this->hiddenExists($timeId));
        self::assertNull($this->resultRow($timeId));
        self::assertSame('finished', $this->db()->fetchOne('SELECT status FROM stopwatch WHERE id = :id', ['id' => $stopwatch->id->toString()]));
    }

    public function testWhoMayNotSeeItGetsNoFormAndSavesNothing(): void
    {
        [$puzzleId, $name] = $this->secretPuzzle();
        // The organiser's request ends here, as in production. Without it, the records the setup logged stay in the
        // debug logger, and the debug error page (a test-only page) of Symfony 8.2 prints their whole context - the
        // parameters of the puzzle's INSERT, its name among them (8.1 listed the record without its parameters)
        self::getContainer()->get('services_resetter')->reset();
        TestingLogin::asPlayer($this->browser, self::OTHER);

        $this->browser->request('GET', '/en/puzzle-add/' . $puzzleId);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString($name, (string) $this->browser->getResponse()->getContent());

        // The plain form with the secret puzzle's id typed in and the switch on: nothing saved, nothing named
        $crawler = $this->browser->request('GET', '/en/puzzle-add');
        self::assertResponseIsSuccessful();
        $timeId = (string) $crawler->filter('input[name="time_id"]')->attr('value');
        $this->browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [
                '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => $puzzleId,
                'timeHours' => '0',
                'timeMinutes' => '41',
                'timeSeconds' => '17',
                'finishedAt' => '14.10.2026',
                'collection' => '__system_collection__',
            ],
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            'time_id' => $timeId,
        ]);
        self::assertGreaterThanOrEqual(400, $this->browser->getResponse()->getStatusCode());
        self::assertStringNotContainsString($name, (string) $this->browser->getResponse()->getContent());
        self::assertFalse($this->hiddenExists($timeId));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM hidden_result WHERE puzzle_id = :id', ['id' => $puzzleId]));
        self::assertNull($this->resultRow($timeId));
    }

    public function testTheApiSavesItHiddenForTheOrganiserAndTellsItWaitsForTheReveal(): void
    {
        [$puzzleId, $name] = $this->secretPuzzle();
        $revealsAt = $this->revealOf($puzzleId);
        self::assertNotNull($revealsAt);

        // Anybody else: a 404, as if the puzzle did not exist - nothing saved, nothing named
        $this->asPat(self::OTHER);
        $this->apiCreate(['puzzle_id' => $puzzleId, 'time' => '55:00', 'hidden_until' => '2026-10-15T10:00:00Z']);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString($name, (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM hidden_result WHERE puzzle_id = :id', ['id' => $puzzleId]));

        // Without hidden_until the organiser is refused too (the shown save waits for the reveal)
        $this->asPat(self::ORGANISER);
        $this->apiCreate(['puzzle_id' => $puzzleId, 'time' => '55:00']);
        self::assertResponseStatusCodeSame(409);

        // The organiser, hidden: saved, the moment kept as chosen
        $body = $this->apiCreate(['puzzle_id' => $puzzleId, 'time' => '55:00', 'hidden_until' => '2026-10-15T10:00:00Z']);
        self::assertResponseStatusCodeSame(201);
        $id = self::text($body['time_id'] ?? null);
        self::assertSame('2026-10-15T10:00:00+00:00', $body['hidden_until'] ?? null);
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);
        self::assertNull($this->resultRow($id));

        // The list tells the organiser it waits for the reveal, and when
        $this->browser->request('GET', '/api/v1/me/hidden-results');
        self::assertResponseIsSuccessful();
        $list = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($list);
        $row = null;

        foreach (is_array($list['hidden_results'] ?? null) ? $list['hidden_results'] : [] as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $id) {
                $row = $candidate;
            }
        }

        self::assertIsArray($row, 'The row is listed');
        self::assertFalse($row['secret_puzzle']);
        self::assertSame($puzzleId, $row['puzzle_id']);
        self::assertTrue($row['waits_for_reveal']);
        self::assertSame($revealsAt->setTimezone(new \DateTimeZone('UTC'))->format('c'), $row['reveals_at']);

        // Release now: it waits for the reveal, as on the website
        $this->browser->request('PATCH', '/api/v1/me/hidden-results/' . $id, server: ['CONTENT_TYPE' => 'application/merge-patch+json'], content: '{"release_now": true}');
        self::assertResponseIsSuccessful();
        $patched = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($patched);
        self::assertSame('waiting', $patched['status']);
        self::assertNull($this->resultRow($id));
    }

    /**
     * A puzzle created for ROUND_FUTURE as a secret by its organiser (PLAYER_REGULAR) - automatic reveal unless told.
     *
     * @return array{string, string} the puzzle's id and name
     */
    private function secretPuzzle(RoundPuzzleReveal $reveal = RoundPuzzleReveal::Automatic): array
    {
        $roundPuzzleId = Uuid::uuid7();
        $name = 'Organiser Test ' . substr($roundPuzzleId->toString(), -8);

        $this->bus()->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: CompetitionApiFixture::ROUND_FUTURE,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: $name,
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf(CompetitionApiFixture::ROUND_FUTURE),
        ));

        if ($reveal !== RoundPuzzleReveal::Automatic) {
            $this->bus()->dispatch(new ChangeRoundPuzzleReveal($roundPuzzleId->toString(), PuzzleHideMode::Entirely, $reveal, null));
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $roundPuzzle = $entityManager->find(CompetitionRoundPuzzle::class, $roundPuzzleId->toString());
        self::assertNotNull($roundPuzzle);
        $puzzleId = $roundPuzzle->puzzle->id->toString();
        $entityManager->clear();

        return [$puzzleId, $name];
    }

    private function asPat(string $playerId): void
    {
        $this->browser->getCookieJar()->clear();
        PatTestHelper::addBearerToken($this->browser, PatTestHelper::createToken($this->browser, $playerId));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function apiCreate(array $input): array
    {
        $this->browser->request('POST', '/api/v1/me/solving-times', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($input));
        $decoded = json_decode((string) $this->browser->getResponse()->getContent(), true);
        /** @var array<string, mixed> $body */
        $body = is_array($decoded) ? $decoded : [];

        return $body;
    }

    private function revealOf(string $puzzleId): null|DateTimeImmutable
    {
        $reveal = self::getContainer()->get(SecretPuzzleAccess::class)->pendingReveal($puzzleId);
        self::assertNotNull($reveal, 'The puzzle is secret');

        return $reveal->revealsAt;
    }

    private function roundPuzzleIdOf(string $puzzleId): string
    {
        return self::text($this->db()->fetchOne('SELECT id FROM competition_round_puzzle WHERE puzzle_id = :id', ['id' => $puzzleId]));
    }

    /**
     * @return list<ReleaseHiddenResultWhenDue>
     */
    private function releaseMessagesOf(string $id, null|DateTimeImmutable $dueAt = null): array
    {
        $messages = [];

        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof ReleaseHiddenResultWhenDue && $message->hiddenResultId === $id && ($dueAt === null || $message->dueAt->getTimestamp() === $dueAt->getTimestamp())) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    private function liveMessageOf(string $id, DateTimeImmutable $dueAt): ReleaseHiddenResultWhenDue
    {
        $messages = $this->releaseMessagesOf($id, $dueAt);
        self::assertCount(1, $messages, 'One delayed message for ' . $dueAt->format('Y-m-d H:i:s'));

        return $messages[0];
    }

    private function handleLiveMessage(string $id, DateTimeImmutable $dueAt): void
    {
        $this->handle($this->liveMessageOf($id, $dueAt));
    }

    private function handle(ReleaseHiddenResultWhenDue $message): void
    {
        (self::getContainer()->get(ReleaseHiddenResultWhenDueHandler::class))($message);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function sweep(): string
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find('myspeedpuzzling:release-hidden-results'));
        $tester->execute([]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $tester->getDisplay();
    }

    private function release(string $id, bool $evenIfNotDue = false): mixed
    {
        $envelope = $this->bus()->dispatch(new ReleaseHiddenResult($id, $evenIfNotDue));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    /**
     * @return array<string, \SpeedPuzzling\Web\Results\HiddenResultRow>
     */
    private function ownRows(string $playerId): array
    {
        $rows = [];

        foreach (self::getContainer()->get(GetHiddenResults::class)->forPlayer($playerId) as $row) {
            $rows[$row->id] = $row;
        }

        return $rows;
    }

    private function ownBlockOf(string $playerId): string
    {
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, $playerId);
        $crawler = $this->browser->request('GET', '/en/player-profile/' . $playerId);
        self::assertResponseIsSuccessful();
        $block = $crawler->filter('#hidden-results');
        self::assertCount(1, $block);

        return (string) $block->outerHtml();
    }

    private function badgeOf(string $block): string
    {
        self::assertSame(1, preg_match('~data-testid="hidden-result-badge">(.*?)</span>~s', $block, $match));

        return trim($match[1]);
    }

    private function hiddenExists(string $id): bool
    {
        return $this->hiddenRow($id) !== null;
    }

    private function captureLogs(): TestHandler
    {
        $handler = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($handler);

        return $handler;
    }
}
