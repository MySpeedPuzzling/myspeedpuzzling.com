<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SuspiciousTimes;

use SpeedPuzzling\Web\Query\GetOtherLineUpsAsFast;
use SpeedPuzzling\Web\Query\GetSuspicionEntryFacts;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpMember;
use SpeedPuzzling\Web\Value\OtherLineUpsRequest;
use SpeedPuzzling\Web\Value\PaceReference;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SuspicionGroupEntry;
use SpeedPuzzling\Web\Value\SuspicionGroupExpectation;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What a pair or a team would need for the puzzle, for a time being typed (docs/features/suspicious-time-review.md, "Pairs
 * and teams while typing"). The scan reads the daily run's stored prediction; here the same model answers live - the
 * forward path behind the puzzle page's estimates, as of the solve, the edited result itself left out.
 *
 * Null = nothing may be said about far too fast, the time is judged by the slow floor only:
 *  - the switch is off (TIME_QUESTION_TOGETHER);
 *  - the time is slower than the median pair/team of its size - never far too fast, so nothing is looked up;
 *  - the model has no answer yet (no fit), or the puzzle is secret.
 *
 * An estimate only for a line-up the viewer may see one for (ViewerLineUps, the puzzle page's rule: their own pairs and
 * teams, or visible co-puzzlers with a pace - beside them anybody without an account, who has no pace to give away). The
 * question alone would tell: typing one time after another finds the point where it starts to be asked, and with it how
 * fast a stranger or a private player is. Everybody else gets the limit of the known pace, which depends on nobody.
 */
readonly final class GroupTimeExpectation
{
    private const string KEY = 'entry';

    public function __construct(
        private ViewerLineUps $viewerLineUps,
        private GroupForwardInputs $forwardInputs,
        private GetSuspicionEntryFacts $getEntryFacts,
        private GetOtherLineUpsAsFast $getOtherLineUpsAsFast,
        #[Autowire(param: 'timeQuestionTogether')]
        private bool $enabled,
    ) {
    }

    public function of(
        SuspicionGroupEntry $entry,
        string $puzzleId,
        int $seconds,
        int $piecesCount,
        PuzzlingType $puzzlingType,
        null|PaceReference $reference,
        null|string $excludeTimeId,
        SolveMoment $moment,
    ): null|SuspicionGroupExpectation {
        if ($this->enabled === false || ($reference !== null && $piecesCount * 60 / $seconds < $reference->medianPpm * SuspiciousTimeClassifier::FAST_MIN_COMMUNITY_MEDIAN_SHARE)) {
            return null;
        }

        $lineUp = $this->lineUpOf($entry);

        $predictedSeconds = null;

        if ($lineUp !== null && $entry->unboxed === false) {
            $built = $this->forwardInputs->build($entry->viewer->playerId, [$lineUp], [$puzzleId], $moment->solvedAt, $skipped, $excludeTimeId);

            if ($built === null) {
                return null;
            }

            [$parameters, $rows] = $built;

            if ($rows !== []) {
                $prediction = GroupPredictionModel::predictRow($parameters, $rows[0]['inputs']);
                $predictedSeconds = $prediction->window !== null ? TimePredictionCalculator::seconds(exp($prediction->centre)) : null;
            } elseif (in_array(GroupForwardInputs::NOBODY_WITH_A_PACE, $skipped, true) === false) {
                return null;
            }
        }

        // The rest only keeps a raise away: asked when there may be one
        if ($predictedSeconds !== null && $predictedSeconds < SuspiciousTimeClassifier::PREDICTION_RAISE_RATIO * $seconds) {
            return new SuspicionGroupExpectation($predictedSeconds, earlierRaisedSlow: false, otherLineUpsAsFast: false);
        }

        return new SuspicionGroupExpectation(
            predictedSeconds: $predictedSeconds,
            earlierRaisedSlow: $predictedSeconds !== null
                && $lineUp->teamId !== null
                && $this->getEntryFacts->earlierTogetherRaisedSlow($lineUp->teamId, $puzzleId, $excludeTimeId, $moment),
            otherLineUpsAsFast: $this->getOtherLineUpsAsFast->among([
                new OtherLineUpsRequest(self::KEY, $puzzleId, $puzzlingType, $lineUp?->teamId, $seconds, $excludeTimeId),
            ]) !== [],
        );
    }

    /**
     * The viewer's own pair/team of exactly these people - an archived one too - else a new one of visible co-puzzlers and
     * guests. Null = somebody the viewer may see no estimate for.
     */
    private function lineUpOf(SuspicionGroupEntry $entry): null|LineUp
    {
        $people = self::sorted(array_map(
            static fn (string $input): string => str_starts_with($input, '#') ? mb_strtoupper($input) : TeamComposition::guestMemberKey($input),
            $entry->coPuzzlers,
        ));
        $choices = $this->viewerLineUps->forViewer($entry->viewer);

        foreach ([...$choices->lineUps, ...$choices->archived] as $lineUp) {
            $members = array_map(
                // A masked member's label is their code, a visible one's may be a name
                static fn (LineUpMember $member): string => $member->guest ? TeamComposition::guestMemberKey($member->label) : mb_strtoupper($member->code ?? $member->label),
                $lineUp->members,
            );

            if (self::sorted($members) === $people) {
                return $lineUp;
            }
        }

        $codes = array_values(array_filter($entry->coPuzzlers, static fn (string $input): bool => str_starts_with($input, '#')));
        $guests = count($entry->coPuzzlers) - count($codes);
        $registered = $codes === [] ? null : $this->viewerLineUps->newLineUp($entry->viewer, $codes);

        if ($guests === 0 || ($codes !== [] && $registered === null)) {
            return $registered;
        }

        // New together: nothing of what the registered ones did without the guest is theirs
        return LineUp::create(
            teamId: null,
            playerIds: $registered !== null ? $registered->playerIds : [$entry->viewer->playerId],
            guestCount: $guests,
            name: null,
            members: [],
        );
    }

    /**
     * @param list<string> $people
     * @return list<string>
     */
    private static function sorted(array $people): array
    {
        sort($people, SORT_STRING);

        return $people;
    }
}
