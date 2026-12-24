<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who may be asked to the stage and step onto it (venue-parts.md §3 "People on the stage") - asked by AskToStage and by
 * the guest's "Join" (AnswerStageInvite) alike, under the lounge's lock, with the board read fresh. **The lounge's own
 * rule, nothing of its own** (a camera's: ShowLoungeCameraHandler):
 *
 * - `closed` outside the stage's window only (StageGuests::isWithinWindow(): before the day's first start, after its
 *   end - a host's "Close the lounge" is no reason, 2026-12-24),
 *   `taken_out`, `still_solving` (LoungeAccess::refusalOf(), and the read rule's window: a scheduled start a
 *   minute or less away - stillSolvingAmong()) - "Somebody still solving cannot be asked; the server refuses";
 *   in a round with extra time (extra-time.md) an entrant of the round without a standing finish on its board is still
 *   solving while the extra time runs (stillSolvingInExtraTime()) - "ended" is the limit there, people puzzle on;
 * - `solved_ahead`: their camera stays off until a round they solved in advance has ended (AdvanceCamera);
 * - `not_in_room`: no id in the day's hall (LiveVideoKeys::hallIdentityOf() - a simple timer, no entry, no key yet):
 *   nobody could see or hear them.
 *
 * What holds on read is StageGuests (the same rule, asked where the stage is drawn).
 */
final readonly class StageGuestRules
{
    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private AdvanceCamera $advanceCamera,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineBoard $onlineBoard,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The day of the scope - null when the round is not one of its rounds
     */
    public function dayOf(string $competitionId, string $scope, CompetitionRound $round): null|LoungeDay
    {
        $day = $this->loungeDays->ofScope($competitionId, $scope);

        return $day !== null && in_array(strtolower($round->id->toString()), $day->roundIds(), true) ? $day : null;
    }

    /**
     * @throws StudioInviteRefused
     */
    public function assertMayStand(LoungeDay $day, CompetitionParticipant $participant, CompetitionRound $round, null|string $identity): void
    {
        $participantId = $participant->id->toString();
        $entered = $this->participantRoundRepository->findOfParticipantInRound($participantId, $round->id->toString()) !== null;
        $refusal = $this->loungeAccess->refusalOf($day, $participant, $round, $entered, fresh: true);

        // The stage's window, not the lounge's switch (StageGuests::isWithinWindow()): a lounge a host closed still has a
        // stage - who is taken out or still solving is asked again here, as refusalOf() stopped at `closed`
        if ($refusal === 'closed' && StageGuests::isWithinWindow($day, $this->clock->now())) {
            $refusal = $this->loungeAccess->isTakenOut($participant)
                ? 'taken_out'
                : ($this->loungeAccess->isFilmingInAdvance($participant) || $this->loungeAccess->isStillSolving($participant, $round, $entered, fresh: true) ? 'still_solving' : null);
        }

        if ($refusal === null && ($this->loungeAccess->stillSolvingAmong($day, [$participantId]) !== [] || ($entered && $this->stillSolvingInExtraTime($participantId, $round)))) {
            $refusal = 'still_solving';
        }

        if ($refusal !== null) {
            throw StudioInviteRefused::because($refusal);
        }

        if ($this->advanceCamera->staysOffNowFor($participantId) !== null) {
            throw StudioInviteRefused::because(StudioInviteRefused::SOLVED_AHEAD);
        }

        if ($identity === null) {
            throw StudioInviteRefused::because('not_in_room');
        }
    }

    /**
     * The round's limit has passed, its extra time still runs, and the board (fresh) holds no row of theirs - no finish
     * that stands, no official result, no pieces: they keep going (doing nothing is keeping going, OnlineExtraTime)
     */
    private function stillSolvingInExtraTime(string $participantId, CompetitionRound $round): bool
    {
        $roundId = $round->id->toString();
        $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

        if ($onlineRound === null || RoundClock::ofOnlineRound($onlineRound, $this->clock->now())->isInExtraTime() === false) {
            return false;
        }

        $participantId = strtolower($participantId);

        foreach ($this->onlineBoard->fresh($roundId)['rows'] ?? [] as $row) {
            if (in_array($participantId, $row['ids'], true)) {
                return false;
            }
        }

        return true;
    }
}
