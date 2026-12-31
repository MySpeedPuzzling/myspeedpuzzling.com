<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PushSettings;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\AnswerQuietNotice;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PushSettingsRepository;
use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A yes is for the bell and the phone. A switch of the phone the player turned off themselves stays off.
 */
#[AsMessageHandler]
readonly final class AnswerQuietNoticeHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private QuietNoticeAnswerRepository $quietNoticeAnswerRepository,
        private PushSettingsRepository $pushSettingsRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(AnswerQuietNotice $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $this->quietNoticeAnswerRepository->answer($player, $message->notice, $message->isOn, $this->clock->now());

        if ($message->isOn === false) {
            return;
        }

        $settings = $this->pushSettingsRepository->find($message->playerId);

        if ($settings === null) {
            $settings = new PushSettings($player);
            $this->pushSettingsRepository->save($settings);
        }

        $settings->switchOnUnlessTurnedOff($message->notice->push());
    }
}
