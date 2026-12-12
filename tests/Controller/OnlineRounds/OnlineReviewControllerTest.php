<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaConsentWithdrawal;
use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The review of an online round (online_review, online_review_entry, online_review_confirm - docs/features/
 * online-competitions/README.md §5.9, stream C2): who may review (COMPETITION_RESULTS_ENTRY and ONLINE_ROUNDS_MANAGE -
 * a results-only referee is not one of them: the evidence photos stay with the organisers), the list and one
 * participant's evidence as JSON, and the confirmation - JSON, the stateless CSRF header, the official result written
 * and announced to the other pages after the commit, every refusal answered with its reason.
 */
final class OnlineReviewControllerTest extends WebTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string PAGE = '/en/online-rounds/' . self::ROUND . '/review';
    private const string ENTRY = '/en/online-rounds/' . self::ROUND . '/review/' . self::OLIVIA;
    private const string CONFIRM = '/en/online-rounds/' . self::ROUND . '/review/' . self::OLIVIA . '/confirm';
    private const string GAP = '/en/online-rounds/' . self::ROUND . '/review/' . self::OLIVIA . '/gap';
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string REFEREE = PlayerFixture::PLAYER_WITH_FAVORITES;

    /**
     * @return iterable<string, array{null|string, int, int}>
     */
    public static function whoMayReview(): iterable
    {
        // player => [page status, JSON status]
        yield 'admin' => [PlayerFixture::PLAYER_ADMIN, 200, 200];
        yield 'organiser' => [self::ORGANISER, 200, 200];
        // A referee has no COMPETITION_EDIT
        yield 'referee' => [self::REFEREE, 403, 403];
        yield 'other player' => [PlayerFixture::PLAYER_REGULAR, 403, 403];
        yield 'guest' => [null, 302, 401];
    }

    #[DataProvider('whoMayReview')]
    public function testWhoMayReview(null|string $playerId, int $pageStatus, int $jsonStatus): void
    {
        $browser = self::createClient();
        $this->makeOrganiserAndReferee($browser);

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame($pageStatus);

        $browser->request('GET', self::PAGE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame($jsonStatus);

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame($jsonStatus);

        $this->post($browser, self::CONFIRM, ['momentMs' => null, 'source' => 'reviewer', 'pieces' => 100, 'seenResult' => null]);
        self::assertSame($jsonStatus === 200 ? 422 : $jsonStatus, $browser->getResponse()->getStatusCode(), 'nothing to confirm before the start - but only those who may are told so');

        // The G key's mark (stream RG): the same rights as a confirmation
        $this->post($browser, self::GAP, ['eventId' => Uuid::uuid7()->toString(), 'gap' => true]);
        self::assertSame($jsonStatus === 200 ? 422 : $jsonStatus, $browser->getResponse()->getStatusCode(), 'no such moment - but only those who may are told so');
    }

    public function testThePageCarriesTheListAndItsAddresses(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_234_567);

        $crawler = $browser->request('GET', self::PAGE . '?participant=' . self::OLIVIA);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $root = $crawler->filter('[data-controller="online-review"]');
        self::assertSame(self::OLIVIA, $root->attr('data-online-review-selected-value'));

        $urls = json_decode((string) $root->attr('data-online-review-urls-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($urls);
        self::assertSame('/en/online-rounds/' . self::ROUND . '/review/' . Uuid::NIL . '/confirm', $urls['confirm'] ?? null);
        self::assertSame('/en/online-rounds/' . self::ROUND . '/review/' . Uuid::NIL . '/gap', $urls['gap'] ?? null);

        $state = json_decode($crawler->filter('[data-online-review-target="initialState"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['entries'] ?? null);
        self::assertIsArray($state['round'] ?? null);
        self::assertIsArray($state['mercure'] ?? null);
        self::assertSame(['Arthur Anonymous', 'Olivia Online'], array_column($state['entries'], 'name'));
        self::assertSame(3000, $state['round']['piecesTotal'] ?? null);
        self::assertSame(['/round-results/' . self::ROUND, '/round-stopwatch/' . self::ROUND], $state['mercure']['topics'] ?? null);
        // Detection off: the Phase 1 review - taps only, no G
        self::assertSame('off', $state['round']['detection'] ?? null);
        self::assertCount(0, $crawler->filter('[data-online-review-target="gapButton"]'));
        self::assertSame('Finished taps', $crawler->filter('[data-online-review-target="finishPanel"] h3')->text());
        // G marks taps in every round - "Not a gap" is there, hidden until a marked moment is shown
        $notGap = $crawler->filter('[data-online-review-target="notGapButton"]');
        self::assertCount(1, $notGap);
        self::assertNotNull($notGap->attr('hidden'));
        self::assertSame('Not a gap', $notGap->text());
    }

    public function testTheListSaysWhatToLookAt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        // 58 minutes 20 seconds into the hour
        $startMs = $this->startOnlineRound(3500);
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        // Recorded 47:12.345 in, arrived 95 s later while her phone kept sending
        $tapMs = $startMs + (47 * 60 + 12) * 1000 + 345;
        $this->phoneEvent($olivia, OnlineEventType::PageHidden, $tapMs + 10_000, receivedAtMs: $tapMs + 12_000);
        $this->phoneEvent($olivia, OnlineEventType::PageVisible, $tapMs + 25_000);
        // Stream RP: her page reloaded later in the round - a flag of its own
        $this->phoneEvent($olivia, OnlineEventType::PageReloaded, $tapMs + 200_000, ['goneMs' => 6_000, 'screen' => 'finished']);
        $this->finishTap($olivia, $tapMs, $tapMs + 95_000);
        $arthur = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_ANONYMOUS);
        $this->phoneEvent($arthur, OnlineEventType::TimeUpPieces, $startMs + 3_000_000, ['pieces' => 312, 'measure' => 'left']);
        $arthur->reportedPieces = 312;
        $arthur->reportedMeasure = OnlineUnfinishedMeasure::PiecesLeft;
        $this->entityManager()->flush();

        $browser->request('GET', self::PAGE, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $list = $this->json($browser);
        self::assertIsArray($list['entries']);
        [$arthurRow, $oliviaRow] = $list['entries'];
        self::assertIsArray($arthurRow);
        self::assertIsArray($oliviaRow);

        self::assertSame('needs_look', $oliviaRow['status']);
        self::assertSame(['kind' => 'finished', 'momentMs' => $tapMs, 'seconds' => 47 * 60 + 12], array_intersect_key((array) $oliviaRow['suggestion'], ['kind' => true, 'momentMs' => true, 'seconds' => true]));
        self::assertNull($oliviaRow['official']);
        self::assertSame(1, $oliviaRow['taps']);
        self::assertContains(['code' => 'arrived_late', 'count' => 1, 'seconds' => 95], (array) $oliviaRow['flags']);
        self::assertContains(['code' => 'page_hidden', 'count' => 1, 'seconds' => 15], (array) $oliviaRow['flags']);
        self::assertContains(['code' => 'page_reloaded', 'count' => 1, 'seconds' => null], (array) $oliviaRow['flags']);

        self::assertSame('unfinished', $arthurRow['status']);
        self::assertIsArray($arthurRow['suggestion']);
        self::assertSame(2688, $arthurRow['suggestion']['piecesPlaced'] ?? null);
        self::assertSame(['measure' => 'left', 'pieces' => 312], $arthurRow['suggestion']['reported'] ?? null);
    }

    public function testOneParticipantsEvidence(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapMs = $startMs + 1_000_000;
        $tapId = $this->finishTap($olivia, $tapMs);
        $burst = $this->evidence($olivia, OnlineMediaKind::Burst, $tapMs, $tapId, self::burstManifest($tapMs));
        $this->evidence($olivia, OnlineMediaKind::Button, $tapMs + 40, $tapId);
        $this->evidence($olivia, OnlineMediaKind::Periodic, $startMs + 30_000);
        $pending = $this->evidence($olivia, OnlineMediaKind::Periodic, $startMs + 60_000, uploaded: false);
        $neverArrived = $this->evidence($olivia, OnlineMediaKind::Periodic, $startMs + 90_000, uploaded: false);
        $neverArrived->markAbandoned(TestClock::now());
        $this->entityManager()->flush();

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $detail = $this->json($browser);

        self::assertIsArray($detail['entry']);
        self::assertIsArray($detail['round']);
        self::assertSame(self::OLIVIA, $detail['entry']['participantId']);
        self::assertSame($startMs, $detail['round']['startedAtMs'] ?? null);

        self::assertIsArray($detail['taps']);
        self::assertCount(1, $detail['taps']);
        self::assertSame(['eventId' => $tapId, 'momentMs' => $tapMs, 'undone' => false, 'position' => 'in_round', 'seconds' => 1000], array_intersect_key((array) $detail['taps'][0], ['eventId' => true, 'momentMs' => true, 'undone' => true, 'position' => true, 'seconds' => true]));

        // The fixture's consent, ready and the tap - in order
        self::assertIsArray($detail['events']);
        self::assertSame(['consent.given', 'device.ready', 'finish.button'], array_column($detail['events'], 'type'));

        self::assertIsArray($detail['media']);
        $media = array_column($detail['media'], null, 'id');
        self::assertIsArray($media[$burst->id->toString()] ?? null);
        $burstMedia = $media[$burst->id->toString()];
        self::assertSame('burst', $burstMedia['kind']);
        self::assertSame($tapId, $burstMedia['relatedEventId']);
        self::assertIsArray($burstMedia['manifest']);
        self::assertCount(101, $burstMedia['manifest']);
        self::assertIsString($burstMedia['url']);
        self::assertStringStartsWith(FakeOnlineMediaStorage::BASE_URL . '/primary/online/', $burstMedia['url']);
        self::assertStringContainsString('X-Fake-Expires=900', $burstMedia['url']);
        // Not uploaded yet - listed, never hidden
        self::assertIsArray($media[$pending->id->toString()] ?? null);
        self::assertTrue($media[$pending->id->toString()]['pending']);
        self::assertFalse($media[$pending->id->toString()]['abandoned']);
        self::assertArrayHasKey('url', $media[$pending->id->toString()]);
        self::assertNull($media[$pending->id->toString()]['url']);
        // Never arrived, never will (the phone gave its URL up) - listed as such, not as pending
        self::assertIsArray($media[$neverArrived->id->toString()] ?? null);
        self::assertFalse($media[$neverArrived->id->toString()]['pending']);
        self::assertTrue($media[$neverArrived->id->toString()]['abandoned']);
        self::assertNull($media[$neverArrived->id->toString()]['url']);
        self::assertFalse($burstMedia['pending']);
        self::assertFalse($burstMedia['abandoned']);
        self::assertCount(6, $detail['media'], 'with the fixture\'s empty mat');
    }

    /**
     * After a Reset the review's timeline keeps the earlier run apart: its "Saw GO", its tap and its photos are marked
     * `earlierRun`, this run's moments (a phone readied again after the Reset included) are not
     */
    public function testTheMomentsOfARunBeforeAResetAreMarkedApart(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $oldStartMs = $startMs - 900_000;
        $oldGo = $this->phoneEvent($olivia, OnlineEventType::StartSeen, $oldStartMs + 200, ['lateMs' => 200, 'startedAtMs' => $oldStartMs]);
        $oldTap = $this->finishTap($olivia, $oldStartMs + 300_000);
        $oldPhoto = $this->evidence($olivia, OnlineMediaKind::Periodic, $oldStartMs + 60_000);
        $readyAgain = $this->phoneEvent($olivia, OnlineEventType::DeviceReady, $startMs - 30_000);
        $go = $this->phoneEvent($olivia, OnlineEventType::StartSeen, $startMs + 150, ['lateMs' => 150, 'startedAtMs' => $startMs]);
        $photo = $this->evidence($olivia, OnlineMediaKind::Periodic, $startMs + 30_000);
        $this->entityManager()->flush();

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $detail = $this->json($browser);
        self::assertIsArray($detail['events']);
        $earlier = array_column($detail['events'], 'earlierRun', 'id');
        self::assertTrue($earlier[$oldGo]);
        self::assertTrue($earlier[$oldTap]);
        self::assertFalse($earlier[$readyAgain]);
        self::assertFalse($earlier[$go]);
        self::assertIsArray($detail['media']);
        $earlierMedia = array_column($detail['media'], 'earlierRun', 'id');
        self::assertTrue($earlierMedia[$oldPhoto->id->toString()]);
        self::assertFalse($earlierMedia[$photo->id->toString()]);
        // The old tap never counts in this run: listed as before the start, as before
        self::assertIsArray($detail['taps']);
        self::assertSame([$oldTap => 'before_start'], array_column($detail['taps'], 'position', 'eventId'));
    }

    /**
     * Phase 2, detection on: the review lists the raised hands next to the taps (each with its photo and burst), the
     * suggestion is the first raise, and the reviewer confirms a raise as `detection` - its detection error then 0
     */
    /**
     * The person withdrew their consent and their photos went (media-consent-withdrawal.md) while the entry still waits
     * for its review: the review shows the entry and its taps without any evidence
     */
    public function testAnEntryWhosePhotosWereDeletedOnAWithdrawal(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapMs = $startMs + 1_000_000;
        $tapId = $this->finishTap($olivia, $tapMs);
        $this->evidence($olivia, OnlineMediaKind::Button, $tapMs + 40, $tapId);
        $this->entityManager()->flush();

        $browser->getContainer()->get(OnlineMediaConsentWithdrawal::class)->withdraw(self::OLIVIA);

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $browser->request('GET', self::PAGE . '?participant=' . self::OLIVIA);
        self::assertResponseIsSuccessful();
    }

    public function testWithDetectionOnTheReviewerConfirmsRaisedHands(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->detectionMode(OnlineDetectionMode::On);
        $startMs = $this->startOnlineRound();
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $raiseMs = $startMs + 1_000_345;
        $raiseId = $this->finishCandidate($olivia, $raiseMs, ['score' => 0.91, 'view' => 'topDown']);
        $photo = $this->evidence($olivia, OnlineMediaKind::Candidate, $raiseMs + 300, $raiseId);
        $burst = $this->evidence($olivia, OnlineMediaKind::Burst, $raiseMs, $raiseId, self::burstManifest($raiseMs));
        $tapMs = $raiseMs + 2_100;
        $this->finishTap($olivia, $tapMs);

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $detail = $this->json($browser);
        self::assertIsArray($detail['round']);
        self::assertSame('on', $detail['round']['detection'] ?? null);
        self::assertIsArray($detail['candidates']);
        self::assertCount(1, $detail['candidates']);
        self::assertSame([
            'eventId' => $raiseId,
            'momentMs' => $raiseMs,
            'position' => 'in_round',
            'seconds' => 1000,
            'heldMs' => 520,
            'score' => 0.91,
            'view' => 'topDown',
            'mode' => 'on',
            'machineVersion' => 1,
        ], array_intersect_key((array) $detail['candidates'][0], array_flip(['eventId', 'momentMs', 'position', 'seconds', 'heldMs', 'score', 'view', 'mode', 'machineVersion'])));
        self::assertIsArray($detail['entry']);
        self::assertSame(1, $detail['entry']['candidates']);
        self::assertSame(['kind' => 'finished', 'momentMs' => $raiseMs, 'tapEventId' => null, 'source' => 'detection', 'candidateEventId' => $raiseId], array_intersect_key((array) $detail['entry']['suggestion'], array_flip(['kind', 'momentMs', 'tapEventId', 'source', 'candidateEventId'])));
        self::assertIsArray($detail['media']);
        $related = array_column(array_filter($detail['media'], static fn (mixed $media): bool => is_array($media) && ($media['relatedEventId'] ?? null) === $raiseId), 'kind', 'id');
        // By the moment they were taken: the burst from the raise on, the sharpest photo of the raised window after it
        self::assertSame([$burst->id->toString() => 'burst', $photo->id->toString() => 'candidate'], $related);

        $this->post($browser, self::CONFIRM, ['momentMs' => $raiseMs, 'source' => 'detection', 'pieces' => null, 'seenResult' => null]);

        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertSame('detection', $answer['source']);
        self::assertSame(['seconds' => 1000], $answer['result']);
        self::assertIsArray($answer['entry']);
        self::assertSame(['momentMs' => $raiseMs, 'source' => 'detection', 'adjustmentMs' => -2_100, 'detectionErrorMs' => 0], array_intersect_key((array) $answer['entry']['confirmed'], array_flip(['momentMs', 'source', 'adjustmentMs', 'detectionErrorMs'])));

        // A tap's moment is no detection - refused, nothing recorded at that moment as a candidate
        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'detection', 'pieces' => null, 'seenResult' => ['seconds' => 1000]]);
        self::assertResponseStatusCodeSame(422);

        // The page: the moments are raised hands and taps, G moves on
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-review-target="gapButton"]'));
        self::assertStringContainsString('G the photo shows a gap', $crawler->filter('.online-review')->text());
        self::assertStringContainsString('Finish - raised hands and taps', $crawler->filter('[data-online-review-target="finishPanel"] h3')->text());
    }

    /**
     * `shadow` (stream P2F, README §5.7): the detection stays invisible to the reviewer as to the participant - the
     * detail lists taps only (no candidate, no candidate photo or burst, no detector report), the row has no detection
     * error, G steps through the taps as in `off`, a detected moment is refused; the accuracy report still has it all
     */
    public function testInAShadowRoundTheReviewerSeesTheTapsOnly(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->detectionMode(OnlineDetectionMode::Shadow);
        $startMs = $this->startOnlineRound();
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $raiseMs = $startMs + 1_000_345;
        $raiseId = $this->finishCandidate($olivia, $raiseMs, ['mode' => 'shadow']);
        $this->evidence($olivia, OnlineMediaKind::Candidate, $raiseMs + 300, $raiseId);
        $this->evidence($olivia, OnlineMediaKind::Burst, $raiseMs, $raiseId, self::burstManifest($raiseMs));
        $detectorId = $this->phoneEvent($olivia, OnlineEventType::DetectorChanged, $startMs + 5_000, ['state' => 'ready', 'running' => true, 'reason' => null, 'view' => 'angled']);
        $tapMs = $raiseMs + 2_100;
        $tapId = $this->finishTap($olivia, $tapMs);
        $tapBurst = $this->evidence($olivia, OnlineMediaKind::Burst, $tapMs, $tapId, self::burstManifest($tapMs));

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $detail = $this->json($browser);
        self::assertIsArray($detail['round']);
        self::assertSame('shadow', $detail['round']['detection'] ?? null);
        self::assertSame([], $detail['candidates']);
        self::assertIsArray($detail['entry']);
        self::assertSame(0, $detail['entry']['candidates']);
        self::assertSame(['tapEventId' => $tapId, 'source' => 'button', 'candidateEventId' => null], array_intersect_key((array) $detail['entry']['suggestion'], array_flip(['tapEventId', 'source', 'candidateEventId'])));
        self::assertIsArray($detail['events']);
        $eventIds = array_column($detail['events'], 'id');
        self::assertContains($tapId, $eventIds);
        self::assertNotContains($raiseId, $eventIds);
        self::assertNotContains($detectorId, $eventIds);
        self::assertIsArray($detail['media']);
        self::assertSame([], array_values(array_filter($detail['media'], static fn (mixed $media): bool => is_array($media) && (($media['relatedEventId'] ?? null) === $raiseId || $media['kind'] === 'candidate'))));
        self::assertContains($tapBurst->id->toString(), array_column($detail['media'], 'id'), 'the tap\'s burst stays');

        // A detected moment can not be confirmed; the tap can
        $this->post($browser, self::CONFIRM, ['momentMs' => $raiseMs, 'source' => 'detection', 'pieces' => null, 'seenResult' => null]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('detection_not_shown', $this->json($browser)['error']);
        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => null]);
        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertIsArray($answer['entry']);
        self::assertIsArray($answer['entry']['confirmed']);
        self::assertNull($answer['entry']['confirmed']['detectionErrorMs'], 'the row says nothing of the detection');
        self::assertSame(0, $answer['entry']['candidates']);

        // G (stream RG): the tap is marked, the hidden raise answers as unknown - a mark on it (an earlier run with
        // detection on) is never listed either
        $this->post($browser, self::GAP, ['eventId' => $raiseId, 'gap' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('moment_not_found', $this->json($browser)['error']);
        $this->post($browser, self::GAP, ['eventId' => $tapId, 'gap' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame([$tapId], $this->json($browser)['gaps']);
        $browser->getContainer()->get(Connection::class)->insert('online_review_moment_verdict', [
            'id' => Uuid::uuid7()->toString(),
            'online_entry_id' => $olivia->id->toString(),
            'event_id' => $raiseId,
            'verdict' => 'gap',
            'marked_at' => '2026-10-14 10:00:00',
        ]);
        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame([$tapId], $this->json($browser)['gaps']);
        $this->post($browser, self::GAP, ['eventId' => $tapId, 'gap' => false]);
        self::assertSame([], $this->json($browser)['gaps']);

        // The page: taps only, G as in `off`
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-online-review-target="gapButton"]'));
        self::assertStringNotContainsString('G the photo shows a gap', $crawler->filter('.online-review')->text());
        self::assertStringContainsString('Finished taps', $crawler->filter('[data-online-review-target="finishPanel"] h3')->text());
    }

    /**
     * Stream RG - G stored: the moment G leaves is marked (once, whoever presses it again), the detail lists the marks
     * after a reload, "Not a gap" takes one back; only the participant's own moments - every refusal with its reason
     */
    public function testGMarksTheMomentAndTheDetailListsTheMarks(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->detectionMode(OnlineDetectionMode::On);
        $startMs = $this->startOnlineRound();
        $olivia = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $earlyId = $this->finishCandidate($olivia, $startMs + 900_000);
        $raiseId = $this->finishCandidate($olivia, $startMs + 1_000_000);
        $tapId = $this->finishTap($olivia, $startMs + 1_001_500);
        $arthurTap = $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_ANONYMOUS), $startMs + 1_200_000);

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame([], $this->json($browser)['gaps']);

        $this->post($browser, self::GAP, ['eventId' => strtoupper($earlyId), 'gap' => true]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $answer = $this->json($browser);
        self::assertSame(['status' => 'marked', 'eventId' => $earlyId, 'gap' => true, 'gaps' => [$earlyId]], array_diff_key($answer, ['entry' => true]));
        // The row as it is now: a raise marked as a gap is never suggested - the next one is
        self::assertIsArray($answer['entry']);
        self::assertIsArray($answer['entry']['suggestion']);
        self::assertSame($raiseId, $answer['entry']['suggestion']['candidateEventId']);

        // Again (a lost answer, a second G): nothing changes
        $this->post($browser, self::GAP, ['eventId' => $earlyId, 'gap' => true]);
        self::assertSame(['status' => 'unchanged', 'eventId' => $earlyId, 'gap' => true, 'gaps' => [$earlyId]], array_diff_key($this->json($browser), ['entry' => true]));

        $this->post($browser, self::GAP, ['eventId' => $tapId, 'gap' => true]);
        self::assertSame([$earlyId, $tapId], $this->json($browser)['gaps']);

        // A reload: the detail lists them, in time; nothing else of the participant changed
        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        $detail = $this->json($browser);
        self::assertSame([$earlyId, $tapId], $detail['gaps']);
        self::assertIsArray($detail['entry']);
        self::assertSame('needs_look', $detail['entry']['status']);
        self::assertIsArray($detail['entry']['suggestion']);
        self::assertSame($raiseId, $detail['entry']['suggestion']['candidateEventId'], 'a raise marked as a gap is never suggested - the next one is');
        self::assertNull($detail['entry']['official']);

        // "Not a gap"
        $this->post($browser, self::GAP, ['eventId' => $tapId, 'gap' => false]);
        self::assertSame(['status' => 'unmarked', 'eventId' => $tapId, 'gap' => false, 'gaps' => [$earlyId]], array_diff_key($this->json($browser), ['entry' => true]));
        $this->post($browser, self::GAP, ['eventId' => $raiseId, 'gap' => false]);
        self::assertSame('unchanged', $this->json($browser)['status']);

        // Refused: another participant's moment, no moment at all, a body it cannot read
        foreach ([$arthurTap, Uuid::uuid7()->toString(), OnlineRoundsFixture::EVENT_READY_CONNECTED] as $eventId) {
            $this->post($browser, self::GAP, ['eventId' => $eventId, 'gap' => true]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(['error' => 'moment_not_found', 'message' => 'This is not one of the participant\'s raised hands or Finished taps - reload the page.'], $this->json($browser));
        }

        foreach ([['eventId' => $tapId], ['eventId' => $tapId, 'gap' => 'yes'], ['eventId' => 12, 'gap' => true]] as $body) {
            $this->post($browser, self::GAP, $body);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('invalid_verdict', $this->json($browser)['error']);
        }

        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame([$earlyId], $this->json($browser)['gaps']);
    }

    public function testAGapMarkNeedsJsonAndTheCsrfHeader(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $tapId = $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 600_000);

        $browser->request('POST', self::GAP, ['eventId' => $tapId, 'gap' => '1'], server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_CSRF_TOKEN' => 'csrf-token']);
        self::assertResponseStatusCodeSame(415);
        self::assertSame(['error' => 'json_required'], $this->json($browser));

        $this->post($browser, self::GAP, ['eventId' => $tapId, 'gap' => true], origin: 'https://elsewhere.example');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'invalid_csrf_token'], $this->json($browser));

        $browser->request('POST', self::GAP, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/'], content: json_encode(['eventId' => $tapId, 'gap' => true], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'invalid_csrf_token'], $this->json($browser));

        self::assertFalse($browser->getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM online_review_moment_verdict LIMIT 1'), 'nothing was marked');
    }

    public function testTheEntryAddressOpenedAsAPageLeadsToTheReview(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::ENTRY);

        self::assertResponseRedirects('/en/online-rounds/' . self::ROUND . '/review?participant=' . self::OLIVIA);
    }

    public function testAParticipantNotEnteredHasNoEntry(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/review/' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'entry_not_found'], $this->json($browser));
    }

    public function testConfirmingNeedsJsonAndTheCsrfHeader(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', self::CONFIRM, ['momentMs' => '1'], server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_CSRF_TOKEN' => 'csrf-token']);
        self::assertResponseStatusCodeSame(415);
        self::assertSame(['error' => 'json_required'], $this->json($browser));

        // From another site: the stateless token is refused
        $this->post($browser, self::CONFIRM, ['momentMs' => null, 'source' => 'reviewer', 'pieces' => 100, 'seenResult' => null], origin: 'https://elsewhere.example');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'invalid_csrf_token'], $this->json($browser));

        $browser->request('POST', self::CONFIRM, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/'], content: '{"momentMs": null, "source": "reviewer", "pieces": 100, "seenResult": null}');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'invalid_csrf_token'], $this->json($browser));
    }

    public function testAConfirmationWritesTheOfficialResultAndTellsTheOtherPages(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 1_000_345;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);
        $this->hub()->reset();

        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => null]);

        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertSame('applied', $answer['status']);
        self::assertSame(['seconds' => 1000], $answer['result']);
        self::assertSame($tapMs, $answer['momentMs']);
        self::assertSame('button', $answer['source']);
        self::assertIsArray($answer['entry']);
        self::assertSame('confirmed', $answer['entry']['status']);
        self::assertSame(['seconds' => 1000], $answer['entry']['official']);
        self::assertSame(['momentMs' => $tapMs, 'source' => 'button', 'adjustmentMs' => 0], array_intersect_key((array) $answer['entry']['confirmed'], ['momentMs' => true, 'source' => true, 'adjustmentMs' => true]));

        self::assertSame(1000, self::getContainer()->get(Connection::class)->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]));

        // After the commit, on the round's private results topic - the results desk, the live entry, other reviewers
        $updates = $this->hub()->getPublishedUpdates();
        self::assertNotEmpty($updates);
        self::assertContains('/round-results/' . self::ROUND, $updates[0]->getTopics());
        self::assertTrue($updates[0]->isPrivate());
        $payload = json_decode($updates[0]->getData(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('official_results.entries', $payload['type'] ?? null);

        // The same again: unchanged, nothing announced
        $this->hub()->reset();
        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('unchanged', $this->json($browser)['status']);
        self::assertSame([], $this->hub()->getPublishedUpdates());
    }

    /**
     * The results desk entered a result after the reviewer opened Olivia's evidence: the confirmation comes back as a
     * conflict with the result as it is now - nothing written, nothing announced; the review shows it and the reviewer
     * decides again
     */
    public function testAResultEnteredMeanwhileComesBackAsAConflict(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 1_000_345;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);

        // What the review showed: nothing official yet
        $browser->request('GET', self::ENTRY, server: ['HTTP_ACCEPT' => 'application/json']);
        $detail = $this->json($browser);
        self::assertIsArray($detail['entry']);
        self::assertArrayHasKey('official', $detail['entry']);
        self::assertNull($detail['entry']['official']);

        $this->enterAtTheResultsDesk(1234);
        $this->hub()->reset();

        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => $detail['entry']['official']]);

        self::assertResponseStatusCodeSame(409);
        $answer = $this->json($browser);
        self::assertSame('changed_meanwhile', $answer['error']);
        self::assertSame('Somebody else changed this meanwhile.', $answer['message']);
        self::assertSame(['seconds' => 1234], $answer['current']);
        self::assertIsArray($answer['entry']);
        self::assertSame(['seconds' => 1234], $answer['entry']['official']);
        self::assertSame('needs_look', $answer['entry']['status']);
        self::assertSame([], $this->hub()->getPublishedUpdates(), 'nothing changed - nothing to tell the other pages');
        self::assertSame(1234, $this->officialSeconds());

        // Decided again, knowing the desk's result
        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => ['seconds' => 1234]]);

        self::assertResponseIsSuccessful();
        self::assertSame('applied', $this->json($browser)['status']);
        self::assertSame(1000, $this->officialSeconds());
    }

    public function testTheResultTheReviewerSawIsRequired(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 600_000;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);

        $bodies = [
            'missing' => ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null],
            'not a result' => ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => ['seconds' => 'soon']],
            'two results' => ['momentMs' => $tapMs, 'source' => 'button', 'pieces' => null, 'seenResult' => ['seconds' => 1, 'piecesPlaced' => 2]],
        ];

        foreach ($bodies as $case => $body) {
            $this->post($browser, self::CONFIRM, $body);

            self::assertResponseStatusCodeSame(422, $case);
            self::assertSame('invalid_confirmation', $this->json($browser)['error'], $case);
        }

        self::assertNull($this->officialSeconds());
    }

    public function testARefusalIsAnsweredWithItsReason(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 600_000;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);

        // A moment the phone never recorded
        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs + 123, 'source' => 'reviewer', 'pieces' => null, 'seenResult' => null]);
        self::assertResponseStatusCodeSame(422);
        $answer = $this->json($browser);
        self::assertSame('moment_not_recorded', $answer['error']);
        self::assertSame('The participant\'s phone did not record this moment - pick their tap or a frame around it.', $answer['message']);

        // The official results' own rule: pieces placed stay below the puzzle's pieces
        $this->post($browser, self::CONFIRM, ['momentMs' => null, 'source' => 'reviewer', 'pieces' => 3000, 'seenResult' => null]);
        self::assertResponseStatusCodeSame(422);
        $answer = $this->json($browser);
        self::assertSame('invalid_pieces_placed', $answer['error']);
        self::assertSame('Pieces placed must be at least 1 and fewer than the puzzle has - a finished puzzle gets a time.', $answer['message']);

        // Not a number, not a source
        $this->post($browser, self::CONFIRM, ['momentMs' => '1792000000000', 'source' => 'button', 'pieces' => null, 'seenResult' => null]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_confirmation', $this->json($browser)['error']);
        $this->post($browser, self::CONFIRM, ['momentMs' => $tapMs, 'source' => 'guess', 'pieces' => null, 'seenResult' => null]);
        self::assertResponseStatusCodeSame(422);

        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]));
    }

    public function testARoundWithoutOnlineTimingHasNoReview(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/review');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/review', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'round_not_online'], $this->json($browser));
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);
        $browser->disableReboot();

        return $browser;
    }

    private function makeOrganiserAndReferee(KernelBrowser $browser): void
    {
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
        $connection->insert('competition_referee', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => self::COMPETITION,
            'player_id' => self::REFEREE,
            'added_by_id' => PlayerFixture::PLAYER_ADMIN,
            'added_at' => '2026-10-01 10:00:00',
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(KernelBrowser $browser, string $url, array $body, string $origin = 'http://localhost'): void
    {
        $browser->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => $origin,
            // BrowserKit would send the previous request's address - a page of our own site - as the Referer
            'HTTP_REFERER' => $origin . '/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The organiser types a time for Olivia at the results desk - the official results write path, as its page sends it
     */
    private function enterAtTheResultsDesk(int $seconds): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: self::ORGANISER,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: RoundEntryResult::none(),
                to: RoundEntryResult::finished($seconds),
            )],
        ));
    }

    private function officialSeconds(): null|int
    {
        $seconds = self::getContainer()->get(Connection::class)->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);

        return is_numeric($seconds) ? (int) $seconds : null;
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
