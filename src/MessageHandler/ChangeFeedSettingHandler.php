<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidFeedSetting;
use SpeedPuzzling\Web\Message\ChangeFeedSetting;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeFeedSettingHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvalidFeedSetting
     */
    public function __invoke(ChangeFeedSetting $message): void
    {
        $now = $this->clock->now();
        $player = $this->playerRepository->get($message->playerId);

        if ($message->setting === ChangeFeedSetting::FINISHES_FROM) {
            $value = is_string($message->value) ? FeedFinishesFrom::tryFrom($message->value) : null;

            // "My country" needs a country (Customize shows it disabled without one)
            if ($value === null || ($value === FeedFinishesFrom::MyCountry && $player->country === null)) {
                throw new InvalidFeedSetting();
            }

            $this->feedSettingsRepository->forPlayer($player)->changeFinishesFrom($value, $now);

            return;
        }

        if ($message->setting === ChangeFeedSetting::CHIP) {
            $chip = is_string($message->value) ? FeedChip::tryFrom($message->value) : null;

            if ($chip === null) {
                throw new InvalidFeedSetting();
            }

            $this->feedSettingsRepository->forPlayer($player)->rememberChip($chip, $now);

            return;
        }

        if ($message->setting === ChangeFeedSetting::PIECES) {
            $values = is_array($message->value) ? $message->value : [$message->value];
            $buckets = [];

            foreach ($values as $value) {
                $buckets[] = FeedPieceBucket::tryFrom($value) ?? throw new InvalidFeedSetting();
            }

            $this->feedSettingsRepository->forPlayer($player)->changePieceBuckets($buckets, $now);

            return;
        }

        if (str_starts_with($message->setting, 'kind:') && is_string($message->value)) {
            $kind = FeedCardKind::tryFrom(substr($message->setting, 5));

            if ($kind === null || in_array($message->value, ['on', 'off'], true) === false) {
                throw new InvalidFeedSetting();
            }

            $this->feedSettingsRepository->forPlayer($player)->switchKind($kind, $message->value === 'on', $now);

            return;
        }

        throw new InvalidFeedSetting();
    }
}
