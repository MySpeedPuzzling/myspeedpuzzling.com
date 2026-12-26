<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPicture;

use NumberFormatter;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetResultEventName;
use SpeedPuzzling\Web\Query\GetResultStoryFacts;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\ResultSocial\ResultStoryFacts;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapPredictionCards;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Services\ResultDateFormatter;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\SolvingTime;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Everything the picture editor can write into a picture, in the player's language (docs/features/result-picture.md "What
 * the picture can say"): the script draws these texts as they are and knows no language itself.
 *
 * - The place only where this solve is the player's best on the puzzle - the ranking counts the best one.
 * - The prediction is the members' range, never a verdict. A free player's page carries only that there is one
 *   (`predictionLocked`), never the numbers.
 * - A partner is named by their own public setting (GetResultStoryFacts, like the story card), never by what the viewer may
 *   see: the picture leaves the site.
 */
readonly final class ResultPictureFacts
{
    /** "Getting faster" shows at most this many times, the first one always among them */
    private const int HISTORY_LENGTH = 6;

    public function __construct(
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private GetPlayerProfile $getPlayerProfile,
        private GetResultStoryFacts $getResultStoryFacts,
        private GetResultEventName $getResultEventName,
        private GetSolvingTimePrediction $getSolvingTimePrediction,
        private RecapPredictionCards $recapPredictionCards,
        private PuzzlingTimeFormatter $timeFormatter,
        private ResultDateFormatter $resultDateFormatter,
        private TranslatorInterface $translator,
        private RoundNames $roundNames,
    ) {
    }

    /**
     * @return array{
     *     puzzle: string, brand: string, pieces: string, piecesLine: string, piecesWord: string, player: string, address: null|string, private: bool,
     *     solvedBy: string, seconds: null|int, unfinished: null|string, stampTop: string,
     *     facts: array<string, string>, tiles: array<string, array{string, string}>, best: bool,
     *     history: list<array{label: string, seconds: int}>, historyTitle: null|string, historyLine: null|string,
     *     words: array{done: string, box: string, mine: string}, news: array{name: string, headline: string}, predictionLocked: bool,
     * }
     */
    public function of(SolvedPuzzleDetail $result, PlayerProfile $viewer, string $locale): array
    {
        $numbers = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $numbers->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 1);
        $number = static fn (int|float $value): string => (string) $numbers->format($value);

        $name = PlayerDisplayName::of($viewer->playerName, $viewer->code);
        $solo = $result->players === null;
        $people = 1 + count($result->players ?? []);
        $time = $result->time !== null && $result->time > 0 ? $result->time : null;
        $solves = $solo && $time !== null ? $this->getPlayerSolvedPuzzles->soloByPlayerIdAndPuzzleId($viewer->playerId, $result->puzzleId) : [];
        $own = $this->timesUpTo($result, $solves);
        $earlier = array_slice($own, 0, -1);
        $best = $earlier !== [] && self::isBestOfAll($result, $solves);

        $public = $this->getResultStoryFacts->byTimeId($result->timeId);
        $facts = [];
        $tiles = [];

        ['event' => $event, 'round' => $round, 'roundGeneratedName' => $generatedName] = $this->getResultEventName->byTimeId($result->timeId);

        if ($event !== null) {
            $facts['event'] = $event;
            // Its name may be long: the small line of the tile
            $tiles['event'] = [$this->text('tile.event'), $event];
        }

        if ($round !== null) {
            $round = $this->roundNames->shown($round, $generatedName, $locale);
            $facts['round'] = $round;
            $tiles['round'] = [$round, $this->text('tile.round')];
        }

        if ($result->firstAttempt) {
            $facts['first'] = $this->text('fact.first');
            $tiles['first'] = [$facts['first'], $this->text('tile.first')];
        }

        if ($best) {
            $facts['best'] = $this->text('fact.best');
            $faster = $earlier[array_key_last($earlier)]['seconds'] - (int) $time;
            $tiles['best'] = [$facts['best'], $this->text('tile.best', ['%time%' => $this->timeFormatter->plainTime($faster)])];
        }

        if ($solo === false) {
            $facts['team'] = $this->peopleOf($result, $public, $viewer, $name, $people);
            $tiles['team'] = [$this->text('tile.team', ['%count%' => $people]), $facts['team']];
        }

        // The place everybody sees, as on the share card - never the player's own view of the leaderboard (without the
        // people they blocked, with friends whose profile is private)
        if ($solo && $public?->personalBest === true && $own !== [] && $viewer->rankingOptedOut === false) {
            if ($public->rank !== null && $public->total !== null) {
                $facts['rank'] = $this->text('fact.place', ['%count%' => $public->rank, '%rank%' => $number($public->rank), '%total%' => $number($public->total)]);
                $tiles['rank'] = ['#' . $number($public->rank), $this->text('tile.place', ['%count%' => $public->total])];
            } elseif ($this->getResultStoryFacts->isAloneOnTheBoard($result->puzzleId, $viewer->playerId)) {
                $facts['rank'] = $this->text('fact.first_ever');
                $tiles['rank'] = [$this->text('tile.first_ever'), $this->text('tile.first_ever_line')];
            }
        }

        if ($time !== null) {
            $pace = $number(round((new SolvingTime($time))->calculatePpm($result->piecesCount, $people), 1));
            $facts['ppm'] = $this->text('fact.pace', ['%ppm%' => $pace]);
            $tiles['ppm'] = [$pace, $this->text('tile.pace')];
        }

        $predictionLocked = false;

        if ($solo && $time !== null && $viewer->timePredictionsOptedOut === false) {
            $prediction = $this->getSolvingTimePrediction->resultForTime($result->timeId);

            if ($prediction !== null && $viewer->activeMembership) {
                $range = $this->recapPredictionCards->forSolve($result, $prediction, full: false, withNextTry: false)?->rangeText;

                if ($range !== null) {
                    $facts['prediction'] = $this->text('fact.prediction', ['%range%' => $range]);
                    $tiles['prediction'] = [$range, $this->text('tile.prediction')];
                }
            } else {
                $predictionLocked = $prediction !== null;
            }
        }

        if ($result->finishedAt !== null) {
            $facts['date'] = $this->resultDateFormatter->format($result->finishedAt, $result->datePrecision, ResultDateFormatter::STYLE_MEDIUM, $locale);
        }

        $gettingFaster = count($own) > 1 && $own[0]['seconds'] > $time;

        return [
            'puzzle' => $result->puzzleName,
            'brand' => $result->manufacturerName,
            'pieces' => $number($result->piecesCount),
            'piecesLine' => $this->text('pieces', ['%count%' => $result->piecesCount, '%number%' => $number($result->piecesCount)]),
            'piecesWord' => $this->text('pieces_word', ['%count%' => $result->piecesCount]),
            'player' => $name,
            // Drawn only together with the name (engine.js, addressOf()): a code says who it is just as well
            'address' => ProfileLinkUrl::path($viewer->code),
            'private' => $viewer->isPrivateProfile,
            'solvedBy' => $this->text('solved_by', ['%name%' => $name]),
            'seconds' => $time,
            'unfinished' => $result->piecesPlaced !== null ? $number($result->piecesPlaced) . ' / ' . $number($result->piecesCount) : null,
            'stampTop' => $this->text($time !== null ? 'solved_in' : 'puzzle_word'),
            'facts' => $facts,
            'tiles' => $tiles,
            'best' => $best,
            'history' => $gettingFaster ? self::shortened($own) : [],
            'historyTitle' => $gettingFaster ? $this->text('history.title', ['%time%' => $this->timeFormatter->plainTime($own[0]['seconds'] - $time)]) : null,
            'historyLine' => $gettingFaster ? $this->text('history.line', ['%count%' => count($own)]) : null,
            'words' => [
                'done' => $this->text('done'),
                'box' => $this->text('the_box'),
                'mine' => $this->text('my_table'),
            ],
            // The front page: an unfinished puzzle is named, not called solved
            'news' => [
                'name' => $this->text('news.name'),
                'headline' => $time === null && $result->piecesPlaced !== null ? $result->puzzleName : $this->text('news.headline', ['%puzzle%' => $result->puzzleName]),
            ],
            'predictionLocked' => $predictionLocked,
        ];
    }

    /**
     * @param array<SolvedPuzzle> $solves oldest first
     * @return list<array{label: string, seconds: int}> the player's times on the puzzle up to this solve, which is the
     *         last one - none when it still needs verification
     */
    private function timesUpTo(SolvedPuzzleDetail $result, array $solves): array
    {
        $times = [];

        foreach ($solves as $solve) {
            if ($solve->time !== null && $solve->suspicious === false) {
                $times[] = [
                    'label' => $solve->finishedAt !== null
                        ? $this->resultDateFormatter->format($solve->finishedAt, $solve->datePrecision, ResultDateFormatter::STYLE_COMPACT)
                        : '',
                    'seconds' => $solve->time,
                ];
            }

            if ($solve->timeId === $result->timeId) {
                return $solve->suspicious ? [] : $times;
            }
        }

        return [];
    }

    /**
     * A result added with an older date can be beaten by one solved after it
     *
     * @param array<SolvedPuzzle> $solves
     */
    private static function isBestOfAll(SolvedPuzzleDetail $result, array $solves): bool
    {
        return array_all($solves, static fn (SolvedPuzzle $solve): bool => $solve->timeId === $result->timeId
            || $solve->time === null
            || $solve->suspicious
            || $solve->time > $result->time);
    }

    /**
     * @param list<array{label: string, seconds: int}> $times
     * @return list<array{label: string, seconds: int}>
     */
    private static function shortened(array $times): array
    {
        return count($times) <= self::HISTORY_LENGTH
            ? $times
            : [$times[0], ...array_slice($times, 1 - self::HISTORY_LENGTH)];
    }

    /** Everybody by name, or only how many they were when one of them may not be named to the world */
    private function peopleOf(SolvedPuzzleDetail $result, null|ResultStoryFacts $public, PlayerProfile $viewer, string $name, int $people): string
    {
        // A private player's own name is only ever the "My name" they switch on themself, never part of this line
        $names = [...($viewer->isPrivateProfile ? [] : [$name]), ...($public->withNames ?? [])];

        // Whoever saved the result is left to the caller by GetResultStoryFacts
        if ($public !== null && $result->playerId !== $viewer->playerId && $this->getPlayerProfile->byId($result->playerId)->isPrivateProfile === false) {
            $names[] = $public->playerName;
        }

        $names = array_values(array_unique($names));

        return count($names) === $people ? implode(', ', $names) : $this->text('tile.team', ['%count%' => $people]);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function text(string $key, array $parameters = []): string
    {
        return $this->translator->trans('result_picture.draw.' . $key, $parameters);
    }
}
