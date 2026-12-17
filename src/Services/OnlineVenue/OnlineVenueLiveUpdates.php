<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Data-free Mercure signals of the online venue (docs/features/online-competitions/venue.md §3), published after the
 * commit by the controllers that wrote - the pages behind them fetch what they show, and poll when no stream is open:
 * - `/online-venue/attendance/{competitionId}` - the hosts' attendance view of the event refetches its list;
 * - `/online-venue/check-in/{checkInId}` - the waiting page of that check-in asks for its answer (the answer itself
 *   comes only to the browser holding the check-in's secret cookie).
 * Public topics on purpose: the message is `{type: "venue.signal"}` and nothing else - no name, no reason. A Mercure
 * failure never fails the write: logged (warning), the pages catch up by polling.
 */
final readonly class OnlineVenueLiveUpdates
{
    public const string SIGNAL_TYPE = 'venue.signal';

    public function __construct(
        private HubInterface $hub,
        private LoggerInterface $logger,
    ) {
    }

    public static function attendanceTopic(string $competitionId): string
    {
        return '/online-venue/attendance/' . strtolower($competitionId);
    }

    public static function checkInTopic(string $checkInId): string
    {
        return '/online-venue/check-in/' . strtolower($checkInId);
    }

    public function attendanceChanged(string $competitionId): void
    {
        $this->signal(self::attendanceTopic($competitionId));
    }

    public function checkInAnswered(string $checkInId): void
    {
        $this->signal(self::checkInTopic($checkInId));
    }

    private function signal(string $topic): void
    {
        try {
            $this->hub->publish(new Update($topic, json_encode(['type' => self::SIGNAL_TYPE], JSON_THROW_ON_ERROR), private: false));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish an online venue signal', [
                'topic' => $topic,
                'exception' => $exception,
            ]);
        }
    }
}
