<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;

/**
 * Who has the Stage of a draft event (venue-parts.md §3 "As built: A - Stage", Jan 2026-12-25): an organiser's test run
 * on a draft has it, for the event's team only - so they can rehearse before publishing. Nobody else sees it, as with
 * every draft (404 for anybody else, never in a list, a public watch page or a push to the public). Its voices alone reach
 * every personal link of the test run (decided 2026-12-29, ApiStageController).
 *
 * The personal link's API is stateless (no signed-in user), so the team is the link's own player: proven to be theirs
 * (CompetitionParticipant::isProvenToBeThePlayers() - an organiser's link of their own row, or the player opened it
 * signed in) and allowed to edit the event (COMPETITION_EDIT: its creator, maintainers, its series' and organization's
 * team, an admin). A link without a player - a guest of the join link - is never the team.
 *
 * A published event: everybody the stage's other rules let in (StageAccess, StageGuestRules) - this says yes.
 */
final readonly class StageDraftTeam
{
    public function __construct(
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    public function mayHaveStage(Competition $competition, CompetitionParticipant $participant): bool
    {
        if ($competition->isHiddenAsDraft() === false) {
            return true;
        }

        $player = $participant->player;

        if ($player === null || $participant->isProvenToBeThePlayers() === false) {
            return false;
        }

        return $player->isAdmin
            || $this->getCompetitionPermissions->forPlayer($player->id->toString())->canEditCompetition($competition->id->toString());
    }
}
