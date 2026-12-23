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
     * The round a name means when it is beyond doubt, else null (the organiser chooses):
     * - it differs from exactly one round's name only by a trailing number ("Solo 1" → "Solo", "Pairs" → "Pairs 1"),
     * - else it names one kind of round (solo, pair, team) and the event has exactly one round of that kind.
     *
     * @param list<ParticipantImportRound> $rounds
     */
    public static function guess(string $name, array $rounds): null|string
    {
        $base = self::withoutTrailingNumber(PlanBuilder::roundKey($name));

        if ($base === '') {
            return null;
        }

        $sameBase = array_values(array_filter(
            $rounds,
            static fn (ParticipantImportRound $round): bool => self::withoutTrailingNumber(PlanBuilder::roundKey($round->name)) === $base,
        ));

        if (count($sameBase) === 1) {
            return $sameBase[0]->id;
        }

        // Two rounds of that name ("Solo 1" while the event has "Solo" and "Solo 2") - never guessed
        if ($sameBase !== []) {
            return null;
        }

        $categories = [];
        if (self::names($base, 'teams?|groups?')) {
            $categories[] = RoundCategory::Team;
        }
        if (self::names($base, 'pairs?|duos?|doubles?|couples?')) {
            $categories[] = RoundCategory::Duo;
        }
        if (self::names($base, 'solos?|individuals?|singles?')) {
            $categories[] = RoundCategory::Solo;
        }

        if (count($categories) !== 1) {
            return null;
        }

        $sameCategory = array_values(array_filter($rounds, static fn (ParticipantImportRound $round): bool => $round->category === $categories[0]));

        return count($sameCategory) === 1 ? $sameCategory[0]->id : null;
    }

    private static function withoutTrailingNumber(string $key): string
    {
        $stripped = trim((string) preg_replace('/[\s\-_#.]*\d+$/u', '', $key));

        return $stripped !== '' ? $stripped : $key;
    }

    private static function names(string $key, string $words): bool
    {
        return preg_match('/(^|[^\p{L}])(' . $words . ')($|[^\p{L}])/u', $key) === 1;
    }
}
