<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Results\League\Ranking\RankingSettled;
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownPerson;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWho;

/**
 * Gives all lines of a ranking to its people (docs/features/leagues/ranking.md "Who is who") - pure, and the one place that
 * does it: RankingPeople writes what it says, RankingDryRun shows it before anything is written, so a preview never
 * promises something else.
 *
 * A line keeps its person until its own name, event or account changes, so nothing joined earlier falls apart by itself; a
 * line that waits is asked about again every time. One account is one person in every answer: a contradiction is a
 * question (`maybe`), never two people with one account.
 */
final class RankingSettlement
{
    /**
     * @param array<string, RankingKnownPerson> $people
     * @param array<array-key, RankingKnownLine> $lines every line of the ranking as it is to be
     * @param array<string, true> $sharedNames name keys
     * @param array<string, string> $decisions scope => person id
     */
    public static function of(array $people, array $lines, array $sharedNames, array $decisions): RankingSettled
    {
        $whoIsWho = new RankingWhoIsWho($sharedNames, $decisions);
        $who = [];
        $personIds = [];
        $newPeople = [];
        $accounts = [];
        $maybe = [];
        $open = [];

        foreach ($people as $personId => $person) {
            $whoIsWho->addPerson((string) $personId, $person->playerId);
        }

        foreach ($lines as $line) {
            $whoIsWho->see($line->evidence);
        }

        foreach ($lines as $key => $line) {
            if ($line->personId === null || self::asksAgain($line, $people[$line->personId] ?? null, $whoIsWho)) {
                $open[$key] = $line->evidence;

                continue;
            }

            $personIds[$key] = $line->personId;
            $maybe[$key] = $line->maybePersonId;

            // Their account came later, on a line that is theirs already
            if ($line->evidence->playerId !== null && $whoIsWho->personOfAccount($line->evidence->playerId) === null) {
                $accounts[$line->personId] = $line->evidence->playerId;
            }

            $whoIsWho->belongs($line->personId, $line->evidence);
        }

        foreach (RankingWhoIsWho::inOrder($open) as $key => $known) {
            $answer = $whoIsWho->of($known);
            $line = $lines[$key];

            if ($answer->wait !== null) {
                $who[$key] = $answer;

                continue;
            }

            $personId = $answer->personId;

            if ($personId === null && $line->renamed && self::isStillThem($line, $people, $whoIsWho)) {
                $personId = (string) $line->personId;
                $answer = RankingWho::person($personId, $line->match ?? RankingMatch::First);
            }

            if ($personId === null) {
                $personId = 'new-' . $key;
                $newPeople[$personId] = $key;
            }

            if ($known->playerId !== null && $whoIsWho->personOfAccount($known->playerId) === null) {
                $accounts[$personId] = $known->playerId;
            }

            $who[$key] = $answer;
            $personIds[$key] = $personId;
            $maybe[$key] = $answer->likelyPersonId;
            $whoIsWho->belongs($personId, $known);
        }

        $isNow = [];

        foreach ($maybe as $key => $otherId) {
            if ($otherId !== null && $otherId !== $personIds[$key] && $whoIsWho->hasNoLines($otherId)) {
                // Nothing is left to ask about: whoever the organiser meant by them is this person
                $isNow[$otherId] = $personIds[$key];
            }
        }

        return new RankingSettled(
            $who,
            $personIds,
            $newPeople,
            $accounts,
            array_filter($maybe, static fn (null|string $otherId, int|string $key): bool => $otherId !== null && $otherId !== $personIds[$key] && $whoIsWho->canBeOne($personIds[$key], $otherId), ARRAY_FILTER_USE_BOTH),
            $isNow,
            $whoIsWho->newlyShared(),
        );
    }

    private static function asksAgain(RankingKnownLine $line, null|RankingKnownPerson $person, RankingWhoIsWho $whoIsWho): bool
    {
        if ($person === null) {
            return true;
        }

        $playerId = $line->evidence->playerId;

        if ($playerId !== null) {
            $ofAccount = $whoIsWho->personOfAccount($playerId);

            // Another account than the person's, or somebody else here has it already
            return $ofAccount !== null ? $ofAccount !== $line->personId : $person->playerId !== null;
        }

        // The participant was disconnected from the account that brought the line here
        if ($line->match === RankingMatch::Account && $person->accountByOrganiser === false) {
            return true;
        }

        // A corrected list: at that event they are somebody else already
        if ($line->moved && $line->personId !== null && $whoIsWho->isSomebodyElse($line->personId, $line->evidence)) {
            return true;
        }

        return $line->renamed && $line->match !== RankingMatch::Account && $line->match !== RankingMatch::Organiser;
    }

    /**
     * A typo put right is the same person, with everything the organiser said about them.
     *
     * @param array<string, RankingKnownPerson> $people
     */
    private static function isStillThem(RankingKnownLine $line, array $people, RankingWhoIsWho $whoIsWho): bool
    {
        $person = $line->personId !== null ? $people[$line->personId] ?? null : null;

        return $person !== null
            && ($person->playerId === null || $line->evidence->playerId === null || $person->playerId === $line->evidence->playerId)
            && $whoIsWho->hasNoLines((string) $line->personId)
            && RankingNames::alike($person->nameKey, $line->evidence->nameKey);
    }
}
