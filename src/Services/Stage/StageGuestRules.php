<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * Who may be asked to the stage and step onto it (venue-parts.md §3 "People on the stage") - asked by AskToStage and by
 * the guest's "Join" (AnswerStageInvite) alike, under the lounge's lock, with the board read fresh. **The lounge's own
 * rule, nothing of its own** (a camera's: ShowLoungeCameraHandler):
 *
 * - `closed`, `taken_out`, `still_solving` (LoungeAccess::refusalOf(), and the read rule's window: a scheduled start a
 *   minute or less away - stillSolvingAmong()) - "Somebody still solving cannot be asked; the server refuses";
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

        if ($refusal === null && $this->loungeAccess->stillSolvingAmong($day, [$participantId]) !== []) {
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
}
