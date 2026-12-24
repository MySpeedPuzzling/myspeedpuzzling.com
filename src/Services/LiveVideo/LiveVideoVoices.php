<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who may be heard in a live video room now (docs/features/online-competitions/venue.md §2.2, venue-parts.md §4 "Who may
 * be heard") - what a page subscribes to and plays, nothing else (assets/online/realtimekit_session.js
 * setVoices()):
 * - the hall: every host (`h:*`) and every open voice of its lounge (LiveVideoVoice) - a microphone a person opened
 *   through AskToSpeak or a host let speak. **A voice whose page is gone** (no heartbeat for GONE_AFTER_MS) is not
 *   heard any more and no longer takes a place - the next AskToSpeak deletes its row under the lounge's lock;
 * - a studio: everybody in it (`*`) - only hosts, guests on air (keys only for a joined invitation, the participant
 *   deleted when the host thanks them) and hidden viewers who cannot publish are there.
 *
 * The lounge's other decisions (12 places, hands, still solving) are LoungeVoices'.
 */
final readonly class LiveVideoVoices
{
    public const string EVERYBODY = '*';
    public const string EVERY_HOST = 'h:*';
    public const int GONE_AFTER_MS = OnlinePresence::GONE_AFTER_MS;

    public function __construct(
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private OnlinePresence $onlinePresence,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public function of(LiveVideoScope $scope): array
    {
        // A studio, and the public stage meeting of a day: everybody there is heard - who is there is decided by its key
        // (only who publishes: hosts on the Stage, guests standing; spectators are hidden viewers)
        if ($scope->kind === LiveVideoScope::STUDIO || $scope->kind === LiveVideoScope::STAGE) {
            return [self::EVERYBODY];
        }

        // A table of the lounge (F3): the hosts until the page's first read after its join tells whom of the table this
        // viewer hears (LoungeVenue::tableOf() `voices` - never somebody they blocked, not even for a moment)
        if ($scope->kind === LiveVideoScope::TABLE) {
            return [self::EVERY_HOST];
        }

        return self::listOf($this->open($scope->value));
    }

    /**
     * @param list<LiveVideoVoice> $voices
     * @return list<string> what a page hands to its session's setVoices(): every host and these voices
     */
    public static function listOf(array $voices): array
    {
        $heard = array_map(static fn (LiveVideoVoice $voice): string => $voice->customParticipantId, $voices);
        sort($heard);

        return [self::EVERY_HOST, ...array_values(array_unique($heard))];
    }

    /**
     * The open voices of a hall whose pages are still there, the first opened first
     *
     * @return list<LiveVideoVoice>
     */
    public function open(string $scope): array
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());

        $voices = $this->liveVideoVoiceRepository->allOf($scope);
        $gone = $this->gone($voices, $nowMs);

        return array_values(array_filter($voices, static fn (int $index): bool => $gone[$index] === false, ARRAY_FILTER_USE_KEY));
    }

    /**
     * No page of the voice's person beat for GONE_AFTER_MS (and the voice is older than that) - a voice a host let speak
     * before the lounge knew whose it was (no presence, no participant) stays
     */
    public function isGone(LiveVideoVoice $voice, int $nowMs): bool
    {
        return $this->gone([$voice], $nowMs)[0];
    }

    /**
     * @param list<LiveVideoVoice> $voices
     * @return list<bool>
     */
    private function gone(array $voices, int $nowMs): array
    {
        return array_values($this->pagesAreGone(array_map(static fn (LiveVideoVoice $voice): array => [
            'competition' => $voice->competition->id->toString(),
            'participant' => $voice->presenceKey === null ? null : $voice->participant?->id->toString(),
            'device' => null,
            'since' => $voice->allowedAt,
        ], $voices), $nowMs));
    }

    /**
     * Whose pages are gone, of what a lounge holds for people (a voice, a camera - OnlineLoungeCamera): no page of the
     * person's link beat for GONE_AFTER_MS, and what is held is older than that. **The person, never the round they were in
     * when it was opened**: their page moves on to the day's next round by itself, also to one they are not entered in or
     * where they are in a pair or team (venue-parts.md §4: a camera went off 45 s after the round changed). **With a
     * `device`** (a camera) only that device counts, and it must have stayed since: one that was gone and came back does not
     * bring its camera back by itself. Without a person: never gone. One presence read per event, never one per camera.
     *
     * @param array<array-key, array{competition: string, participant: null|string, device: null|string, since: \DateTimeImmutable}> $holders
     * @return array<array-key, bool> the same keys - gone or not
     */
    public function pagesAreGone(array $holders, int $nowMs): array
    {
        $gone = [];
        $toAsk = [];

        foreach ($holders as $index => $holder) {
            $gone[$index] = false;

            if ($holder['participant'] !== null && $nowMs - RoundClock::milliseconds($holder['since']) >= self::GONE_AFTER_MS) {
                $toAsk[strtolower($holder['competition'])][$index] = strtolower($holder['participant']);
            }
        }

        foreach ($toAsk as $competitionId => $people) {
            try {
                $devicesOf = $this->onlinePresence->devicesOfPeople((string) $competitionId, array_values($people));
            } catch (\Throwable) {
                // Presence is telemetry: unknown is not gone
                continue;
            }

            foreach ($people as $index => $participantId) {
                $devices = $devicesOf[$participantId] ?? [];
                $holder = $holders[$index];

                if ($holder['device'] !== null) {
                    $device = $devices[$holder['device']] ?? null;
                    $gone[$index] = $device === null
                        || $nowMs - $device['lastMs'] > self::GONE_AFTER_MS
                        || $device['sinceMs'] - RoundClock::milliseconds($holder['since']) > self::GONE_AFTER_MS;

                    continue;
                }

                $gone[$index] = $devices === [] || $nowMs - max(array_column($devices, 'lastMs')) > self::GONE_AFTER_MS;
            }
        }

        return $gone;
    }
}
