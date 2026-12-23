<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetUnofficialResultRounds;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Results\UnofficialResults\UnofficialResultsDesk;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Unofficial results (docs/features/online-competitions/venue-parts.md §5) for the parts that include them:
 * - `unofficial_results_desk(roundId)` - the results desk's section (unofficial_results/_desk_section.html.twig, only on
 *   the desk behind COMPETITION_EDIT): null and one statement for a round without online timing;
 * - `venue_takes_unofficial_results(organizationId)` - whether the venue's page offers "Send your time"
 *   (online_venue/_send_time_link.html.twig): one statement.
 */
final class UnofficialResultsTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private GetUnofficialRoundResults $getUnofficialRoundResults,
        readonly private GetUnofficialResultRounds $getUnofficialResultRounds,
        readonly private UnofficialResultPhotos $photos,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('unofficial_results_desk', $this->desk(...)),
            new TwigFunction('venue_takes_unofficial_results', $this->venueTakes(...)),
        ];
    }

    public function desk(string $roundId): null|UnofficialResultsDesk
    {
        $window = $this->getUnofficialRoundResults->windowOfRound($roundId, $this->clock->now());

        if ($window === null) {
            return null;
        }

        return new UnofficialResultsDesk(
            results: $this->getUnofficialRoundResults->forHosts($roundId, $this->photos->hostUrl(...)),
            participants: $this->getUnofficialRoundResults->participantsWithoutResult($roundId),
            days: $window['days'],
            closesAt: $window['closes_at'],
            namesAllowed: $window['names_allowed'],
            timezone: $window['timezone'],
            timezoneAssumed: $window['timezone_assumed'],
        );
    }

    public function venueTakes(string $organizationId): bool
    {
        return $this->getUnofficialResultRounds->ofOrganization($organizationId, $this->clock->now()) !== [];
    }
}
