<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventResultsImport;

use SpeedPuzzling\Web\Results\EventResultClaimContext;
use SpeedPuzzling\Web\Value\Puzzler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Names one claim of an imported event result in an address: "Not on our team" (docs/features/event-results-import/README.md
 * "Gates"). A short HMAC of the result and the player - it opens nothing by itself, who may remove the claim is asked
 * of the viewer (RemoveEventResultClaimController). Bound to the result of the address: another result, another mark.
 */
readonly final class EventResultClaimMark
{
    public const string REQUIREMENT = '[0-9a-f]{32}';

    private const int LENGTH = 32;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    public function of(string $timeId, string $playerId): string
    {
        return substr(hash_hmac('sha256', 'event-result-claim|' . strtolower($timeId) . '|' . strtolower($playerId), $this->secret), 0, self::LENGTH);
    }

    public function claimer(EventResultClaimContext $context, string $timeId, string $mark): null|Puzzler
    {
        return array_find(
            $context->claimers,
            fn (Puzzler $claimer): bool => $claimer->playerId !== null && hash_equals($this->of($timeId, $claimer->playerId), $mark),
        );
    }
}
