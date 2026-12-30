<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PersonalEstimate;
use SpeedPuzzling\Web\Results\PuzzleCardTimes;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\EstimateBasis;
use SpeedPuzzling\Web\Value\PuzzleCardBox;
use SpeedPuzzling\Web\Value\PuzzleCardBoxLead;
use SpeedPuzzling\Web\Value\PuzzleCardBoxSecondLine;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\PuzzleCardShape;

/**
 * What the viewer's box on the puzzle's card says in every case (docs/features/puzzle-card.md "Your box").
 */
final class PuzzleCardBoxTest extends TestCase
{
    private const int SOLO = 3000;
    private const int UNBOXED = 3400;
    private const int PAIR = 2000;
    private const int TEAM = 1500;
    private const int SOLO_WAITING = 900;
    private const int GROUP_WAITING = 800;

    /**
     * @param list<string> $results
     */
    #[DataProvider('provideCases')]
    public function testWhatTheBoxSays(
        array $results,
        string $viewer,
        null|string $estimate,
        PuzzleCardBoxLead $lead,
        null|int $seconds,
        null|PuzzleCardBoxSecondLine $secondLine,
        bool $twoLines,
    ): void {
        $pictureIsSecret = in_array('secret picture', $results, true);
        $box = PuzzleCardBox::decide(self::times($results), $viewer !== 'free', $viewer === 'member, predictions off', $pictureIsSecret, self::estimate($estimate));

        self::assertSame($lead, $box->lead);
        self::assertSame($seconds, $box->seconds);
        self::assertSame($secondLine, $box->secondLine);
        self::assertSame($twoLines, $box->hasTwoLines);
    }

    /**
     * @return iterable<string, array{list<string>, string, null|string, PuzzleCardBoxLead, null|int, null|PuzzleCardBoxSecondLine, bool}>
     */
    public static function provideCases(): iterable
    {
        yield 'own time, a better next try' => [['solo'], 'member', 'better', PuzzleCardBoxLead::OwnBest, self::SOLO, PuzzleCardBoxSecondLine::Likely, true];
        yield 'own time, the bar is high' => [['solo'], 'member', 'slower', PuzzleCardBoxLead::OwnBest, self::SOLO, PuzzleCardBoxSecondLine::BarHigh, true];
        yield 'own time, the picture still secret' => [['solo', 'secret picture'], 'member', null, PuzzleCardBoxLead::OwnBest, self::SOLO, null, false];
        yield 'own time, the picture still secret, free: no lock' => [['solo', 'secret picture'], 'free', null, PuzzleCardBoxLead::OwnBest, self::SOLO, null, false];
        yield 'a pair counts, the own time waits, the picture still secret' => [['pair', 'solo waits', 'secret picture'], 'free', null, PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Waiting, true];
        yield 'only unboxed, no pace yet: everybody\'s time is not called theirs' => [['unboxed'], 'member', 'community', PuzzleCardBoxLead::OwnBest, self::UNBOXED, PuzzleCardBoxSecondLine::Community, true];
        yield 'own time, free' => [['solo'], 'free', null, PuzzleCardBoxLead::OwnBest, self::SOLO, PuzzleCardBoxSecondLine::ForMembers, true];
        yield 'own time, predictions off' => [['solo'], 'member, predictions off', null, PuzzleCardBoxLead::OwnBest, self::SOLO, null, false];
        yield 'own time leads before a pair and one that waits' => [['solo', 'pair', 'solo waits'], 'member', 'better', PuzzleCardBoxLead::OwnBest, self::SOLO, PuzzleCardBoxSecondLine::Likely, true];
        yield 'only unboxed: the prediction the lists show' => [['unboxed'], 'member', 'first try', PuzzleCardBoxLead::OwnBest, self::UNBOXED, PuzzleCardBoxSecondLine::Likely, true];
        yield 'only unboxed, free' => [['unboxed'], 'free', null, PuzzleCardBoxLead::OwnBest, self::UNBOXED, PuzzleCardBoxSecondLine::ForMembers, true];
        yield 'only unboxed, too little data' => [['unboxed'], 'member', null, PuzzleCardBoxLead::OwnBest, self::UNBOXED, PuzzleCardBoxSecondLine::TooLittleData, true];
        yield 'only unboxed, faster than the prediction' => [['unboxed'], 'member', 'slower first try', PuzzleCardBoxLead::OwnBest, self::UNBOXED, PuzzleCardBoxSecondLine::BarHigh, true];
        yield 'only unboxed, the picture still secret' => [['unboxed', 'secret picture'], 'member', null, PuzzleCardBoxLead::OwnBest, self::UNBOXED, null, false];
        yield 'a pair: what is likely alone stands under it' => [['pair'], 'member', 'first try', PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Likely, true];
        yield 'a pair, free' => [['pair'], 'free', null, PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::ForMembers, true];
        yield 'a pair, predictions off' => [['pair'], 'member, predictions off', null, PuzzleCardBoxLead::PairBest, self::PAIR, null, false];
        yield 'a pair, no pace yet' => [['pair'], 'member', 'community', PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Community, true];
        yield 'a pair, too little data' => [['pair'], 'member', null, PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::TooLittleData, true];
        yield 'a pair, a prediction slower than the time together' => [['pair'], 'member', 'slower first try', PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Likely, true];
        yield 'a team, free' => [['team'], 'free', null, PuzzleCardBoxLead::TeamBest, self::TEAM, PuzzleCardBoxSecondLine::ForMembers, true];
        yield 'a pair stands before a faster team' => [['pair', 'team'], 'member', 'first try', PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Likely, true];
        yield 'a pair counts, the own time waits' => [['pair', 'solo waits'], 'member', null, PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Waiting, true];
        yield 'the same without a membership' => [['pair', 'solo waits'], 'free', null, PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Waiting, true];
        yield 'the same with the predictions off' => [['team', 'solo waits'], 'member, predictions off', null, PuzzleCardBoxLead::TeamBest, self::TEAM, PuzzleCardBoxSecondLine::Waiting, true];
        yield 'a pair counts, another one waits' => [['pair', 'pair waits'], 'member', 'first try', PuzzleCardBoxLead::PairBest, self::PAIR, PuzzleCardBoxSecondLine::Likely, true];
        yield 'only a time that waits' => [['solo waits'], 'member', 'first try', PuzzleCardBoxLead::Waiting, self::SOLO_WAITING, PuzzleCardBoxSecondLine::Likely, true];
        yield 'only a pair time that waits, free' => [['pair waits'], 'free', null, PuzzleCardBoxLead::Waiting, self::GROUP_WAITING, PuzzleCardBoxSecondLine::ForMembers, true];
        yield 'both wait, the own one is said' => [['solo waits', 'pair waits'], 'member', 'first try', PuzzleCardBoxLead::Waiting, self::SOLO_WAITING, PuzzleCardBoxSecondLine::Likely, true];
        yield 'solved without a time' => [['no time'], 'member', 'first try', PuzzleCardBoxLead::Likely, null, null, false];
        yield 'solved without a time, free' => [['no time'], 'free', null, PuzzleCardBoxLead::ForMembers, null, null, false];
        yield 'not solved' => [[], 'member', 'first try', PuzzleCardBoxLead::Likely, null, null, false];
        yield 'not solved, no pace yet' => [[], 'member', 'community', PuzzleCardBoxLead::Community, null, null, false];
        yield 'not solved, nothing to say' => [[], 'member', null, PuzzleCardBoxLead::NoEstimate, null, null, false];
        yield 'not solved, free' => [[], 'free', null, PuzzleCardBoxLead::ForMembers, null, null, false];
        yield 'not solved, the picture still secret' => [['secret picture'], 'member', null, PuzzleCardBoxLead::NoEstimate, null, null, false];
        yield 'not solved, the picture still secret, free: no lock' => [['secret picture'], 'free', null, PuzzleCardBoxLead::NoEstimate, null, null, false];
        yield 'not solved, predictions off' => [[], 'member, predictions off', null, PuzzleCardBoxLead::NoEstimate, null, null, false];
    }

    /**
     * Whatever mix of results, membership and estimate comes: the height is the one the list said, a second line only
     * stands in the high box, nothing of an estimate reaches somebody who may not see it, and none is asked for in vain.
     */
    public function testEveryMixKeepsTheHeightAndTheLocks(): void
    {
        $kinds = ['solo', 'unboxed', 'pair', 'team', 'solo waits', 'pair waits', 'no time', 'secret picture'];

        for ($mix = 0; $mix < 2 ** count($kinds); $mix++) {
            $results = array_values(array_filter($kinds, static fn (int $bit): bool => ($mix & (1 << $bit)) !== 0, ARRAY_FILTER_USE_KEY));
            $times = self::times($results);
            $pictureIsSecret = in_array('secret picture', $results, true);

            foreach (['member', 'free', 'member, predictions off'] as $viewer) {
                foreach (['better', 'slower', 'first try', 'community', null] as $estimate) {
                    $case = sprintf('%s; %s; %s', implode(', ', $results), $viewer, $estimate ?? 'no estimate');
                    $maySee = $viewer === 'member';
                    $box = PuzzleCardBox::decide($times, $viewer !== 'free', $viewer === 'member, predictions off', $pictureIsSecret, $pictureIsSecret ? null : self::estimate($estimate));

                    self::assertSame($times->lines->areTwo($viewer === 'member, predictions off'), $box->hasTwoLines, $case);
                    self::assertTrue($box->secondLine === null || $box->hasTwoLines, $case);
                    self::assertTrue($box->estimate === null || $maySee, $case);
                    // A lock only where a member gets something
                    self::assertTrue(($box->lead !== PuzzleCardBoxLead::ForMembers && $box->secondLine !== PuzzleCardBoxSecondLine::ForMembers) || ($viewer === 'free' && $pictureIsSecret === false), $case);
                    self::assertTrue($box->estimate === null || PuzzleCardBox::usesEstimate($times), $case);
                    self::assertSame($times->hasTime(), $box->lead->isOwnTime(), $case);
                    self::assertSame($times->hasTime(), $box->seconds !== null, $case);
                    self::assertSame($box->secondLine === PuzzleCardBoxSecondLine::Waiting, $box->waitingSeconds !== null, $case);
                }
            }
        }
    }

    /**
     * The list that opens the card says before it comes where the box stands and how high it is (PuzzleCardShape): the same as
     * the card in every mix, but one a list cannot know
     */
    public function testTheListSaysTheShapeOfTheCard(): void
    {
        $kinds = ['solo', 'unboxed', 'pair', 'team', 'solo waits', 'pair waits', 'no time', 'secret picture'];
        $seen = [];

        for ($mix = 0; $mix < 2 ** count($kinds); $mix++) {
            $results = array_values(array_filter($kinds, static fn (int $bit): bool => ($mix & (1 << $bit)) !== 0, ARRAY_FILTER_USE_KEY));
            $times = self::times($results);
            $pictureIsSecret = in_array('secret picture', $results, true);

            foreach (['member', 'free', 'member, predictions off', 'free, predictions off'] as $viewer) {
                $isMember = str_starts_with($viewer, 'member');
                $predictionsOff = str_ends_with($viewer, 'off');

                foreach (['better', 'first try', 'community', null] as $kindOfEstimate) {
                    $estimate = $viewer !== 'member' || $pictureIsSecret ? null : self::estimate($kindOfEstimate);
                    $box = PuzzleCardBox::decide($times, $isMember, $predictionsOff, $pictureIsSecret, $estimate);

                    foreach ($times->solveCount === 0 ? [true, false] : [false] as $nobodySolved) {
                        $case = sprintf('%s; %s; %s; %s', implode(', ', $results), $viewer, $kindOfEstimate ?? 'no estimate', $nobodySolved ? 'nobody' : 'somebody');
                        $onTheCard = PuzzleCardShape::of($nobodySolved && $box->saysOnlyNotSolved($times) ? null : $box);
                        $inTheList = PuzzleCardShape::expected($times->hasTime() ? $times->lines : null, $isMember, $predictionsOff, $nobodySolved, $estimate !== null);
                        $seen[$onTheCard->value] = true;

                        // No list knows that a picture is still secret: there the box comes above the numbers, not under them
                        if ($pictureIsSecret && $viewer === 'free' && $times->hasTime() === false && $nobodySolved === false) {
                            self::assertSame([PuzzleCardShape::One, PuzzleCardShape::Under], [$onTheCard, $inTheList], $case);
                            continue;
                        }

                        self::assertSame($onTheCard, $inTheList, $case);
                    }
                }
            }
        }

        self::assertCount(count(PuzzleCardShape::cases()), $seen, 'Every shape came');
    }

    /**
     * "Not solved yet" alone is left out over "Nobody has a time yet" - never a solve without a time, nor a lock
     */
    public function testOnlyTheBoxWithNothingButNotSolvedIsLeftOut(): void
    {
        $says = static function (array $results, bool $isMember, null|string $estimate): bool {
            /** @var list<string> $results */
            $times = self::times($results);

            return PuzzleCardBox::decide($times, $isMember, false, false, self::estimate($estimate))->saysOnlyNotSolved($times);
        };

        self::assertTrue($says([], true, null));
        self::assertFalse($says(['no time'], true, null));
        self::assertFalse($says([], true, 'first try'));
        self::assertTrue($says([], false, null), 'No lock that may have nothing behind it');
        self::assertFalse($says(['no time'], false, null));
        self::assertFalse($says(['solo waits'], true, null));
    }

    /**
     * @param list<string> $results 'secret picture' among them = the puzzle's picture is still kept secret
     */
    private static function times(array $results): PuzzleCardTimes
    {
        $has = array_fill_keys($results, true);

        return new PuzzleCardTimes(
            solveCount: count(array_diff($results, ['secret picture'])),
            bestSoloSeconds: match (true) {
                isset($has['solo']) => self::SOLO,
                isset($has['unboxed']) => self::UNBOXED,
                default => null,
            },
            bestPairSeconds: isset($has['pair']) ? self::PAIR : null,
            bestTeamSeconds: isset($has['team']) ? self::TEAM : null,
            waitingSoloSeconds: isset($has['solo waits']) ? self::SOLO_WAITING : null,
            waitingGroupSeconds: isset($has['pair waits']) ? self::GROUP_WAITING : null,
            lines: PuzzleCardLines::of(array_filter([
                PuzzleCardLines::SOLO => isset($has['solo']) || isset($has['unboxed']),
                PuzzleCardLines::SOLO_WAITING => isset($has['solo waits']),
                PuzzleCardLines::GROUP => isset($has['pair']) || isset($has['team']),
                PuzzleCardLines::GROUP_WAITING => isset($has['pair waits']),
            ]), isset($has['secret picture'])),
        );
    }

    private static function estimate(null|string $kind): null|PersonalEstimate
    {
        return match ($kind) {
            null => null,
            'community' => new PersonalEstimate('p', 500, EstimateBasis::Community, null, 7, null, false, communitySeconds: 3470, communityPlayers: 312),
            'first try' => self::prediction(EstimateBasis::Measured, 3300, null),
            'slower first try' => self::prediction(EstimateBasis::Measured, 3900, null),
            'better' => self::prediction(EstimateBasis::YourSolves, 2400, self::SOLO),
            'slower' => self::prediction(EstimateBasis::YourSolves, 3900, self::SOLO),
            default => throw new \LogicException($kind),
        };
    }

    private static function prediction(EstimateBasis $basis, int $seconds, null|int $best): PersonalEstimate
    {
        return new PersonalEstimate('p', 500, $basis, new TimePredictionResult($seconds, $seconds - 200, $seconds + 200, 1.0), 12, DifficultyTier::Average, false, bestSeconds: $best);
    }
}
