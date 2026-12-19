<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineLounge;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineLoungeChat;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's switch of a lounge (venue-parts.md §4 "Moderation", block 5) - its row made on the first switch:
 * "Mute everyone" empties the list of open microphones and turns "Hands only" on; "Close the lounge" also closes every
 * microphone (nobody is in it any more). Logged. A scope that is no lounge day of the event: `closed`.
 */
#[AsMessageHandler]
readonly final class ChangeOnlineLoungeHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private OnlineLoungeRepository $onlineLoungeRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private LoungeDays $loungeDays,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LoungeRefused
     */
    public function __invoke(ChangeOnlineLounge $message): void
    {
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope) ?? throw new LoungeRefused('closed');
        $competition = $this->competitionRepository->get($message->competitionId);
        $lounge = $this->onlineLoungeRepository->ofScope($day->scope);

        if ($lounge === null) {
            $lounge = new OnlineLounge(Uuid::uuid7(), $competition, $day->scope);
            $this->onlineLoungeRepository->save($lounge);
        }

        $muteAll = in_array($message->change, [OnlineModerationActionType::MuteEveryone, OnlineModerationActionType::CloseLounge], true);

        switch ($message->change) {
            case OnlineModerationActionType::MuteEveryone:
            case OnlineModerationActionType::HandsOnly:
                $lounge->handsForced = true;
                break;
            case OnlineModerationActionType::HandsFree:
                $lounge->handsForced = false;
                break;
            case OnlineModerationActionType::ChatOpen:
                $lounge->chat = OnlineLoungeChat::Open;
                break;
            case OnlineModerationActionType::ChatSlow:
                $lounge->chat = OnlineLoungeChat::Slow;
                break;
            case OnlineModerationActionType::ChatClosed:
                $lounge->chat = OnlineLoungeChat::Closed;
                break;
            case OnlineModerationActionType::CloseLounge:
                $lounge->close($this->clock->now());
                break;
            case OnlineModerationActionType::ReopenLounge:
                $lounge->reopen();
                break;
            default:
                throw new LoungeRefused('invalid');
        }

        if ($muteAll) {
            foreach ($this->liveVideoVoiceRepository->allOf($day->scope) as $voice) {
                $this->liveVideoVoiceRepository->delete($voice);
            }
        }

        $this->loungeLog->record($competition, $day->scope, $message->change, $message->hostPlayerId);
    }
}
