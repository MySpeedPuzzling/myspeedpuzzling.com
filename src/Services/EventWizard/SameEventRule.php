<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use SpeedPuzzling\Web\Results\SameEventCandidate;
use SpeedPuzzling\Web\Value\EventWizard\TypedEvent;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * Whether an event near the typed day may be the one being added (docs/features/competitions-management/creation-wizard.md
 * "The same event twice"). Narrow on purpose: a hint that is mostly wrong teaches everybody to skip it. Sharing a word or the
 * country alone never counts - on a busy weekend that is every event of a big country.
 *
 * - at least half of the typed name's own words stand in the other name (or its series') as whole words;
 * - both say where they are and the places share no word: half is not enough, two own words must fit;
 * - no own word in the name at all ("Puzzle Championship"): the same day and a word of the place in common;
 * - what the person may edit: only the same day and the same full name - "… Pairs" and "… Teams" on one day are two events;
 * - a series without a date: every own word.
 */
readonly final class SameEventRule
{
    public const int LIMIT = 3;

    /**
     * Words that say nothing about WHICH event it is, folded (SearchText). They are in the names of events that have
     * nothing to do with each other: what every event here is, who plays in it, when it is, the country (it is the same one
     * anyway) and what kind of house it is held in. The same list for the words of a place. Numbers and years never count
     * either. Not a list to polish: a word belongs here when two different events of one weekend are taken for one because of it.
     */
    private const string COMMON_WORDS = '
        puzzle puzzles puzzled puzzler puzzlers puzzling puzzlen puzzli jigsaw jigsaws speed speedpuzzle speedpuzzles speedpuzzling
        speedpuzzler rompecabezas skladani
        championship championships competition competitions contest tournament cup challenge event events night nights open final
        mistrovstvi soutez turnaj pohar akce meisterschaft meisterschaften wettbewerb turnier veranstaltung pokal
        campeonato campeonatos concurso torneo copa evento championnat championnats concours tournoi coupe evenement
        national nationals international state regional annual official
        online virtual solo individual pair pairs duo doubles team teams group
        jednotlivci dvojice tymy einzel paare parejas equipos paires equipes individuel
        january february march april may june july august september october november december
        jan feb mar apr jun jul aug sep sept oct nov dec
        leden unor brezen duben kveten cerven cervenec srpen zari rijen listopad prosinec
        januar februar marz mai juni juli oktober dezember
        enero febrero marzo abril mayo junio julio agosto septiembre octubre noviembre diciembre
        janvier fevrier mars avril juin juillet aout septembre octobre novembre decembre
        the and for with from der die das und mit del los las les des para pour com
        usa united states america american canada canadian australia australian czech cesko ceske ceska republic
        germany german deutschland deutsche france french espana spanish japan japanese
        brewing brewery beer company cafe club library center centre hall street road avenue
        パズル スピードパズル ジグソーパズル 選手権 大会 オンライン 日本
    ';

    /**
     * The series first (every own word fits), then the events with the most words in common; those alike stay in the order given
     *
     * @param list<SameEventCandidate> $candidates
     * @return list<SameEventCandidate>
     */
    public static function matching(TypedEvent $typed, array $candidates): array
    {
        $ownWords = self::ownWords($typed->name);
        $matches = array_filter($candidates, static fn (SameEventCandidate $candidate): bool => self::mayBeTheSame($typed, $candidate));
        usort($matches, static fn (SameEventCandidate $a, SameEventCandidate $b): int => [$b->isSeries, self::fitting($ownWords, $b)] <=> [$a->isSeries, self::fitting($ownWords, $a)]);

        return array_slice($matches, 0, self::LIMIT);
    }

    public static function mayBeTheSame(TypedEvent $typed, SameEventCandidate $candidate): bool
    {
        $ownWords = self::ownWords($typed->name);
        $fitting = self::fitting($ownWords, $candidate);

        if ($candidate->isSeries) {
            return $ownWords !== [] && $fitting === count($ownWords);
        }

        $sameDay = $candidate->dateFrom?->format('Y-m-d') === $typed->day->format('Y-m-d');

        if ($candidate->isOwn) {
            return $sameDay && self::words($typed->name) !== [] && self::words($typed->name) === self::words($candidate->name);
        }

        $typedPlace = $typed->isOnline ? [] : self::ownWords($typed->location ?? '');
        $itsPlace = $candidate->isOnline ? [] : self::ownWords($candidate->location ?? '');
        $placeInCommon = array_intersect($typedPlace, $itsPlace) !== [];

        if ($ownWords === []) {
            return $sameDay && $placeInCommon;
        }

        if ($fitting === 0 || $fitting * 2 < count($ownWords)) {
            return false;
        }

        return $placeInCommon || $typedPlace === [] || $itsPlace === [] || $fitting >= 2;
    }

    /**
     * How many of these words stand in its name or its series'
     *
     * @param list<string> $ownWords
     */
    private static function fitting(array $ownWords, SameEventCandidate $candidate): int
    {
        return count(array_intersect($ownWords, self::words(implode(' ', [
            $candidate->name,
            $candidate->shortcut ?? '',
            $candidate->seriesName ?? '',
            $candidate->seriesShortcut ?? '',
        ]))));
    }

    /**
     * @return list<string>
     */
    private static function ownWords(string $text): array
    {
        return array_values(array_filter(
            array_diff(self::words($text), self::commonWords()),
            // Two letters are an ending or a state ("GA"); in Japanese they are a word
            static fn (string $word): bool => mb_strlen($word) >= 3 || preg_match('/^\p{Latin}+$/u', $word) !== 1,
        ));
    }

    /**
     * Every word once, folded, in alphabetical order - without numbers
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $words = array_unique(preg_split('/[^\p{L}\p{M}]+/u', SearchText::fold($text), flags: PREG_SPLIT_NO_EMPTY) ?: []);
        sort($words);

        return $words;
    }

    /**
     * @return list<string>
     */
    private static function commonWords(): array
    {
        static $words = null;

        return $words ??= array_map(SearchText::fold(...), preg_split('/\s+/', self::COMMON_WORDS, flags: PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
