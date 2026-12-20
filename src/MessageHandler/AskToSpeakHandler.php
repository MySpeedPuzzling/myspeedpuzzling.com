<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Entity\OnlineRaisedHand;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Results\LoungeVoiceAnswer;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVoices;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Microphone" / "Raise hand" in the lounge (docs/features/online-competitions/venue-parts.md §4 "Who may be heard"),
 * under the lounge's lock:
 *
 * 1. Who gets in (LoungeAccess, the board read fresh): `closed`, `taken_out`, `still_solving` are refused (LoungeRefused).
 * 2. Without a number in the day's rooms (no video key yet) nobody could hear them: `not_in_room`.
 * 3. Open already = open. Voices whose page is gone (LiveVideoVoices::isGone()) or whose person solves now (heard by nobody,
 *    LoungeVenue) are deleted - their places are free.
 * 4. Fewer than LoungeVoices::MAX_OPEN open, hands not forced and not `handOnly`: the voice opens (a raised hand of
 *    theirs is lowered). Otherwise their hand is raised (or stays where it is in line) - the answer says their place.
 * Hosts are never counted (`h:*`, no rows).
 */
#[AsMessageHandler]
readonly final class AskToSpeakHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private LiveVideoVoices $liveVideoVoices,
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LoungeRefused
     */
    public function __invoke(AskToSpeak $message): LoungeVoiceAnswer
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $round = $this->roundRepository->get($message->roundId);
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope) ?? throw new LoungeRefused('closed');
        $participantId = $participant->id->toString();
        $entered = $this->participantRoundRepository->findOfParticipantInRound($participantId, $round->id->toString()) !== null;
        $refusal = $this->loungeAccess->refusalOf($day, $participant, $round, $entered, fresh: true);

        $voices = $this->liveVideoVoiceRepository->allOf($day->scope);
        $solving = $this->loungeAccess->stillSolvingAmong($day, [$participantId, ...LoungeVoices::participantsOf($voices)]);

        // The read rule's window too (as ShowLoungeCameraHandler) - else "Microphone" a moment before the start would answer
        // open while nobody hears them
        if ($refusal === null && isset($solving[strtolower($participantId)])) {
            $refusal = 'still_solving';
        }

        if ($refusal !== null) {
            throw new LoungeRefused($refusal);
        }

        if ($message->identity === null) {
            throw new LoungeRefused('not_in_room');
        }

        $scope = $day->scope;
        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $own = null;
        $open = 0;

        foreach ($voices as $voice) {
            if ($voice->participant !== null && $voice->participant->id->equals($participant->id)) {
                $own = $voice;

                continue;
            }

            if ($this->liveVideoVoices->isGone($voice, $nowMs) || ($voice->participant !== null && isset($solving[strtolower($voice->participant->id->toString())]))) {
                $this->liveVideoVoiceRepository->delete($voice);

                continue;
            }

            $open++;
        }

        if ($own !== null) {
            return new LoungeVoiceAnswer(LoungeVoiceAnswer::OPEN);
        }

        $hand = $this->onlineRaisedHandRepository->of($scope, $participantId);

        if ($message->handOnly === false && $day->handsForced() === false && $open < LoungeVoices::MAX_OPEN) {
            if ($hand !== null) {
                $this->onlineRaisedHandRepository->delete($hand);
            }

            $this->liveVideoVoiceRepository->save(new LiveVideoVoice(
                id: Uuid::uuid7(),
                competition: $participant->competition,
                scope: $scope,
                customParticipantId: $message->identity,
                allowedBy: null,
                allowedAt: $now,
                participant: $participant,
                presenceRoundId: strtolower($round->id->toString()),
                presenceKey: strtolower($message->presenceKey),
            ));

            return new LoungeVoiceAnswer(LoungeVoiceAnswer::OPEN);
        }

        $line = $this->onlineRaisedHandRepository->inLine($scope);

        if ($hand === null) {
            $hand = new OnlineRaisedHand(
                id: Uuid::uuid7(),
                competition: $participant->competition,
                scope: $scope,
                participant: $participant,
                raisedAt: $now,
            );
            $this->onlineRaisedHandRepository->save($hand);
            $line[] = $hand;
        }

        $position = 1;

        foreach ($line as $index => $inLine) {
            if ($inLine->participant->id->equals($participant->id)) {
                $position = $index + 1;
            }
        }

        return new LoungeVoiceAnswer(LoungeVoiceAnswer::HAND, $position);
    }
}
