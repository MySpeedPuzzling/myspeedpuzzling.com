<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Message\EndStageGuest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\Stage\StageGuestLeaves;
use SpeedPuzzling\Web\Services\Stage\StageGuestRules;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's "Thank you" to a guest on the stage, or the withdrawal of an invitation not answered yet (EndStageGuest):
 * StageGuestLeaves - off the spotlight, voice taken back, in the hall still. An invitation over already stays as it is.
 * Only an invitation to this event's stage (else not found). Returns it.
 */
#[AsMessageHandler]
readonly final class EndStageGuestHandler
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
        private PlayerRepository $playerRepository,
        private StageGuestRules $stageGuestRules,
        private StageGuestLeaves $stageGuestLeaves,
    ) {
    }

    /**
     * @throws StudioInviteNotFound
     */
    public function __invoke(EndStageGuest $message): StudioInvite
    {
        $invite = $this->studioInviteRepository->getOnStageForUpdate($message->inviteId);
        $day = $this->stageGuestRules->dayOf($message->competitionId, $message->scope, $invite->round)
            ?? throw new StudioInviteNotFound();

        $this->stageGuestLeaves->leave($day, $invite, $message->hostPlayerId === null ? null : $this->playerRepository->get($message->hostPlayerId));

        return $invite;
    }
}
