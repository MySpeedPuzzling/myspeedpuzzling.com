<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\OnlineRound;

/**
 * The round's online timing settings a participant's phone uses (docs/features/online-competitions/README.md §5.3) -
 * the participant state's `round.settings` and their hash, `round.settingsHash`, which the heartbeat answers carry too:
 * a phone holding another hash fetches its state again (as for the round clock's RoundClock::stateHash()). The one
 * definition of both - the state (OnlineRoundState), the heartbeat's per-round cache (OnlineAccessLight) and the push
 * after a save (OnlineRoundSettingsLiveUpdates) all read them here.
 *
 * In: finish detection, live video, participants seeing each other, the studio (= the event's "Allow spectators"), what time's up asks (pieces left or
 * placed) - and (join-link.md §3.1, §3.2) `camera` (`required` = the camera on the puzzle, `none` = the simple timer)
 * and `autoConfirm` (a Finished tap becomes the result by itself). Those two are in the array and the hash only for a
 * round that is not what every round was before them (`required` + review): a round enabled before keeps exactly its
 * settings and hash - no open phone fetches anything at the deploy - and a phone reads a missing key as that default
 * (compete_controller.js cameraMode()). `asksReady` ("Ask puzzlers to tap I'm ready", ready-step.md) the same way: only
 * when off. `extraMinutes` (extra time after the limit, extra-time.md) the same way: only when on - the round's clock
 * moments are in RoundClock::stateHash(), the minutes here, so a phone fetches its state when either changes. `hall`
 * (the hosts can go live, OnlineRound::hostsCanBeHeard(): a simple timer's Stage and Lounge, venue-parts.md §3 "As built:
 * A4", or a camera round without Live video, whose phone only listens - "As built: hosts are heard in every round") only
 * where `video` is off - such a round's hash changed once with it (its open phones fetched their state once at that deploy).
 * Not in: the recording and the missing-piece rule (nothing on the phone uses them), the studio's YouTube link
 * - changing those sends no phone to fetch its state.
 */
final readonly class OnlineParticipantSettings
{
    private function __construct(
        public OnlineDetectionMode $detection,
        public bool $video,
        public bool $seeEachOther,
        public bool $studio,
        public OnlineUnfinishedMeasure $unfinishedMeasure,
        public OnlineCameraMode $camera = OnlineCameraMode::Required,
        public bool $autoConfirm = false,
        public bool $asksReady = true,
        public null|int $extraMinutes = null,
        public bool $hall = false,
        public OnlineCallsWhilePuzzling $callsWhilePuzzling = OnlineCallsWhilePuzzling::Nobody,
        public null|int $callsSinceMs = null,
    ) {
    }

    /**
     * @param bool $spectatorsAllowed the event's "Allow spectators" (OnlineStageSettingsRepository::switchesOf()) - it is
     *     `studio` since "Watch the stage" replaced the round's studio page (venue-parts.md §3 "As built: S"): the phone
     *     shows its link to the public page by it. The round's own `studio_enabled` is read no more (cleanup, docs/TODO.md)
     */
    public static function of(OnlineRound $onlineRound, bool $spectatorsAllowed = false): self
    {
        return new self(
            detection: $onlineRound->detectionMode,
            video: $onlineRound->videoEnabled,
            seeEachOther: $onlineRound->participantsSeeEachOther,
            studio: $spectatorsAllowed,
            unfinishedMeasure: $onlineRound->unfinishedMeasure,
            camera: $onlineRound->cameraMode,
            autoConfirm: $onlineRound->confirmsAutomatically(),
            asksReady: $onlineRound->asksReady,
            extraMinutes: $onlineRound->extraMinutes,
            hall: $onlineRound->hostsCanBeHeard(),
            callsWhilePuzzling: $onlineRound->callsWhilePuzzling,
            callsSinceMs: $onlineRound->callsWhilePuzzlingSince === null ? null : RoundClock::milliseconds($onlineRound->callsWhilePuzzlingSince),
        );
    }

    /**
     * The state's `round.settings` - in this order; `camera` and `autoConfirm` only for a round that is not `required`
     * + review, `asksReady` only when it is off (ready-step.md: every round of before keeps its array and hash, a phone
     * reads a missing key as on)
     *
     * @return array{detection: string, video: bool, seeEachOther: bool, studio: bool, unfinishedMeasure: string, camera?: string, autoConfirm?: bool, asksReady?: false, extraMinutes?: int, hall?: true, callsWhilePuzzling?: string, callsSinceMs?: null|int}
     */
    public function toArray(): array
    {
        $settings = [
            'detection' => $this->detection->value,
            'video' => $this->video,
            'seeEachOther' => $this->seeEachOther,
            'studio' => $this->studio,
            'unfinishedMeasure' => $this->unfinishedMeasure->value,
        ];

        if ($this->camera !== OnlineCameraMode::Required || $this->autoConfirm) {
            $settings['camera'] = $this->camera->value;
            $settings['autoConfirm'] = $this->autoConfirm;
        }

        if ($this->asksReady === false) {
            $settings['asksReady'] = false;
        }

        if ($this->extraMinutes !== null) {
            $settings['extraMinutes'] = $this->extraMinutes;
        }

        // A hall without puzzle cameras (OnlineRound::hostsCanBeHeard()): the simple timer's Stage and Lounge with a talking
        // camera (venue-parts.md §3 "As built: A4"), or a camera round's Stage to listen to. Only there - with Live video on
        // the hall is `video`, that array and hash stay
        if ($this->hall && !$this->video) {
            $settings['hall'] = true;
        }

        // The others' cameras while people puzzle (call-while-puzzling.md) - only when on: `second_screen` or `everywhere`,
        // and since when: what a participant answered before that moment is asked again (`consent.given` names it)
        if ($this->callsWhilePuzzling !== OnlineCallsWhilePuzzling::Nobody) {
            $settings['callsWhilePuzzling'] = $this->callsWhilePuzzling->value;
            $settings['callsSinceMs'] = $this->callsSinceMs;
        }

        return $settings;
    }

    /**
     * Short and stable for the same settings, like RoundClock::stateHash():
     *     substr(sha1(json_encode(toArray())), 0, 12)
     */
    public function hash(): string
    {
        return substr(sha1(json_encode($this->toArray(), JSON_THROW_ON_ERROR)), 0, 12);
    }
}
