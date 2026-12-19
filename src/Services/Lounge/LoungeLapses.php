<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * A lounge camera that lapsed - its device silent for OnlinePresence::GONE_AFTER_MS, or another device of the person holds
 * the camera (LoungeCameraDevices) - is nobody's write, so nothing would signal it: the first venue read that finds it gone
 * sends `online.venue` once (venue-parts.md §4 "As built: F2"). With cameras shown somebody reads every moment
 * (lounge_panel.js CHECK_MS), so the pages hear of it within seconds. Once per turning on (LoungeLapsesTold); several found
 * together = one signal. What is new is worked out with the shared answer, at most once a second per lounge - a read
 * without news asks nothing here, however many cameras lapsed during the day.
 */
final readonly class LoungeLapses
{
    public function __construct(
        private LoungeLapsesTold $loungeLapsesTold,
        private LoungeSignal $loungeSignal,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $lapsed the lapses the answer found news (LoungeVenue::lapsedOf())
     */
    public function tell(LoungeDay $day, array $lapsed): void
    {
        if ($lapsed === []) {
            return;
        }

        try {
            // Another read of the same answer may have told it a moment ago
            $untold = $this->loungeLapsesTold->untold($day->scope, $lapsed);

            if ($untold !== []) {
                $this->loungeLapsesTold->remember($day->scope, $untold);
                $this->loungeSignal->venueChanged($day);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not tell a lounge of a camera that lapsed', ['exception' => $exception]);
        }
    }
}
