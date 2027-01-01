<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineParticipantSettings;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The settings a participant's phone uses and their hash (stream SP, README §5.3): the hash changes with every one of
 * them - finish detection, live video, see each other, the studio, the time's-up measure - and with nothing else (the
 * recording, the missing-piece rule, the studio's YouTube link: no phone uses them, so changing them sends no phone to
 * fetch its state). The same settings always hash alike.
 */
final class OnlineParticipantSettingsTest extends KernelTestCase
{
    public function testTheSettingsAsThePhoneGetsThem(): void
    {
        $settings = OnlineParticipantSettings::of($this->onlineRound());

        self::assertSame([
            'detection' => 'off',
            'video' => false,
            'seeEachOther' => false,
            'studio' => false,
            'unfinishedMeasure' => 'left',
            // The camera only for the photos: the hosts can be heard all the same
            'hall' => true,
        ], $settings->toArray());
        self::assertSame(substr(sha1((string) json_encode($settings->toArray())), 0, 12), $settings->hash());
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $settings->hash());
    }

    public function testTheHashChangesWithEverySettingThePhoneUses(): void
    {
        $onlineRound = $this->onlineRound();
        $hashes = [$this->hash($onlineRound)];

        foreach (
            [
            'detection shadow' => ['detectionMode' => OnlineDetectionMode::Shadow],
            'detection on' => ['detectionMode' => OnlineDetectionMode::On],
            'live video' => ['videoEnabled' => true],
            'see each other' => ['participantsSeeEachOther' => true],
            'pieces placed' => ['unfinishedMeasure' => OnlineUnfinishedMeasure::PiecesPlaced],
            ] as $change => $settings
        ) {
            self::change($onlineRound, $settings);
            $hash = $this->hash($onlineRound);
            self::assertNotContains($hash, $hashes, $change);
            $hashes[] = $hash;
        }

        // The studio = the event's "Allow spectators" (venue-parts.md §3 "As built: S"), the round's own switch no more
        $spectators = OnlineParticipantSettings::of($onlineRound, spectatorsAllowed: true);
        self::assertTrue($spectators->toArray()['studio']);
        self::assertNotContains($spectators->hash(), $hashes, 'spectators allowed');
        self::change($onlineRound, ['studioEnabled' => true]);
        self::assertSame(end($hashes), $this->hash($onlineRound), 'the round\'s studio switch is read no more');

        // Back to where it began: the hash it began with
        self::change($onlineRound, [
            'detectionMode' => OnlineDetectionMode::Off,
            'videoEnabled' => false,
            'participantsSeeEachOther' => false,
            'studioEnabled' => false,
            'unfinishedMeasure' => OnlineUnfinishedMeasure::PiecesLeft,
        ]);
        self::assertSame($hashes[0], $this->hash($onlineRound));
    }

    /**
     * The "I'm ready" step (ready-step.md): on = no key at all, so every round of before keeps its hash and no phone
     * refetches its state on a deploy; off = `asksReady: false`, a new hash - the phones go straight to the lobby
     */
    public function testTheReadyStepIsSentOnlyWhenItIsOff(): void
    {
        $onlineRound = $this->onlineRound();
        $before = $this->hash($onlineRound);
        self::assertTrue($onlineRound->asksReady);
        self::assertArrayNotHasKey('asksReady', OnlineParticipantSettings::of($onlineRound)->toArray());

        $onlineRound->changeReadyStep(false);
        self::assertFalse(OnlineParticipantSettings::of($onlineRound)->toArray()['asksReady'] ?? null);
        self::assertNotSame($before, $this->hash($onlineRound));

        $onlineRound->changeReadyStep(true);
        self::assertSame($before, $this->hash($onlineRound));
    }

    /**
     * The hall of a round without Live video (venue-parts.md §3 "As built: hosts are heard in every round"): a camera
     * round's and a simple timer's alike say `hall: true` - told apart by `camera` alone, which is what the phone goes by
     * (compete_video_basics.js onlyListens()). With Live video on there is no such key: those settings and their hash stay
     * exactly as they were
     */
    public function testARoundWithoutLiveVideoTellsItsHall(): void
    {
        $onlineRound = $this->onlineRound();
        $cameraRound = OnlineParticipantSettings::of($onlineRound)->toArray();
        self::assertTrue($cameraRound['hall'] ?? null);
        self::assertArrayNotHasKey('camera', $cameraRound, 'missing = required');
        self::assertTrue($onlineRound->puzzlersOnlyListen());

        self::change($onlineRound, ['videoEnabled' => true]);
        self::assertArrayNotHasKey('hall', OnlineParticipantSettings::of($onlineRound)->toArray(), 'the puzzle cameras\' hall is `video`');
        self::assertFalse($onlineRound->puzzlersOnlyListen());

        $onlineRound->changeSettings(
            detectionMode: $onlineRound->detectionMode,
            videoEnabled: false,
            participantsSeeEachOther: $onlineRound->participantsSeeEachOther,
            studioEnabled: $onlineRound->studioEnabled,
            recordingEnabled: $onlineRound->recordingEnabled,
            unfinishedMeasure: $onlineRound->unfinishedMeasure,
            missingPieceRule: $onlineRound->missingPieceRule,
            cameraMode: OnlineCameraMode::None,
        );
        $simple = OnlineParticipantSettings::of($onlineRound)->toArray();
        self::assertFalse($simple['video']);
        self::assertTrue($simple['hall'] ?? null);
        self::assertSame('none', $simple['camera'] ?? null);
        self::assertFalse($onlineRound->puzzlersOnlyListen(), 'its Lounge has microphones and cameras');
    }

    /**
     * The others' cameras while people puzzle (call-while-puzzling.md): no key while nobody sees them, so no phone fetches
     * anything at the deploy. Turned on, the value and since when - and it follows the switches it needs
     */
    public function testTheCamerasWhilePuzzlingAreToldOnlyWhenOn(): void
    {
        $onlineRound = $this->onlineRound();
        $now = new DateTimeImmutable('2026-10-14 12:00:00.5 UTC');

        $onlineRound->changeCallsWhilePuzzling(OnlineCallsWhilePuzzling::SecondScreen, $now);
        self::assertSame(OnlineCallsWhilePuzzling::Nobody, $onlineRound->callsWhilePuzzling, 'nobody sees anybody in this round');

        self::change($onlineRound, ['videoEnabled' => true, 'participantsSeeEachOther' => true]);
        $before = $this->hash($onlineRound);
        self::assertArrayNotHasKey('callsWhilePuzzling', OnlineParticipantSettings::of($onlineRound)->toArray());

        $onlineRound->changeCallsWhilePuzzling(OnlineCallsWhilePuzzling::SecondScreen, $now);
        $on = OnlineParticipantSettings::of($onlineRound)->toArray();
        self::assertSame(['second_screen', 1_791_979_200_000], [$on['callsWhilePuzzling'] ?? null, $on['callsSinceMs'] ?? null], 'whole seconds, as stored');

        // A round that holds what no page does yet: read as what they show, the same people, nobody is asked again
        $onlineRound->callsWhilePuzzling = OnlineCallsWhilePuzzling::Everywhere;
        self::assertSame($on, OnlineParticipantSettings::of($onlineRound)->toArray());
        $onlineRound->changeCallsWhilePuzzling(OnlineCallsWhilePuzzling::Everywhere, $now->modify('+5 minutes'));
        self::assertSame(OnlineCallsWhilePuzzling::SecondScreen, $onlineRound->callsWhilePuzzling, 'a copied round as well');
        self::assertSame($on, OnlineParticipantSettings::of($onlineRound)->toArray());

        // Off with one of the switches, and not back with it: whoever turns it on again asks anew
        self::change($onlineRound, ['participantsSeeEachOther' => false]);
        self::change($onlineRound, ['participantsSeeEachOther' => true]);
        self::assertSame($before, $this->hash($onlineRound));
        self::assertNull($onlineRound->callsWhilePuzzlingSince);

        // Live video off: the phone only listens to the hosts, so nobody is asked about a camera it never shows
        $onlineRound->changeCallsWhilePuzzling(OnlineCallsWhilePuzzling::SecondScreen, $now);
        self::change($onlineRound, ['videoEnabled' => false]);
        $listens = OnlineParticipantSettings::of($onlineRound)->toArray();
        self::assertTrue($onlineRound->puzzlersOnlyListen());
        self::assertSame([false, true], [$listens['video'], $listens['hall'] ?? null]);
        self::assertArrayNotHasKey('callsWhilePuzzling', $listens);
    }

    public function testWhatNoPhoneUsesNeverChangesTheHash(): void
    {
        $onlineRound = $this->onlineRound();
        $before = $this->hash($onlineRound);

        self::change($onlineRound, ['recordingEnabled' => true, 'missingPieceRule' => OnlineMissingPieceRule::PenaltyFiveSeconds]);
        $onlineRound->changeYoutubeUrl('https://www.youtube.com/watch?v=abc');

        self::assertSame($before, $this->hash($onlineRound));
    }

    private function onlineRound(): OnlineRound
    {
        self::bootKernel();

        return self::getContainer()->get(OnlineRoundRepository::class)->get(OnlineRoundsFixture::ONLINE_ROUND_SOLO);
    }

    private function hash(OnlineRound $onlineRound): string
    {
        return OnlineParticipantSettings::of($onlineRound)->hash();
    }

    /**
     * @param array{detectionMode?: OnlineDetectionMode, videoEnabled?: bool, participantsSeeEachOther?: bool, studioEnabled?: bool, recordingEnabled?: bool, unfinishedMeasure?: OnlineUnfinishedMeasure, missingPieceRule?: OnlineMissingPieceRule} $settings
     */
    private static function change(OnlineRound $onlineRound, array $settings): void
    {
        $onlineRound->changeSettings(
            detectionMode: $settings['detectionMode'] ?? $onlineRound->detectionMode,
            videoEnabled: $settings['videoEnabled'] ?? $onlineRound->videoEnabled,
            participantsSeeEachOther: $settings['participantsSeeEachOther'] ?? $onlineRound->participantsSeeEachOther,
            studioEnabled: $settings['studioEnabled'] ?? $onlineRound->studioEnabled,
            recordingEnabled: $settings['recordingEnabled'] ?? $onlineRound->recordingEnabled,
            unfinishedMeasure: $settings['unfinishedMeasure'] ?? $onlineRound->unfinishedMeasure,
            missingPieceRule: $settings['missingPieceRule'] ?? $onlineRound->missingPieceRule,
        );
    }
}
