<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Value\LoungeDay;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * A lounge camera that lapsed - its device silent for OnlinePresence::GONE_AFTER_MS - is nobody's write, so nothing would
 * signal it: the first venue read that finds it gone sends `online.venue` once (venue-parts.md §4 "As built: F2"). With
 * cameras shown somebody reads every moment (lounge_panel.js CHECK_MS), so the pages hear of it within seconds - before
 * the person is back with a camera that is none of the lounge's. Once per turning on (the shared cache remembers it, a lost
 * entry only means one more signal); several found together = one signal.
 */
final readonly class LoungeLapses
{
    public const string KEY_PREFIX = 'online_lounge_lapse.';
    // Longer than a lounge is open
    public const int REMEMBERED_SECONDS = 2 * 86_400;

    public function __construct(
        private LoungeVenue $loungeVenue,
        private LoungeSignal $loungeSignal,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    public function tell(LoungeDay $day): void
    {
        try {
            $new = false;

            foreach ($this->loungeVenue->lapsedOf($day) as $lapse) {
                $this->cache->get(self::KEY_PREFIX . $lapse, static function (ItemInterface $item) use (&$new): bool {
                    $item->expiresAfter(self::REMEMBERED_SECONDS);
                    $new = true;

                    return true;
                });
            }

            if ($new) {
                $this->loungeSignal->venueChanged($day);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not tell a lounge of a camera that lapsed', ['exception' => $exception]);
        }
    }
}
