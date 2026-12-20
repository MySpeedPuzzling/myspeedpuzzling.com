<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunEvidence;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a host must have looked at before a solve recorded in advance is accepted - decided by the server from what arrived
 * and was checked, whatever the phone said (venue-parts.md §7)
 */
final class AdvanceRunEvidenceTest extends KernelTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private AdvanceRunScene $scene;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        $this->scene = $this->scene();
        $this->scene->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testACompleteRecordingIsAcceptedWithOneClick(): void
    {
        $run = $this->scene->filmed();

        self::assertSame([], $this->looks($run));
        self::assertSame(OnlineAdvanceRunStatus::Accepted, $this->scene->accept($run, looked: false)->status);
    }

    /**
     * The code beside the closed box proves the day: a phone's word that the picture is there is not enough
     */
    public function testARunWithoutACheckedBoxPictureNeedsALook(): void
    {
        $run = $this->scene->filmed();
        $this->uncheck($run, OnlineMediaKind::Start);

        self::assertSame(['box_checking'], $this->looks($run), 'reported a moment ago');
        self::assertSame(OnlineAdvanceRefused::NEEDS_A_LOOK, $this->refusal(fn () => $this->scene->accept($run, looked: false)));

        $this->scene->pass(AdvanceRunEvidence::CHECKED_WITHIN_SECONDS);
        self::assertSame(['box_missing'], $this->looks($run), 'the store never had it, or it was not as declared');
        self::assertSame(OnlineAdvanceRunStatus::Accepted, $this->scene->accept($run)->status);
    }

    /**
     * A box shown with an older code proves another day
     */
    public function testAPictureOfAnEarlierCodeIsNoBoxPicture(): void
    {
        $run = $this->scene->filmed();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_advance_run SET code_made_at = code_made_at + INTERVAL '1 minute' WHERE id = :run", ['run' => $run->id->toString()]);

        self::assertSame(['box_missing'], $this->looks($run));
    }

    /**
     * The host confirms what their page showed - not what came to light after it was opened
     */
    public function testWhatTheHostsPageDidNotSayIsAskedAgain(): void
    {
        $run = $this->scene->filmed(seconds: 600, holes: [[30, 66]]);
        $this->uncheck($run, OnlineMediaKind::Start);

        self::assertSame(OnlineAdvanceRefused::NEEDS_A_LOOK, $this->refusal(fn () => $this->scene->decide($run, accept: true, looks: ['gaps'])));
        self::assertSame(OnlineAdvanceRunStatus::Accepted, $this->scene->decide($run, accept: true, looks: ['gaps', 'box_checking'])->status);
    }

    /**
     * The phone said nothing was missing, the pictures say otherwise: every hole over 15 seconds is listed, from 30 the host
     * confirms having looked
     */
    public function testHolesAreFoundFromThePicturesThatArrived(): void
    {
        $run = $this->scene->filmed(seconds: 300, holes: [[30, 48], [90, 99]]);
        $evidence = self::getContainer()->get(AdvanceRunEvidence::class)->of($run);
        self::assertSame([[30, 48]], $this->gaps($run));
        self::assertSame([], $evidence['looks']);
        self::assertSame(['arrived' => 93, 'expected' => 100], $evidence['pictures']);
    }

    /**
     * Looked at while the solve goes on: what is still to come is missing nowhere, what never came is
     */
    public function testASolveStillGoingIsComparedWithTheTimeThatHasPassed(): void
    {
        $run = $this->scene->running();
        $evidence = fn (): array => self::getContainer()->get(AdvanceRunEvidence::class)->of($this->fresh($run));
        self::assertSame([], $evidence()['looks']);
        self::assertSame([], $evidence()['gaps']);

        // Two minutes on the clock, the pictures of the first one are here, the next ones on their way
        $this->scene->pass(60);
        self::assertSame(['arrived' => 10, 'expected' => 10], $evidence()['pictures']);
        self::assertSame([], $evidence()['looks']);

        $this->scene->pass(600);
        self::assertSame([[58, 630]], $this->gaps($run), 'nothing came for ten minutes');
        self::assertContains('gaps', $evidence()['looks']);
    }

    /**
     * Without a time limit a picture is taken every 10.8 s, so a bundle of ten fills in 108 s before it is even sent
     */
    public function testASlowBundleOnItsWayIsNoHole(): void
    {
        $this->scene->allow();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $run = $this->scene->start($this->scene->prepare());
        $this->scene->pass(OnlineAdvanceRun::COUNTDOWN_SECONDS + 160);
        self::assertSame([], $this->gaps($run));
        self::assertSame(['arrived' => 0, 'expected' => 0], self::getContainer()->get(AdvanceRunEvidence::class)->of($this->fresh($run))['pictures']);

        $this->scene->pass(60);
        self::assertSame([[0, 52]], $this->gaps($run), 'the first bundle should be here by now');
    }

    public function testThePageAndTheServerAgreeOnABundle(): void
    {
        self::assertSame(1, preg_match('/export const FRAMES_PER_ADVANCE_CHUNK = (\d+);/', (string) file_get_contents(__DIR__ . '/../../assets/online/timelapse.js'), $found));
        self::assertSame(AdvanceRunEvidence::FRAMES_PER_BUNDLE, (int) $found[1]);
    }

    public function testTwoDevicesMakeNoMorePicturesThanThereAreMoments(): void
    {
        $run = $this->scene->filmed(seconds: 300);
        $this->scene->picture($run, OnlineMediaKind::TimelapseChunk, manifest: array_map(
            static fn (int $number): array => ['offset' => $number * 100, 'length' => 100, 'captureMs' => (int) $run->startedAtMs + $number * 3000 + 1400],
            range(0, 59),
        ));

        self::assertSame(['arrived' => 100, 'expected' => 100], self::getContainer()->get(AdvanceRunEvidence::class)->of($this->fresh($run))['pictures']);
    }

    public function testAHoleOfHalfAMinuteNeedsALookAtTheEndToo(): void
    {
        $run = $this->scene->filmed(seconds: 300, holes: [[267, 400]]);

        self::assertSame([[267, 300]], $this->gaps($run));
        self::assertContains('gaps', $this->looks($run));
        self::assertSame(OnlineAdvanceRefused::NEEDS_A_LOOK, $this->refusal(fn () => $this->scene->accept($run, looked: false)));
    }

    /**
     * Half of the pictures, evenly spread: no hole, and still not a recording of every few seconds
     */
    public function testManySmallHolesAreMissingPictures(): void
    {
        $run = $this->scene->filmed(seconds: 300, holes: array_map(static fn (int $at): array => [$at, $at + 12], range(0, 288, 12)));

        self::assertSame([], $this->gaps($run));
        self::assertContains('missing_pictures', $this->looks($run));
    }

    /**
     * Two Dones, the first taken back: the photo of the one that counts, whichever arrived last
     */
    public function testTheFinishPhotoIsTheOneOfTheDoneThatCounts(): void
    {
        $run = $this->scene->running();
        $first = $this->scene->done($run, 100);
        $this->scene->event($run, 'finish.button.undone', data: ['eventId' => $first]);
        $second = $this->scene->done($run, 200);
        // The photo of the one taken back comes late, after the other's
        $this->scene->picture($run, OnlineMediaKind::Button, takenMs: (int) $run->startedAtMs + 100_000, relatedEventId: $first);
        $this->scene->picture($run, OnlineMediaKind::End, takenMs: (int) $run->startedAtMs + 210_000);
        $this->scene->pass(15);
        $run = $this->scene->send($run);

        self::assertSame($second, self::getContainer()->get(AdvanceRunEvidence::class)->of($run)['finish']?->relatedEventId?->toString());

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE online_entry_media SET verified_bytes = NULL WHERE related_event_id = :event', ['event' => $second]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(AdvanceRunEvidence::class)->of($this->fresh($run))['finish'], 'never the photo of another tap');
    }

    /**
     * Their pictures are gone or going: nobody can check the recording any more - an accepted one stands, as a live result
     */
    public function testWithdrawnConsentEndsTheDecisionButNotAnAcceptedResult(): void
    {
        $run = $this->scene->filmed();
        $withdraw = fn () => self::getContainer()->get(MessageBusInterface::class)->dispatch(new WithdrawOnlineMediaConsent(AdvanceRunScene::COMPETITION, AdvanceRunScene::PERSON));
        $withdraw();

        self::assertSame('recording_withdrawn', $this->refusal(fn () => $this->scene->accept($run)));
        self::assertSame(OnlineAdvanceRunStatus::Sent, $this->fresh($run)->status);
        self::assertSame(OnlineAdvanceRunStatus::Refused, $this->scene->refuse($run)->status);
    }

    public function testConsentWithdrawnAfterTheAcceptLeavesItHeld(): void
    {
        $run = $this->scene->accept($this->scene->filmed());
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new WithdrawOnlineMediaConsent(AdvanceRunScene::COMPETITION, AdvanceRunScene::PERSON));

        self::assertTrue($this->fresh($run)->isHeld());
    }

    private function uncheck(OnlineAdvanceRun $run, OnlineMediaKind $kind): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE online_entry_media SET verified_bytes = NULL WHERE advance_run_id = :run AND kind = :kind', ['run' => $run->id->toString(), 'kind' => $kind->value]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function fresh(OnlineAdvanceRun $run): OnlineAdvanceRun
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(OnlineAdvanceRunRepository::class)->get($run->id->toString());
    }

    /**
     * @return list<string>
     */
    private function looks(OnlineAdvanceRun $run): array
    {
        return self::getContainer()->get(AdvanceRunEvidence::class)->of($this->fresh($run))['looks'];
    }

    /**
     * @return list<array{int, int}> in seconds of the clock
     */
    private function gaps(OnlineAdvanceRun $run): array
    {
        return array_map(
            static fn (array $gap): array => [intdiv($gap['fromMs'] - (int) $run->startedAtMs, 1000), intdiv($gap['toMs'] - (int) $run->startedAtMs, 1000)],
            self::getContainer()->get(AdvanceRunEvidence::class)->of($this->fresh($run))['gaps'],
        );
    }

    private function refusal(callable $do): null|string
    {
        try {
            $do();
        } catch (OnlineAdvanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    }
}
