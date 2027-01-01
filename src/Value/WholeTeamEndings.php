<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OwnTeammate;
use SpeedPuzzling\Web\Results\OwnWholeTeam;
use Symfony\Component\HttpFoundation\Request;

/**
 * What becomes of the pairs and teams whose rounds a captain gives back: somebody who took their place looks after it, or all of it is
 * cancelled (templates/_whole_team_end.html.twig)
 */
readonly final class WholeTeamEndings
{
    public const string FIELD = 'team_end';
    public const string CANCEL = 'all';

    private function __construct(
        /** @var list<string> rounds given back with everybody in them */
        public array $cancelRoundIds,
        /** @var array<string, string> round id => participant id of who looks after the pair or team from now on */
        public array $handedOver,
        // Since the page was opened somebody has taken their place, and the captain has not said what becomes of it - or whom they chose
        // can look after it no more. Nothing is given back then
        public null|WholeTeamRefusal $refusal,
    ) {
    }

    /**
     * @param array<string, OwnWholeTeam> $teams round id => the captain's own
     * @param list<string> $givenBack
     */
    public static function fromRequest(Request $request, array $teams, array $givenBack): self
    {
        $answers = $request->request->all(self::FIELD);
        $cancelled = [];
        $handedOver = [];
        $refusal = null;

        foreach ($givenBack as $roundId) {
            $answer = $answers[$roundId] ?? null;

            $next = isset($teams[$roundId]) ? array_map(static fn (OwnTeammate $person): string => (string) $person->participantId, $teams[$roundId]->nextCaptains()) : [];

            if (isset($teams[$roundId]) === false || $answer === self::CANCEL) {
                $cancelled[] = $roundId;
            } elseif (is_string($answer) && Uuid::isValid($answer)) {
                // Never cancelled instead: who was to go on with it may have left, the others are still in it
                in_array(strtolower($answer), $next, true) ? $handedOver[$roundId] = strtolower($answer) : $refusal = WholeTeamRefusal::NobodyToHandTo;
            } elseif ($next === []) {
                $cancelled[] = $roundId;
            } else {
                $refusal = WholeTeamRefusal::Unanswered;
            }
        }

        return new self($cancelled, $handedOver, $refusal);
    }
}
