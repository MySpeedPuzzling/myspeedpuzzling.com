<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWho;

/**
 * Whose line of points is it? (docs/features/leagues/ranking.md "Who is who"; Jan, 2026-12-17: names must not melt two
 * people into one.) Pure - the people and what is known about them in, an answer per line out. Strongest evidence first:
 *
 * 1. the same account - always the same person; two accounts are never one. It wins over an answer of the organiser too:
 *    whom they meant then is named as who it may be as well, so it is asked and never melted by itself;
 * 2. what the organiser answered for this very line, the same participant in another round of the event;
 * 3. one name twice in one event, or in two rounds running at the same time, is proof of two people: the name is
 *    "shared" from then on, and nobody gets a line by it alone;
 * 4. another country or another e-mail in the organiser's lists = not joined;
 * 5. the same e-mail or ticket with the same name = joined;
 * 6. only the name, nothing against it, not shared, and a full one = joined, marked as such. The same names in another
 *    order ("Vale Robin") are asked about.
 *
 * The rest waits for the organiser. A line with an account never waits: whoever it belongs to is known, at worst as a
 * person of its own - with whom it may be too.
 */
final class RankingWhoIsWho
{
    /** @var array<string, array{player: null|string, names: array<string, true>, scopes: array<string, true>, events: array<string, string>, countries: array<string, true>, emails: array<string, true>, tickets: array<string, true>, slots: list<array{int, int}>, lines: int}> */
    private array $people = [];

    /** @var array<string, string> account => person */
    private array $byPlayer = [];

    /** @var array<string, array<string, true>> name key => the people carrying it */
    private array $byName = [];

    /** @var array<string, array<string, true>> the same names in any order => the people carrying them */
    private array $byAnyOrder = [];

    /** @var array<string, true> */
    private array $newlyShared = [];

    /** @var array<string, array<string, list<RankingEvidence>>> name key => event => the first line of each person in it */
    private array $seen = [];

    /**
     * @param array<string, true> $sharedNames name keys
     * @param array<string, string> $decisions scope => person, the organiser's answers; `nameScope()` = for the name
     */
    public function __construct(
        private array $sharedNames = [],
        private array $decisions = [],
    ) {
    }

    /**
     * The scope of "this name is this person" - the answer about a name, for the next events too.
     */
    public static function nameScope(string $nameKey): string
    {
        return 'n:' . sha1($nameKey);
    }

    /**
     * The order the lines are asked about in - one for the preview and for the real thing, or they would answer
     * differently. Whoever has an account first (a name alone then finds them), then two of one name in one event (they
     * are two people for sure, the others are asked against both), then day by day.
     *
     * @template K of array-key
     *
     * @param array<K, RankingEvidence> $lines
     *
     * @return array<K, RankingEvidence>
     */
    public static function inOrder(array $lines): array
    {
        $scopes = [];

        foreach ($lines as $line) {
            $scopes[$line->nameKey][$line->eventKey][$line->scope] = true;
        }

        $rank = static fn (RankingEvidence $line): int => $line->playerId !== null ? 0 : (count($scopes[$line->nameKey][$line->eventKey]) > 1 ? 1 : 2);
        uasort($lines, static fn (RankingEvidence $a, RankingEvidence $b): int => [$rank($a), $a->day, $a->scope, $a->key] <=> [$rank($b), $b->day, $b->scope, $b->key]);

        return $lines;
    }

    public function addPerson(string $personId, null|string $playerId): void
    {
        $this->people[$personId] ??= ['player' => null, 'names' => [], 'scopes' => [], 'events' => [], 'countries' => [], 'emails' => [], 'tickets' => [], 'slots' => [], 'lines' => 0];

        if ($playerId !== null) {
            $this->people[$personId]['player'] = $playerId;
            $this->byPlayer[$playerId] = $personId;
        }
    }

    public function personOfAccount(string $playerId): null|string
    {
        return $this->byPlayer[$playerId] ?? null;
    }

    /**
     * Every line, decided or not, before the first question: one name twice in one event, or at the same time, is shared.
     */
    public function see(RankingEvidence $line): void
    {
        if ($this->isShared($line->nameKey)) {
            return;
        }

        foreach ($this->seen[$line->nameKey] ?? [] as $eventKey => $others) {
            foreach ($others as $other) {
                if ($other->scope === $line->scope || ($line->playerId !== null && $line->playerId === $other->playerId)) {
                    continue;
                }

                if ($eventKey === $line->eventKey || ($other->from !== null && $other->until !== null && $line->overlaps($other->from, $other->until))) {
                    $this->share($line->nameKey);

                    return;
                }
            }
        }

        $this->seen[$line->nameKey][$line->eventKey][] = $line;
    }

    /**
     * The line is this person's - now known about them.
     */
    public function belongs(string $personId, RankingEvidence $line): void
    {
        $this->addPerson($personId, $line->playerId !== null && ($this->byPlayer[$line->playerId] ?? $personId) === $personId ? $line->playerId : null);
        $person = &$this->people[$personId];
        $person['names'][$line->nameKey] = true;
        $person['scopes'][$line->scope] = true;
        $person['events'][$line->eventKey] = $line->scope;
        $person['lines']++;

        if ($line->country !== null) {
            $person['countries'][$line->country] = true;
        }

        if ($line->email !== null) {
            $person['emails'][$line->email] = true;
        }

        if ($line->ticket !== null) {
            $person['tickets'][$line->ticket] = true;
        }

        if ($line->from !== null && $line->until !== null) {
            $person['slots'][] = [$line->from, $line->until];
        }

        unset($person);
        $this->byName[$line->nameKey][$personId] = true;
        $this->byAnyOrder[RankingNames::anyOrder($line->nameKey)][$personId] = true;

        if (count($this->byName[$line->nameKey]) > 1) {
            $this->share($line->nameKey);
        }
    }

    public function of(RankingEvidence $line): RankingWho
    {
        $decided = $this->decisions[$line->scope] ?? null;
        $decided = $decided !== null && isset($this->people[$decided]) && $this->otherAccount($decided, $line) === false ? $decided : null;
        $ofAccount = $line->playerId !== null ? $this->byPlayer[$line->playerId] ?? null : null;

        if ($ofAccount !== null) {
            return RankingWho::person($ofAccount, RankingMatch::Account, $decided !== $ofAccount ? $decided : null);
        }

        if ($decided !== null) {
            // Two of one event were given to one person, before both were in it: they are two
            return $this->isAtTheEventAsAnother($decided, $line) ? self::unsure($line, RankingWait::SharedName, $decided) : RankingWho::person($decided, RankingMatch::Organiser);
        }

        $sameName = array_map(strval(...), array_keys($this->byName[$line->nameKey] ?? []));
        $byAnswer = $this->decisions[self::nameScope($line->nameKey)] ?? null;

        if ($byAnswer !== null && isset($this->people[$byAnswer]) && !in_array($byAnswer, $sameName, true)) {
            $sameName[] = $byAnswer;
        }

        foreach ($sameName as $personId) {
            if (isset($this->people[$personId]['scopes'][$line->scope]) && $this->otherAccount($personId, $line) === false) {
                return RankingWho::person($personId, RankingMatch::SameEntry);
            }
        }

        $possible = $this->notSomebodyElse($sameName, $line);
        $inAnotherOrder = $possible === [] && $line->hasFullName();

        if ($inAnotherOrder) {
            $possible = $this->notSomebodyElse(array_map(strval(...), array_keys($this->byAnyOrder[RankingNames::anyOrder($line->nameKey)] ?? [])), $line);
        }

        if ($possible === []) {
            return RankingWho::somebodyNew();
        }

        $agreeing = array_values(array_filter($possible, fn (string $personId): bool => $this->agrees($personId, $line) && $this->against($personId, $line) === null));

        if (count($agreeing) === 1) {
            return RankingWho::person($agreeing[0], RankingMatch::Contact);
        }

        $likely = $this->mostLikely($possible, $line);
        $wait = match (true) {
            $inAnotherOrder => RankingWait::OtherOrder,
            $this->isShared($line->nameKey), count($possible) > 1 => RankingWait::SharedName,
            $this->against($likely, $line) !== null => $this->against($likely, $line),
            $line->hasFullName() === false && $byAnswer !== $likely => RankingWait::FirstNameOnly,
            default => null,
        };

        if ($wait === null) {
            return RankingWho::person($likely, $byAnswer === $likely ? RankingMatch::Organiser : RankingMatch::Name);
        }

        return self::unsure($line, $wait, $likely);
    }

    /**
     * Whether nobody has been given a line so far.
     */
    public function hasNoLines(string $personId): bool
    {
        return ($this->people[$personId]['lines'] ?? 0) === 0;
    }

    /**
     * Whether two people of the ranking may turn out to be one: not two accounts, and never both at one event.
     */
    public function canBeOne(string $personId, string $otherId): bool
    {
        $person = $this->people[$personId] ?? null;
        $other = $this->people[$otherId] ?? null;

        if ($person === null || $other === null || $other['lines'] === 0 || ($person['player'] !== null && $other['player'] !== null)) {
            return false;
        }

        foreach (array_intersect_key($person['events'], $other['events']) as $eventKey => $scope) {
            if ($scope !== $other['events'][$eventKey]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the line can never be this person's - another account, or they were somewhere else at that moment.
     */
    public function isSomebodyElse(string $personId, RankingEvidence $line): bool
    {
        if ($this->otherAccount($personId, $line)) {
            return true;
        }

        $person = $this->people[$personId];

        if ($this->isAtTheEventAsAnother($personId, $line)) {
            return true;
        }

        foreach (isset($person['scopes'][$line->scope]) ? [] : $person['slots'] as [$from, $until]) {
            if ($line->overlaps($from, $until)) {
                return true;
            }
        }

        return false;
    }

    public function isShared(string $nameKey): bool
    {
        return isset($this->sharedNames[$nameKey]);
    }

    /**
     * The names found shared by see() and belongs() - to be kept.
     *
     * @return list<string> name keys
     */
    public function newlyShared(): array
    {
        return array_map(strval(...), array_keys($this->newlyShared));
    }

    private function share(string $nameKey): void
    {
        if ($this->isShared($nameKey) === false) {
            $this->sharedNames[$nameKey] = true;
            $this->newlyShared[$nameKey] = true;
        }
    }

    private static function unsure(RankingEvidence $line, RankingWait $wait, string $likely): RankingWho
    {
        return $line->playerId !== null ? RankingWho::somebodyNew($likely) : RankingWho::waits($wait, $likely);
    }

    /**
     * @param array<array-key, string> $personIds
     *
     * @return list<string>
     */
    private function notSomebodyElse(array $personIds, RankingEvidence $line): array
    {
        return array_values(array_filter($personIds, fn (string $personId): bool => $this->isSomebodyElse($personId, $line) === false));
    }

    private function isAtTheEventAsAnother(string $personId, RankingEvidence $line): bool
    {
        return ($this->people[$personId]['events'][$line->eventKey] ?? $line->scope) !== $line->scope;
    }

    private function otherAccount(string $personId, RankingEvidence $line): bool
    {
        $player = $this->people[$personId]['player'];

        return $player !== null && $line->playerId !== null && $player !== $line->playerId;
    }

    private function agrees(string $personId, RankingEvidence $line): bool
    {
        $person = $this->people[$personId];

        return ($line->email !== null && isset($person['emails'][$line->email])) || ($line->ticket !== null && isset($person['tickets'][$line->ticket]));
    }

    private function against(string $personId, RankingEvidence $line): null|RankingWait
    {
        $person = $this->people[$personId];

        return match (true) {
            $line->country !== null && $person['countries'] !== [] && !isset($person['countries'][$line->country]) => RankingWait::OtherCountry,
            $line->email !== null && $person['emails'] !== [] && !isset($person['emails'][$line->email]) => RankingWait::OtherContact,
            default => null,
        };
    }

    /**
     * @param non-empty-list<string> $personIds
     */
    private function mostLikely(array $personIds, RankingEvidence $line): string
    {
        $score = fn (string $personId): array => [
            $this->against($personId, $line) === null ? 1 : 0,
            $this->agrees($personId, $line) ? 1 : 0,
            $line->country !== null && isset($this->people[$personId]['countries'][$line->country]) ? 1 : 0,
            $this->people[$personId]['lines'],
        ];
        usort($personIds, static fn (string $a, string $b): int => $score($b) <=> $score($a) ?: strcmp($a, $b));

        return $personIds[0];
    }
}
