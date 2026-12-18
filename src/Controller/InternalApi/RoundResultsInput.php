<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * The body of `PUT /internal-api/rounds/{roundId}/results` (RoundResultsController), shape only - which entry, puzzle
 * and piece count is the controller's business against the round:
 *
 *     {"results": [{"participantId": "<competition_participant id>" | "entry": "team:<id>" | "participant_round:<id>",
 *                   "puzzleId"?: "<puzzle id>", "finished": true, "seconds": 2710, "missingPieces"?: 1,
 *                   "lineUp"?: "everyone" | "one_missing" | "substitute"},
 *                  {"participantId": "…", "puzzleId"?: "…", "finished": false, "missingPieces": 12 | "piecesPlaced": 488},
 *                  {"participantId": "…", "absent": true},
 *                  {"participantId": "…", "clear": true}]}
 *
 * `lineUp` (who played a pair's/team's result, official-results.md "Who played") goes with a finished or unfinished
 * result only; left out = as the entry has it.
 *
 * Every shape problem of every item is collected - 400 with `results[<index>].<field>`.
 *
 * @phpstan-type RoundResultItem array{index: int, participantId: null|string, entry: null|RoundEntryRef, puzzleId: null|string, kind: 'finished'|'unfinished'|'absent'|'clear', seconds: null|int, missingPieces: null|int, piecesPlaced: null|int, lineUpSent: bool, lineUp: null|RoundEntryLineUp}
 */
final readonly class RoundResultsInput
{
    public const int MAX_RESULTS = 500;

    private const array FIELDS = ['participantId', 'entry', 'puzzleId', 'finished', 'seconds', 'missingPieces', 'piecesPlaced', 'lineUp', 'absent', 'clear'];

    /**
     * @param array<string, mixed> $body
     * @return list<RoundResultItem>
     * @throws InternalApiInvalidInput
     */
    public static function parse(array $body): array
    {
        $errors = [];

        foreach (array_keys($body) as $field) {
            if ($field !== 'results') {
                $errors[(string) $field] = 'is not a field of this endpoint (known: results).';
            }
        }

        $results = $body['results'] ?? null;

        if (!is_array($results) || !array_is_list($results) || $results === []) {
            $errors['results'] = 'must be a non-empty list of {participantId | entry, puzzleId?, finished, seconds?, missingPieces?, piecesPlaced?, lineUp?, absent?, clear?}.';

            throw new InternalApiInvalidInput($errors);
        }

        if (count($results) > self::MAX_RESULTS) {
            $errors['results'] = sprintf('at most %d results per request.', self::MAX_RESULTS);

            throw new InternalApiInvalidInput($errors);
        }

        $items = [];

        foreach ($results as $index => $result) {
            $item = self::item($index, $result, $errors);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        if ($errors !== []) {
            throw new InternalApiInvalidInput($errors);
        }

        return $items;
    }

    /**
     * @param array<string, string> $errors
     * @return null|RoundResultItem
     */
    private static function item(int $index, mixed $result, array &$errors): null|array
    {
        $at = static fn (string $field): string => sprintf('results[%d].%s', $index, $field);

        if (!is_array($result) || ($result !== [] && array_is_list($result))) {
            $errors[sprintf('results[%d]', $index)] = 'must be an object.';

            return null;
        }

        $before = count($errors);

        foreach (array_keys($result) as $field) {
            if (!in_array($field, self::FIELDS, true)) {
                $errors[$at((string) $field)] = sprintf('is not a field of a result (known: %s).', implode(', ', self::FIELDS));
            }
        }

        $participantId = $result['participantId'] ?? null;
        $entry = $result['entry'] ?? null;
        $entryRef = null;

        if (($participantId === null) === ($entry === null)) {
            $errors[$at('participantId')] = 'send exactly one of "participantId" (a participant of the event) and "entry" ("team:<id>" / "participant_round:<id>" from the GET).';
        } elseif ($participantId !== null && (!is_string($participantId) || !Uuid::isValid($participantId))) {
            $errors[$at('participantId')] = 'must be a UUID.';
        } elseif ($entry !== null) {
            $entryRef = RoundEntryRef::tryFromString($entry);

            if ($entryRef === null) {
                $errors[$at('entry')] = 'must be "team:<id>" or "participant_round:<id>".';
            }
        }

        $puzzleId = $result['puzzleId'] ?? null;

        if ($puzzleId !== null && (!is_string($puzzleId) || !Uuid::isValid($puzzleId))) {
            $errors[$at('puzzleId')] = 'must be a UUID.';
        }

        $absent = $result['absent'] ?? false;
        $clear = $result['clear'] ?? false;

        if (!is_bool($absent)) {
            $errors[$at('absent')] = 'must be true or false.';
        }

        if (!is_bool($clear)) {
            $errors[$at('clear')] = 'must be true or false.';
        }

        $finished = $result['finished'] ?? null;
        $seconds = $result['seconds'] ?? null;
        $missingPieces = $result['missingPieces'] ?? null;
        $piecesPlaced = $result['piecesPlaced'] ?? null;

        foreach (['seconds' => $seconds, 'missingPieces' => $missingPieces, 'piecesPlaced' => $piecesPlaced] as $field => $value) {
            if ($value !== null && !is_int($value)) {
                $errors[$at($field)] = 'must be an integer.';
            }
        }

        $lineUpSent = array_key_exists('lineUp', $result);
        $lineUpValue = $result['lineUp'] ?? null;
        $lineUp = null;

        if ($lineUpSent && $lineUpValue !== RoundEntryLineUp::EVERYONE) {
            $lineUp = is_string($lineUpValue) ? RoundEntryLineUp::tryFrom($lineUpValue) : null;

            if ($lineUp === null) {
                $errors[$at('lineUp')] = sprintf('must be "%s", "%s" or "%s".', RoundEntryLineUp::EVERYONE, RoundEntryLineUp::OneMissing->value, RoundEntryLineUp::Substitute->value);
            }
        }

        $kind = null;

        if ($absent === true || $clear === true) {
            if ($lineUpSent) {
                $errors[$at('lineUp')] = sprintf('is not sent with "%s" - who played goes with a result somebody played.', $absent === true ? 'absent' : 'clear');
            }

            if ($absent === true && $clear === true) {
                $errors[$at('absent')] = 'send "absent" (did not start) or "clear" (no result), not both.';
            }

            foreach (['finished' => $finished, 'seconds' => $seconds, 'missingPieces' => $missingPieces, 'piecesPlaced' => $piecesPlaced, 'puzzleId' => $puzzleId] as $field => $value) {
                if ($value !== null) {
                    $errors[$at($field)] = sprintf('is not sent with "%s".', $absent === true ? 'absent' : 'clear');
                }
            }

            $kind = $absent === true ? 'absent' : 'clear';
        } elseif (!is_bool($finished)) {
            $errors[$at('finished')] = 'is required: true (a time) or false (unfinished when time ran out) - or send "absent": true / "clear": true.';
        } elseif ($finished) {
            if ($seconds === null) {
                $errors[$at('seconds')] = 'is required for a finished result.';
            } elseif (is_int($seconds) && ($seconds < 1 || $seconds > RoundEntryResult::MAX_SECONDS)) {
                $errors[$at('seconds')] = sprintf('must be 1..%d.', RoundEntryResult::MAX_SECONDS);
            }

            if ($piecesPlaced !== null) {
                $errors[$at('piecesPlaced')] = 'is only for an unfinished result.';
            }

            $kind = 'finished';
        } else {
            if ($seconds !== null) {
                $errors[$at('seconds')] = 'is not sent for an unfinished result - it takes the round\'s time limit.';
            }

            if (($missingPieces === null) === ($piecesPlaced === null)) {
                $errors[$at('missingPieces')] = 'send exactly one of "missingPieces" and "piecesPlaced" for an unfinished result.';
            }

            $kind = 'unfinished';
        }

        if (count($errors) > $before || $kind === null) {
            return null;
        }

        assert($participantId === null || is_string($participantId));
        assert($puzzleId === null || is_string($puzzleId));
        assert($seconds === null || is_int($seconds));
        assert($missingPieces === null || is_int($missingPieces));
        assert($piecesPlaced === null || is_int($piecesPlaced));

        return [
            'index' => $index,
            'participantId' => $participantId !== null ? strtolower($participantId) : null,
            'entry' => $entryRef,
            'puzzleId' => $puzzleId !== null ? strtolower($puzzleId) : null,
            'kind' => $kind,
            'seconds' => $kind === 'finished' ? $seconds : null,
            'missingPieces' => $missingPieces,
            'piecesPlaced' => $piecesPlaced,
            'lineUpSent' => $lineUpSent,
            'lineUp' => $lineUp,
        ];
    }
}
