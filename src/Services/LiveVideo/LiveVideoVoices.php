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
 * be heard") - what a page subscribes to and plays, nothing else (assets/online/realtimekit_session.js and
 * livekit_session.js setVoices()):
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
    public const int GONE_AFTER_MS = 45_000;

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
        if ($scope->kind === LiveVideoScope::STUDIO) {
            return [self::EVERYBODY];
        }

        $heard = array_map(static fn (LiveVideoVoice $voice): string => $voice->customParticipantId, $this->open($scope->value));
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

        return array_values(array_filter(
            $this->liveVideoVoiceRepository->allOf($scope),
            fn (LiveVideoVoice $voice): bool => $this->isGone($voice, $nowMs) === false,
        ));
    }

    /**
     * The page of the voice beat last more than GONE_AFTER_MS ago (and the voice is older than that) - a voice a host
     * let speak before the lounge knew whose page it was (no presence) stays
     */
    public function isGone(LiveVideoVoice $voice, int $nowMs): bool
    {
        return $this->pageIsGone($voice->presenceRoundId, $voice->presenceKey, $voice->allowedAt, $nowMs);
    }

    /**
     * The same rule for anything of a lounge held by somebody's page (a voice, a camera - OnlineLoungeCamera): their page
     * beat last more than GONE_AFTER_MS ago, and what it holds is older than that. Without a presence: never gone.
     */
    public function pageIsGone(null|string $presenceRoundId, null|string $presenceKey, \DateTimeImmutable $since, int $nowMs): bool
    {
        if ($presenceRoundId === null || $presenceKey === null) {
            return false;
        }

        if ($nowMs - RoundClock::milliseconds($since) < self::GONE_AFTER_MS) {
            return false;
        }

        try {
            $seen = $this->onlinePresence->lastSeenOfDevices($presenceRoundId, $presenceKey);
        } catch (\Throwable) {
            // Presence is telemetry: unknown is not gone
            return false;
        }

        return $seen === [] || $nowMs - max($seen) > self::GONE_AFTER_MS;
    }

    /**
     * pageIsGone() of many holders at once - one presence read per round (the lounge's cameras, F2: never one per camera)
     *
     * @param array<array-key, array{round: null|string, key: null|string, since: \DateTimeImmutable}> $holders
     * @return array<array-key, bool> the same keys - gone or not
     */
    public function pagesAreGone(array $holders, int $nowMs): array
    {
        $gone = [];
        $toAsk = [];

        foreach ($holders as $index => $holder) {
            $gone[$index] = false;

            if ($holder['round'] !== null && $holder['key'] !== null && $nowMs - RoundClock::milliseconds($holder['since']) >= self::GONE_AFTER_MS) {
                $toAsk[strtolower($holder['round'])][$index] = strtolower($holder['key']);
            }
        }

        foreach ($toAsk as $roundId => $keys) {
            try {
                $seenOf = $this->onlinePresence->lastSeenOfDevicesOfMany((string) $roundId, array_values($keys));
            } catch (\Throwable) {
                // Presence is telemetry: unknown is not gone
                continue;
            }

            foreach ($keys as $index => $key) {
                $seen = $seenOf[$key] ?? [];
                $gone[$index] = $seen === [] || $nowMs - max($seen) > self::GONE_AFTER_MS;
            }
        }

        return $gone;
    }
}
