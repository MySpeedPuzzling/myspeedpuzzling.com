<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Repository\ModerationEscalationRepository;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\MergeDecisionSource;

/**
 * The one check every deciding handler of a moderator review makes before it changes anything
 * (docs/features/moderation-escalation.md): an item a moderator passed to the team ("Not sure") is decided only by an
 * admin - or through the internal API, which is admin by its token. Read-only; nothing closes the escalation, the
 * item simply no longer waits once decided.
 */
readonly final class ModerationEscalationGuard
{
    public function __construct(
        private ModerationEscalationRepository $moderationEscalationRepository,
    ) {
    }

    /**
     * @throws ModerationItemWithTheTeam
     */
    public function assertDecidable(
        EscalationSubject $subject,
        string $subjectId,
        Player $decider,
        MergeDecisionSource $source = MergeDecisionSource::AdminUi,
    ): void {
        if ($decider->isAdmin || $source === MergeDecisionSource::InternalApi) {
            return;
        }

        if ($this->moderationEscalationRepository->findOpen($subject, $subjectId) !== null) {
            throw new ModerationItemWithTheTeam();
        }
    }
}
