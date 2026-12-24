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
use SpeedPuzzling\Web\Services\Stage\StageGuests;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Microphone" / "Raise hand" in the lounge (docs/features/online-competitions/venue-parts.md §4 "Who may be heard"),
 * under the lounge's lock:
 *
 * 1. Who gets in (LoungeAccess, the board read fresh): `closed`, `taken_out`, `still_solving` are refused (LoungeRefused).
 * 2. Without a number in the day's rooms (no video key yet) nobody could hear them: `not_in_room`.
 * 3. Open already = open. Voices whose page is gone (LiveVideoVoices::isGone()) or that count no longer (opened before a
 *    round of theirs, LoungeAccess::countingAmong()) are deleted - their places are free. Their own such voice is none: it
 *    opens by this tap, under the same rules as a new one.
 * 4. Fewer than LoungeVoices::MAX_OPEN open, hands not forced and not `handOnly`: the voice opens (a raised hand of
 *    theirs is lowered). Otherwise their hand is raised (or stays where it is in line) - the answer says their place.
 * Hosts are never counted (`h:*`, no rows).
 *
 * **A guest standing on the stage** (StageGuests) who turned their own microphone off opens it again at once: the stage
 * is its own room - a closed lounge, forced hands and the lounge's count do not hold them back (their Raise hand stays a hand).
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
        private StageGuests $stageGuests,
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

        // The read rule's window too (as ShowLoungeCameraHandler) - else "Microphone" a moment before the start would answer
        // open while nobody hears them
        if ($refusal === null && $this->loungeAccess->stillSolvingAmong($day, [$participantId]) !== []) {
            $refusal = 'still_solving';
        }

        // On the stage (their own microphone off): its own room, whatever the lounge's switch
        $onStage = $message->handOnly === false && $this->stageGuests->shownAmong($day, [$participantId]) !== [];

        if ($refusal === 'closed' && $onStage) {
            $refusal = null;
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
        $counting = $this->loungeAccess->countingAmong($day, $voices);

        foreach ($voices as $voice) {
            $isOwn = $voice->participant !== null && $voice->participant->id->equals($participant->id);
            $counts = in_array($voice, $counting, true) && $this->liveVideoVoices->isGone($voice, $nowMs) === false;

            if ($isOwn && $counts) {
                return new LoungeVoiceAnswer(LoungeVoiceAnswer::OPEN);
            }

            if ($isOwn) {
                $own = $voice;
            } elseif ($counts) {
                $open++;
            } else {
                $this->liveVideoVoiceRepository->delete($voice);
            }
        }

        $hand = $this->onlineRaisedHandRepository->of($scope, $participantId);

        if ($onStage || ($message->handOnly === false && $day->handsForced() === false && $open < LoungeVoices::MAX_OPEN)) {
            if ($hand !== null) {
                $this->onlineRaisedHandRepository->delete($hand);
            }

            // One of before their round, or of a page that was gone: this tap opens it
            if ($own !== null) {
                $own->openedAgain(null, $now, strtolower($round->id->toString()), strtolower($message->presenceKey));

                return new LoungeVoiceAnswer(LoungeVoiceAnswer::OPEN);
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

        if ($own !== null) {
            $this->liveVideoVoiceRepository->delete($own);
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
