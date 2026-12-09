<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPage;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\FeedChip;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Collects one request's feed counters (docs/features/home-feed/ranking.md "How we'll know"), written in one Redis
 * round-trip after the response is sent (FeedStatsSubscriber). Counts only - never who: no player id goes anywhere.
 * Per request, reset between requests (FrankenPHP worker mode).
 */
final class FeedStatsRecorder implements ResetInterface
{
    public const string ANY_CHIP = 'any';

    /** @var array<string, int> */
    private array $pending = [];

    public function __construct(
        readonly private PlatformDetector $platformDetector,
    ) {
    }

    public function count(string $chip, string $metric, int $times = 1): void
    {
        $platform = match (true) {
            $this->platformDetector->isIos() => 'ios',
            $this->platformDetector->isAndroid() => 'android',
            default => 'web',
        };
        $field = $platform . '|' . $chip . '|' . $metric;
        $this->pending[$field] = ($this->pending[$field] ?? 0) + $times;
    }

    /**
     * A page read: its number (how far people scroll), the caught-up marker reached, its cards by kind and reason
     */
    public function page(FeedChip $chip, FeedPage $page, int $number): void
    {
        $this->count($chip->value, $number >= 8 ? 'page_8_plus' : 'page_' . max(1, $number));

        foreach ($page->cards as $card) {
            if ($card->type === FeedCard::CAUGHT_UP) {
                $this->count($chip->value, 'caught_up');

                continue;
            }

            if ($card->isMarker()) {
                continue;
            }

            $this->count($chip->value, 'card_' . $card->type);

            if ($card->type === FeedCard::FINISH && $card->reason !== '') {
                $this->count($chip->value, 'card_finish_' . $card->reason);
            }
        }
    }

    /**
     * A first All page: a guest, a first visit, or back after how long (the seen mark as the visit began)
     */
    public function visit(bool $signedIn, null|DateTimeImmutable $seenUntil, DateTimeImmutable $now): void
    {
        $away = $seenUntil !== null ? $now->getTimestamp() - $seenUntil->getTimestamp() : null;

        $this->count(FeedChip::All->value, match (true) {
            $signedIn === false => 'visit_guest',
            $away === null => 'visit_first',
            $away < 3600 => 'visit_back_1h',
            $away < 86400 => 'visit_back_1d',
            $away < 7 * 86400 => 'visit_back_7d',
            default => 'visit_back_later',
        });
    }

    /**
     * @return array<string, int>
     */
    public function pending(): array
    {
        return $this->pending;
    }

    public function reset(): void
    {
        $this->pending = [];
    }
}
