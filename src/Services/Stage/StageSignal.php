<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Value\LoungeDay;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The data-free signal of a stage (docs/features/online-competitions/venue-parts.md §0 "Live updates", §3), published
 * by the controllers after the commit - the pages read what they show themselves:
 *
 * - changed(): the shared answer is forgotten (OnlineStageView::forget()), then `{type: "online.stage", roundId}` on the
 *   stopwatch topic of the day's first round (every phone of the event follows every online round's topic already -
 *   OfficialResultsSubscription::forOnlineParticipantOfEvent()) and `{type: "stage.signal"}` on hostsTopic() for the
 *   other hosts' stage pages;
 * - broadcastChanged(): a Broadcast director's click - the shared answer forgotten, `stage.signal` on hostsTopic() only;
 * - beat(): after a host's beat - only when what the stage shows changed (a host came, went for good, turned the camera
 *   or the screen): the fall-back reaches the pages within a beat, without a read of every page every few seconds.
 *
 * Public topics on purpose: nothing but the type and a round. A Mercure failure never fails the write: logged (warning),
 * the pages catch up by polling.
 */
final readonly class StageSignal
{
    public const string TYPE = 'online.stage';
    public const string HOSTS_TYPE = 'stage.signal';
    private const string FINGERPRINT_PREFIX = 'online_stage_shown.';
    // Forgotten = the next beat signals once more - harmless
    private const int FINGERPRINT_TTL_SECONDS = 600;

    public function __construct(
        private HubInterface $hub,
        private OnlineStageView $view,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    public static function hostsTopic(string $competitionId): string
    {
        return '/online-stage/' . strtolower($competitionId);
    }

    public function changed(LoungeDay $day): void
    {
        try {
            $this->view->forget($day->scope);
            $this->remember($day, $this->view->fingerprint($day));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not forget a stage\'s cached answer', ['exception' => $exception]);
        }

        $this->publish($day);
    }

    /**
     * After a Broadcast director's click (venue-parts.md §3 "As built: B"): the shared answer is forgotten (the program
     * page reads it - one generation for both kinds), then the hosts' pages and the program pages hear it on
     * hostsTopic() - nothing the phones read changed (their answer is the Stage's), so no `online.stage` to the event
     */
    public function broadcastChanged(LoungeDay $day): void
    {
        try {
            $this->view->forget($day->scope);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not forget a stage\'s cached answer', ['exception' => $exception]);
        }

        $this->publishTo(self::hostsTopic($day->competitionId), ['type' => self::HOSTS_TYPE]);
    }

    /**
     * After a beat: a signal only when the stage shows something else now
     */
    public function beat(LoungeDay $day): void
    {
        try {
            $fingerprint = $this->view->fingerprint($day);
            $key = self::FINGERPRINT_PREFIX . str_replace(':', '.', strtolower($day->scope));
            /** @var mixed $before */
            $before = $this->cache->get($key, static function (ItemInterface $item, bool &$save): null {
                $save = false;

                return null;
            });

            if ($before === $fingerprint) {
                return;
            }

            $this->remember($day, $fingerprint);
            $this->view->forget($day->scope);
        } catch (\Throwable $exception) {
            $this->logger->info('Could not compare a stage after a beat', ['exception' => $exception]);

            return;
        }

        $this->publish($day);
    }

    private function remember(LoungeDay $day, string $fingerprint): void
    {
        $key = self::FINGERPRINT_PREFIX . str_replace(':', '.', strtolower($day->scope));
        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item) use ($fingerprint): string {
            $item->expiresAfter(self::FINGERPRINT_TTL_SECONDS);

            return $fingerprint;
        });
    }

    private function publish(LoungeDay $day): void
    {
        $roundId = strtolower($day->firstRound()->id->toString());
        $updates = [
            OfficialResultsSubscription::stopwatchTopic($roundId) => ['type' => self::TYPE, 'roundId' => $roundId],
            self::hostsTopic($day->competitionId) => ['type' => self::HOSTS_TYPE],
        ];

        foreach ($updates as $topic => $data) {
            $this->publishTo($topic, $data);
        }
    }

    /**
     * @param array<string, string> $data
     */
    private function publishTo(string $topic, array $data): void
    {
        try {
            $this->hub->publish(new Update($topic, json_encode($data, JSON_THROW_ON_ERROR), private: false));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not signal a stage', ['topic' => $topic, 'exception' => $exception]);
        }
    }
}
