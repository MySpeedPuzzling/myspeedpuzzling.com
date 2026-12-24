<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The program page's keys and pages (venue-parts.md §3 "As built: B", design stage-and-broadcast.md §6.3):
 * - removeOf(): a program link replaced (Regenerate) or taken away ("Broadcast" off) - its participant in every hall of the
 *   event is deleted at RealtimeKit (RemoveFromLiveVideo, outside any transaction), so an open page of the old link and
 *   every key it was given stop at once. A failure is logged and retried by RemoveFromLiveVideo itself;
 * - beat() / connected(): every open program page says it is there with each read of its state (its own random id per
 *   page load); the director sees "Program pages connected: N" - a second one stands out. Telemetry in the online
 *   presence (redis-state), never Postgres: a lost beat is the next one.
 */
final readonly class ProgramKeys
{
    // A page reads its state at least every 10 s
    public const int CONNECTED_WITHIN_MS = 25_000;
    private const string KEY_PREFIX = 'program:';

    public function __construct(
        private MessageBusInterface $messageBus,
        private StageDays $stageDays,
        private LiveVideoSettings $liveVideoSettings,
        private OnlinePresence $presence,
        private LoggerInterface $logger,
    ) {
    }

    public function removeOf(string $competitionId, string $tokenHash): void
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        $identity = LiveVideoKeys::programIdentity($tokenHash);

        foreach ($this->stageDays->allOf($competitionId) as $day) {
            try {
                $this->messageBus->dispatch(new RemoveFromLiveVideo(
                    competitionId: $competitionId,
                    participantIds: [],
                    scope: $day->scope,
                    hostIdentities: [$identity],
                ));
            } catch (\Throwable $exception) {
                $this->logger->warning('Could not take an old program link out of the live video', ['exception' => $exception]);
            }
        }
    }

    /**
     * `$page` = the page's own id (crypto.randomUUID()) - anything else is not counted
     */
    public function beat(string $competitionId, string $tokenHash, string $page, int $nowMs): void
    {
        if (preg_match('/^[a-z0-9-]{8,64}$/', $page) !== 1) {
            return;
        }

        try {
            $this->presence->beat(self::key($competitionId, $tokenHash), $page, ['page' => true], $nowMs);
        } catch (\Throwable $exception) {
            $this->logger->info('A program page\'s beat could not be kept', ['exception' => $exception]);
        }
    }

    /**
     * The pages of the current program link that read their state within CONNECTED_WITHIN_MS
     */
    public function connected(string $competitionId, null|string $tokenHash, int $nowMs): int
    {
        if ($tokenHash === null) {
            return 0;
        }

        try {
            $beats = $this->presence->forRound(self::key($competitionId, $tokenHash));
        } catch (\Throwable $exception) {
            $this->logger->info('The program pages could not be read', ['exception' => $exception]);

            return 0;
        }

        return count(array_filter(
            $beats,
            static fn (array $beat): bool => is_int($beat['lastSeenMs'] ?? null) && $nowMs - $beat['lastSeenMs'] <= self::CONNECTED_WITHIN_MS,
        ));
    }

    private static function key(string $competitionId, string $tokenHash): string
    {
        // Never the link's hash itself: a key of the presence may show in a log
        return self::KEY_PREFIX . strtolower($competitionId) . ':' . substr(hash('sha256', 'pages|' . $tokenHash), 0, 16);
    }
}
