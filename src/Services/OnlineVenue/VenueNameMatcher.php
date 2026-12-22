<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Query\GetVenueNameCandidates;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueNameMatches;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;

/**
 * Which participants of an event a name typed at the online venue may be (docs/features/online-competitions/venue.md
 * §3). The comparison is ParticipantNameKey's (case, spaces, accents, apostrophes and dashes do not matter):
 * - **exact**: the same key - also with the first and the last name swapped ("Novak Anna" for "Anna Novak");
 * - **similar**: another key that is close - every word of one is a word of the other ("Anna" and "Anna Novak"), or at
 *   most a typo or two apart (Levenshtein 1 up to 7 characters, 2 from 8 on).
 * The rules on top (one free exact match = in, anything else that matches = a host) are CheckInToVenue's; this class
 * only finds. Reads the event's people once (GetVenueNameCandidates) - hundreds of names cost milliseconds.
 *
 * @phpstan-import-type VenuePerson from GetVenueNameCandidates
 */
readonly final class VenueNameMatcher
{
    public function __construct(
        private GetVenueNameCandidates $getVenueNameCandidates,
    ) {
    }

    public function match(string $competitionId, string $typedName): VenueNameMatches
    {
        return self::matchAmong($this->getVenueNameCandidates->ofCompetition($competitionId), $typedName);
    }

    /**
     * @param list<VenuePerson> $people
     */
    public static function matchAmong(array $people, string $typedName): VenueNameMatches
    {
        $keys = self::keysOf($typedName);

        if ($keys === []) {
            return new VenueNameMatches([], []);
        }

        $exact = [];
        $similar = [];

        foreach ($people as $person) {
            $key = ParticipantNameKey::of($person['name']);

            if ($key === '') {
                continue;
            }

            $candidate = VenueNameCandidate::of($person);

            if (in_array($key, $keys, true)) {
                $exact[] = $candidate;

                continue;
            }

            foreach ($keys as $typedKey) {
                if (self::areSimilar($typedKey, $key)) {
                    $similar[] = $candidate;

                    break;
                }
            }
        }

        return new VenueNameMatches($exact, $similar);
    }

    /**
     * The key of the name as typed, and with its first and last word swapped (both ways for three words and more)
     *
     * @return list<string>
     */
    public static function keysOf(string $typedName): array
    {
        $key = ParticipantNameKey::of($typedName);

        if ($key === '') {
            return [];
        }

        $words = explode(' ', $key);
        $keys = [$key];

        if (count($words) >= 2) {
            $last = array_pop($words);
            $keys[] = implode(' ', [$last, ...$words]);
            $first = (string) array_shift($words);
            $keys[] = implode(' ', [...$words, $last, $first]);
        }

        return array_values(array_unique(array_filter($keys, static fn (string $one): bool => trim($one) !== '')));
    }

    /**
     * The same name as a check-in compares it - also with the first and the last name swapped
     */
    public static function areSame(string $a, string $b): bool
    {
        return array_intersect(self::keysOf($a), self::keysOf($b)) !== [];
    }

    /**
     * Whether a signed-in player's profile name may take a place of the list in one tap ("Is this you?",
     * VenueAccountMatches) - narrower than a match, because the profile name is the player's own to change (a free account
     * renamed "Novak" must not reach every "… Novak"): the same name (also swapped); every word of one a word of the other
     * only when both have two words or more; a typo only when both have two words or more and the first and the last word
     * each differ by one letter at most (the words between equal). Anything else that matches is a host's decision.
     */
    public static function isOneTapMatch(string $profileName, string $listName): bool
    {
        if (self::areSame($profileName, $listName)) {
            return true;
        }

        $listWords = self::wordsOf(ParticipantNameKey::of($listName));

        if (count($listWords) < 2) {
            return false;
        }

        foreach (self::keysOf($profileName) as $key) {
            $words = self::wordsOf($key);

            if (count($words) < 2) {
                return false;
            }

            if (array_diff($words, $listWords) === [] || array_diff($listWords, $words) === []) {
                return true;
            }

            if (
                count($words) === count($listWords)
                && levenshtein($words[0], $listWords[0]) <= 1
                && levenshtein($words[count($words) - 1], $listWords[count($listWords) - 1]) <= 1
                && array_slice($words, 1, -1) === array_slice($listWords, 1, -1)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a key that say something (two letters or more - an initial is no word of a name)
     *
     * @return list<string>
     */
    private static function wordsOf(string $key): array
    {
        return array_values(array_filter(explode(' ', $key), static fn (string $word): bool => mb_strlen($word) >= 2));
    }

    public static function areSimilar(string $a, string $b): bool
    {
        if ($a === $b) {
            return false;
        }

        $wordsA = array_values(array_filter(explode(' ', $a), static fn (string $word): bool => mb_strlen($word) >= 2));
        $wordsB = array_values(array_filter(explode(' ', $b), static fn (string $word): bool => mb_strlen($word) >= 2));

        if ($wordsA !== [] && $wordsB !== [] && (array_diff($wordsA, $wordsB) === [] || array_diff($wordsB, $wordsA) === [])) {
            return true;
        }

        $length = max(mb_strlen($a), mb_strlen($b));

        // levenshtein() counts bytes: the keys are folded (ASCII for Latin names), other scripts count a little more
        return levenshtein($a, $b) <= ($length >= 8 ? 2 : 1);
    }
}
