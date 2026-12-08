<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

use SpeedPuzzling\Web\Value\ParticipantNameOrder;

/**
 * The examples on the organiser's "Names in public results" page: a few of the event's own names as public pages would
 * show them in either order - the ones told apart by more letters first, so the organiser sees that rule at work. An
 * event without participants yet gets made-up names.
 */
final class ParticipantNamesPreview
{
    public const int EXAMPLES = 6;

    private const array SAMPLE_NAMES = ['Jessica Smith', 'Jessica Scott', 'Mary Ann Brown', 'Alex'];

    /**
     * @param list<string> $names every participant's name of the event
     * @return array{sample: bool, rows: list<array{name: string, firstLast: string, lastFirst: string}>}
     */
    public static function of(array $names): array
    {
        $sample = $names === [];
        $names = $sample ? self::SAMPLE_NAMES : array_values(array_unique($names));
        $firstLast = new ShortenedNames($names, ParticipantNameOrder::FirstLast);
        $lastFirst = new ShortenedNames($names, ParticipantNameOrder::LastFirst);
        $single = new ShortenedNames([], ParticipantNameOrder::FirstLast);

        // Names told apart by more than one letter first, then the rest in list order
        $toldApart = array_filter($names, static fn (string $name): bool => $firstLast->shorten($name) !== $single->shorten($name));
        $picked = array_slice(array_values(array_unique([...$toldApart, ...$names])), 0, self::EXAMPLES);

        return [
            'sample' => $sample,
            'rows' => array_map(static fn (string $name): array => [
                'name' => $name,
                'firstLast' => $firstLast->shorten($name),
                'lastFirst' => $lastFirst->shorten($name),
            ], $picked),
        ];
    }
}
