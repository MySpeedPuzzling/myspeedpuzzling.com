<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetPublicOnlineGiveaways;
use SpeedPuzzling\Web\Results\PublicOnlineGiveaway;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayWins;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Giveaways on the pages that are not the hosts' (docs/features/online-competitions/venue-parts.md §6 "Who sees what"):
 * - `online_giveaways(competitionId)` - the event's giveaways as everybody sees them (GetPublicOnlineGiveaways), for
 *   online_giveaways/_public.html.twig; called only when the event's own statement said it has some
 *   (CompetitionEvent::$hasGiveaways), so a page without one runs no statement;
 * - `online_giveaway_choices_waiting(participantId)` - how many of a participant's wins wait for their choice (the
 *   venue's welcome back card - its personal link chooses);
 * - `online_giveaway_viewer_wins(competitionId)` - the signed-in viewer's own wins of the event, keyed by the giveaway
 *   (OnlineGiveawayWins::ofPlayerInEvent()) - the round's results page lets the winner choose right there; nobody
 *   signed in = none, without a statement.
 */
final class OnlineGiveawaysTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private GetPublicOnlineGiveaways $getPublicOnlineGiveaways,
        readonly private OnlineGiveawayWins $onlineGiveawayWins,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('online_giveaways', $this->ofCompetition(...)),
            new TwigFunction('online_giveaway_choices_waiting', $this->onlineGiveawayWins->waitingForChoice(...)),
            new TwigFunction('online_giveaway_viewer_wins', $this->ofViewer(...)),
        ];
    }

    /**
     * @return array<string, array{participantId: string, winnerId: string, giveawayId: string, title: string, by: null|string, chosen: null|string, mayChoose: bool, waitingFor: int, prizes: list<array{id: string, name: string, left: int}>}>
     */
    public function ofViewer(string $competitionId): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile === null ? [] : $this->onlineGiveawayWins->ofPlayerInEvent($competitionId, $profile->playerId);
    }

    /**
     * @return list<PublicOnlineGiveaway>
     */
    public function ofCompetition(string $competitionId): array
    {
        return $this->getPublicOnlineGiveaways->ofCompetition($competitionId);
    }
}
