<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use IntlListFormatter;
use SpeedPuzzling\Web\Query\GetCoPuzzlerChips;
use SpeedPuzzling\Web\Query\GetCoPuzzlers;
use SpeedPuzzling\Web\Results\PeopleToChoose;
use SpeedPuzzling\Web\Results\PersonSuggestion;
use SpeedPuzzling\Web\Results\PersonToChoose;
use SpeedPuzzling\Web\Results\StopwatchPersonOnList;
use SpeedPuzzling\Web\Results\TeamToChoose;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whom the window "Who is solving with you?" offers: the teams and people of the add form's picker (GetCoPuzzlers) by the same
 * rules - a pair is its one person, nothing archived, no team with somebody who cannot be named. Who is on the list is left out
 */
readonly final class StopwatchPeopleSuggestions
{
    public function __construct(
        private GetCoPuzzlers $getCoPuzzlers,
        private GetCoPuzzlerChips $getCoPuzzlerChips,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<StopwatchPersonOnList> $onList
     * @param list<string> $chosen what was sent and not taken: it comes back ticked
     */
    public function forPlayer(string $playerId, array $onList, array $chosen): PeopleToChoose
    {
        $suggestions = $this->getCoPuzzlers->forPlayer($playerId);
        $valuesOnList = array_map(static fn (StopwatchPersonOnList $person): string => $person->value, $onList);

        $known = [];

        foreach ($suggestions->people as $person) {
            $known[$person->key] = $this->toChoose($person);
        }

        $teams = [];
        $inTeams = [];
        $archivedPairs = [];
        $names = new IntlListFormatter($this->translator->getLocale());

        foreach ($suggestions->teams as $team) {
            if ($team->size === 2) {
                if ($team->archived) {
                    $archivedPairs[] = $team->memberKeys[0] ?? '';
                }

                continue;
            }

            $people = array_values(array_intersect_key($known, array_flip($team->memberKeys)));

            if ($team->archived || $team->isWhole() === false || $people === [] || count($people) !== count($team->memberKeys)) {
                continue;
            }

            $toAdd = array_values(array_diff(array_map(static fn (PersonToChoose $person): string => $person->value, $people), $valuesOnList));

            if ($toAdd === []) {
                continue;
            }

            $inTeams = [...$inTeams, ...$toAdd];

            $teams[] = new TeamToChoose(
                label: $team->name ?? (string) $names->format(array_map(static fn (PersonToChoose $person): string => $person->label, $people)),
                people: $people,
                toAdd: $toAdd,
                resultsTogether: $team->resultsTogether,
            );
        }

        $people = [];

        foreach ($suggestions->people as $person) {
            if (in_array($person->value, $valuesOnList, true)) {
                continue;
            }

            // Whose pair they archived, they do not want offered - somebody they follow or of a team above all the same
            if (in_array($person->key, $archivedPairs, true) && $person->isFavorite === false && in_array($person->value, $inTeams, true) === false) {
                continue;
            }

            $people[$person->value] = $known[$person->key];
        }

        $picked = [];

        foreach ($this->getCoPuzzlerChips->forGroupPlayers($chosen) as $chip) {
            $value = $chip['guest'] ? $chip['label'] : $chip['value'];
            $picked[] = $value;

            // Found by the search or written: at the top, as the script puts them there
            if (isset($people[$value]) === false && in_array($value, $valuesOnList, true) === false) {
                $people = [$value => new PersonToChoose(
                    value: $value,
                    label: $chip['label'],
                    playerId: $chip['guest'] || $chip['hidden'] ? null : $chip['key'],
                    countryCode: $chip['country'],
                    avatar: null,
                    isGuest: $chip['guest'],
                    isHidden: $chip['hidden'],
                )] + $people;
            }
        }

        return new PeopleToChoose(
            teams: $teams,
            people: array_values($people),
            chosen: array_values(array_unique($picked)),
            room: max(0, PuzzlersGrouping::MOST_CO_PUZZLERS - count($onList)),
        );
    }

    private function toChoose(PersonSuggestion $person): PersonToChoose
    {
        return new PersonToChoose(
            value: $person->value,
            label: $person->label,
            playerId: $person->isHidden ? null : $person->playerId,
            countryCode: $person->country?->name,
            avatar: $person->avatar,
            isGuest: $person->isGuest(),
            isHidden: $person->isHidden,
            resultsTogether: $person->resultsTogether,
        );
    }
}
