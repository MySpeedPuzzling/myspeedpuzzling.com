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
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageGuests;
use SpeedPuzzling\Web\Services\Stage\StageSpotlight;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineLoungeChat;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's switch of a lounge (venue-parts.md §4 "Moderation", block 5) - its row made on the first switch:
 * "Mute everyone" empties the list of open microphones and turns "Hands only" on; "Close the lounge" also closes every
 * microphone (nobody is in it any more). Both keep the voice of a guest standing on the Stage (StageGuests - the Stage is
 * its own room, venue-parts.md §3 "As built: A - Stage"). Logged. A scope that is no lounge day of the event: `closed`.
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
        private OnlineStageRepository $onlineStageRepository,
        private StageGuests $stageGuests,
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
            // The Stage is its own room (2026-12-24): who stands on it keeps the voice their Join opened - a host's Mute of
            // that one person or "Thank you" ends them, never the lounge's switch for everybody
            $standing = $this->standingGuests($day);

            foreach ($this->liveVideoVoiceRepository->allOf($day->scope) as $voice) {
                if ($voice->participant !== null && in_array(strtolower($voice->participant->id->toString()), $standing, true)) {
                    continue;
                }

                $this->liveVideoVoiceRepository->delete($voice);
            }
        }

        $this->loungeLog->record($competition, $day->scope, $message->change, $message->hostPlayerId);
    }

    /**
     * The participants standing on the day's Stage now (StageGuests) - read before any voice goes, no statement while
     * nobody was asked to it
     *
     * @return list<string> lower-case participant ids
     */
    private function standingGuests(LoungeDay $day): array
    {
        $stage = $this->onlineStageRepository->ofDay($day->competitionId, StageDays::dateOf($day));
        $asked = $stage === null ? [] : StageSpotlight::participantsOf($stage->spotlight());

        return $asked === [] ? [] : $this->stageGuests->shownAmong($day, $asked);
    }
}
