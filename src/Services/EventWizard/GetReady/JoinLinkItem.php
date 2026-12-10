<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard\GetReady;

use SpeedPuzzling\Web\Results\GetReadyFacts;
use SpeedPuzzling\Web\Results\GetReadyRow;

/**
 * "Join link - share it" (docs/features/online-competitions/join-link.md §3.6, D2): an online event whose join link is
 * on. The link itself with Copy / Share under the label, "N joined" as the note; done once somebody joined through it.
 * Links the Online timing page's Join link card. For every organiser (managing online timing is COMPETITION_EDIT).
 */
readonly final class JoinLinkItem implements GetReadyItem
{
    public function order(): int
    {
        return 45;
    }

    public function row(GetReadyFacts $facts): null|GetReadyRow
    {
        $onlineRound = $facts->firstOnlineRound();

        // A join link exists only for an online event (EnableOnlineJoin refuses otherwise - an edition by its series, so
        // the event's own is_online is not asked)
        if ($facts->onlineJoinToken === null || $onlineRound === null) {
            return null;
        }

        return new GetReadyRow(
            key: 'join_link',
            labelKey: 'event_wizard.get_ready.join_link',
            done: $facts->onlineJoiners > 0,
            route: 'online_round_settings',
            routeParameters: ['roundId' => $onlineRound->roundId, '_fragment' => 'online-join-link'],
            linkKey: 'event_wizard.get_ready.link.manage',
            noteKey: 'online_rounds.join_link.joined',
            noteParameters: ['%count%' => $facts->onlineJoiners],
            copyRoute: 'online_join_link',
            copyRouteParameters: ['token' => $facts->onlineJoinToken],
        );
    }
}
