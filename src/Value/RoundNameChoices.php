<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\ParticipantImport\Plan\PlanBuilder;

/**
 * A round name of the file that is no round of the event ("Solo 1" while the round is called "Solo"): the organiser
 * says on the preview which round it means, or "nobody into a round for it" (participant-import-preview.md "As built:
 * round names the event does not have"). In the URL / confirm form as `roundNames[<keyOf()>]=<round id|none>`;
 * a round of another event is dropped, so the name has no choice and nothing can be imported.
 */
final class RoundNameChoices
{
    /** "Don't enter anyone into a round for this" */
    public const string NONE = 'none';

    private const string KEY_PATTERN = '/^r[0-9a-f]{12}$/';

    /**
     * A round name as the `roundNames` parameter names it - case and repeated spaces do not matter (PlanBuilder::roundKey()).
     */
    public static function keyOf(string $name): string
    {
        return 'r' . substr(hash('sha256', PlanBuilder::roundKey($name)), 0, 12);
    }

    public static function isKey(string $value): bool
    {
        return preg_match(self::KEY_PATTERN, $value) === 1;
    }

    /**
     * The organiser's choices from the query / confirm form, each a round of this event or NONE - anything else dropped.
     *
     * @param list<ParticipantImportRound> $rounds
     * @return array<string, string> keyOf() => round id | NONE
     */
    public static function fromInput(mixed $input, array $rounds): array
    {
        if (!is_array($input)) {
            return [];
        }

        $roundIds = array_map(static fn (ParticipantImportRound $round): string => $round->id, $rounds);
        $choices = [];

        foreach ($input as $key => $choice) {
            if (!is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || !is_string($choice)) {
                continue;
            }

            if ($choice === self::NONE || in_array($choice, $roundIds, true)) {
                $choices[$key] = $choice;
            }
        }

        ksort($choices);

        return $choices;
    }

    /**
     * The round a name means when it is beyond doubt, else null (the organiser chooses): it differs from exactly one of
     * the event's rounds only by a trailing number on one side ("Solo 1" → "Solo", "Pairs" → "Pairs 1"; case and spaces
     * never matter). Never a guess:
     * - two rounds of that name ("Solo" while the event has "Solo 1" and "Solo 2"), counted over all the event's rounds,
     * - a number on both sides ("Heat 2" for "Heat 1"),
     * - the one round of that name when the file names it exactly too ($namedRoundIds: "Solo 2" while the file has
     *   rows for the round "Solo 1" - those are another round's people),
     * - by the kind of round alone ("Individual qualifier" is not the event's only solo round - the organiser says).
     *
     * @param list<ParticipantImportRound> $rounds
     * @param list<string> $namedRoundIds rounds the file names exactly
     */
    public static function guess(string $name, array $rounds, array $namedRoundIds = []): null|string
    {
        $key = PlanBuilder::roundKey($name);
        $base = self::withoutTrailingNumber($key);

        if ($base === '') {
            return null;
        }

        $sameBase = array_values(array_filter(
            $rounds,
            static fn (ParticipantImportRound $round): bool => self::withoutTrailingNumber(PlanBuilder::roundKey($round->name)) === $base,
        ));

        if (count($sameBase) !== 1) {
            return null;
        }

        $round = $sameBase[0];
        $roundKey = PlanBuilder::roundKey($round->name);
        $bothNumbered = $base !== $key && self::withoutTrailingNumber($roundKey) !== $roundKey;

        return $bothNumbered || in_array($round->id, $namedRoundIds, true) ? null : $round->id;
    }

    private static function withoutTrailingNumber(string $key): string
    {
        $stripped = trim((string) preg_replace('/[\s\-_#.]*\d+$/u', '', $key));

        return $stripped !== '' ? $stripped : $key;
    }
}
