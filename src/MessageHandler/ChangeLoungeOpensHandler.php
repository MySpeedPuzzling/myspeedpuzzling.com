<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Message\ChangeLoungeOpens;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Stage\StageGuestsStanding;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Changed during the evening, whoever the lounge no longer lets in is out of it at once: their camera and their seat at a
 * table by the rule of reading (LoungeAccess), their microphone is closed here - as by "Close the lounge", except the voice
 * of a guest standing on the Stage. The open pages read again after the commit.
 */
#[AsMessageHandler]
readonly final class ChangeLoungeOpensHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private StageGuestsStanding $stageGuestsStanding,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function __invoke(ChangeLoungeOpens $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        if ($competition->loungeOpens() === $message->opens) {
            // Chosen now, also when it is what the event had without a choice
            $competition->changeLoungeOpens($message->opens);

            return;
        }

        $competition->changeLoungeOpens($message->opens);

        foreach ($this->loungeDays->allOf($message->competitionId) as $day) {
            $day = $day->opening($message->opens);
            $voices = [];

            foreach ($this->liveVideoVoiceRepository->allOf($day->scope) as $voice) {
                if ($voice->participant !== null) {
                    $voices[strtolower($voice->participant->id->toString())] = $voice;
                }
            }

            if ($voices === []) {
                continue;
            }

            $out = array_diff_key(
                $this->loungeAccess->notLetInAmong($day, array_map(strval(...), array_keys($voices)), fresh: true),
                array_flip($this->stageGuestsStanding->of($day)),
            );

            foreach (array_intersect_key($voices, $out) as $voice) {
                $this->liveVideoVoiceRepository->delete($voice);
            }
        }

        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId), [new DispatchAfterCurrentBusStamp()]);
    }
}
