<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMessageSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLinkUrl;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundStartPage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundTools;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Online timing in templates (docs/features/online-competitions/):
 * - `online_round_tools(roundId)` - the event of a round that uses online timing when the viewer may set it up, null
 *   otherwise (OnlineRoundTools); official_results/_round_tool_links.html.twig asks it for rounds of online events only;
 * - `online_link_url(token)` - the address of a personal link (OnlineLinkUrl);
 * - `online_start_url(roundId, query)` - where "Start timer" of such a round leads (OnlineRoundStartPage);
 * - `online_round_people(roundId)` - how many take part in a round (the shared board's `total`, OnlineBoard), null without one.
 */
final class OnlineRoundsTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private OnlineRoundTools $onlineRoundTools,
        readonly private OnlineLinkUrl $onlineLinkUrl,
        readonly private OnlineRoundStartPage $onlineRoundStartPage,
        readonly private OnlineBoard $onlineBoard,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('online_round_tools', $this->onlineRoundTools->forRound(...)),
            new TwigFunction('online_link_url', $this->onlineLinkUrl->of(...)),
            new TwigFunction('online_start_url', $this->onlineRoundStartPage->of(...)),
            new TwigFunction('online_round_people', fn (string $roundId): null|int => $this->onlineBoard->of($roundId)['counts']['total'] ?? null),
            // The hosts' data-free topic of a round's messages (venue-parts.md §2, online_rounds/_messages.html.twig)
            new TwigFunction('online_messages_topic', OnlineMessageSignal::hostsTopic(...)),
            new TwigFunction('online_venue_attendance_topic', OnlineVenueLiveUpdates::attendanceTopic(...)),
        ];
    }
}
