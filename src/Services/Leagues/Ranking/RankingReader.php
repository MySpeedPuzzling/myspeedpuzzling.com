<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPublicParticipantNames;
use SpeedPuzzling\Web\Query\GetRankingTable;
use SpeedPuzzling\Web\Results\League\Ranking\RankingHead;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineView;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonView;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPlace;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRow;
use SpeedPuzzling\Web\Results\League\Ranking\RankingView;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\ParticipantNames\ShortenedNames;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * A ranking over time as somebody sees it (docs/features/leagues/ranking.md "Who sees what") - the one way from the stored
 * lines to a page, the JSON and the embed:
 *
 * - everybody is ranked first, then the people hidden from the viewer are left out: the places stay (player-blocklist.md);
 * - the name is the organiser's, shortened when an event of the person shortens names now; `shownName` is the organiser's
 *   own word and stays. Two people of one name: the flag tells them apart, or a number in the order they came;
 * - a private player the viewer may not see is the name alone - no profile, no id, also in the opened lines;
 * - the organiser's pages read the full names and the imported lines not shown yet (`$asOrganiser`).
 *
 * The period is checked here, against today in the ranking's zone: a line drops out at midnight by itself.
 *
 * @phpstan-import-type Person from GetRankingTable
 */
readonly final class RankingReader
{
    public function __construct(
        private GetRankingTable $getRankingTable,
        private GetPublicParticipantNames $getPublicParticipantNames,
        private RankingRuleBook $ruleBook,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $asGuest the shared answer of every guest: nobody hidden, nobody unmasked
     * @param null|RankingRules $rules other rules than the saved ones, for a preview
     */
    public function view(string $leagueId, RankingHead $head, null|string $viewerPlayerId, bool $asGuest = false, bool $asOrganiser = false, null|RankingRules $rules = null): RankingView
    {
        $people = $this->getRankingTable->people($leagueId, $asOrganiser, $asGuest);

        return $this->viewOf($people, $head, $viewerPlayerId, $asGuest, $asOrganiser, $rules);
    }

    /**
     * @param list<Person> $people
     */
    public function viewOf(array $people, RankingHead $head, null|string $viewerPlayerId, bool $asGuest, bool $asOrganiser, null|RankingRules $rules = null): RankingView
    {
        $resolved = $this->ruleBook->resolve($rules ?? $head->rules);
        $table = RankingCalculator::compute($resolved, array_map(static fn (array $person): RankingPersonInput => new RankingPersonInput($person['personId'], $person['lines']), $people), $this->today($head));
        $shown = [...$table->ranked, ...$table->notRanked];
        $byId = array_column($people, null, 'personId');
        $names = $this->names(array_intersect_key($byId, array_flip(array_column($shown, 'personId'))), $asOrganiser);
        $viewerPlayerId = $viewerPlayerId !== null && $asGuest === false ? strtolower($viewerPlayerId) : null;
        $viewer = null;
        $view = function (RankingRow $row) use ($byId, $names, $viewerPlayerId, $asGuest, $asOrganiser, &$viewer): null|RankingPersonView {
            $person = $byId[$row->personId];
            $isViewer = $person['playerId'] !== null && $person['playerId'] === $viewerPlayerId;

            if ($asGuest === false && $asOrganiser === false && $isViewer === false && $this->hiddenPlayers->isHidden($person['playerId'])) {
                return null;
            }

            $result = new RankingPersonView($row->personId, $names[$row->personId], $person['country'], $isViewer || $person['playerIsPrivate'] === false ? $person['playerId'] : null, $isViewer, $row);

            if ($isViewer) {
                $viewer = $result;
            }

            return $result;
        };
        $views = static function (array $rows) use ($view): array {
            $people = [];

            /** @var RankingRow $row */
            foreach ($rows as $row) {
                $person = $view($row);

                if ($person !== null) {
                    $people[] = $person;
                }
            }

            return $people;
        };
        $ranked = $views($table->ranked);
        $notRanked = $views($table->notRanked);

        $lines = array_merge(...array_column($people, 'lines'));
        $anyOf = static fn (bool $imported): bool => array_any($lines, static fn (RankingLineInput $line): bool => $line->imported === $imported);

        return new RankingView($resolved, $ranked, $notRanked, $viewer, $anyOf(true), $anyOf(false));
    }

    /**
     * Everybody in the table with their place, the same for every viewer - what an opened row needs of the whole table, so it
     * is computed once for all of them (LeagueSnapshots::places()).
     *
     * @return array<string, RankingPlace> person id => place
     */
    public function places(string $leagueId, RankingHead $head): array
    {
        $people = $this->getRankingTable->people($leagueId, asOrganiser: false, asGuest: true);
        $view = $this->viewOf($people, $head, null, asGuest: true, asOrganiser: false);
        $byId = array_column($people, null, 'personId');
        $places = [];

        foreach ([...$view->ranked, ...$view->notRanked] as $person) {
            $places[$person->personId] = new RankingPlace($person->name, $person->country, $byId[$person->personId]['playerId'], $byId[$person->personId]['playerIsPrivate'], $person->row);
        }

        return $places;
    }

    /**
     * Somebody of the table as this viewer may see them; null = nobody there, or somebody they must never be shown.
     *
     * @param array<string, RankingPlace> $places
     */
    public function person(array $places, string $personId, null|string $viewerPlayerId): null|RankingPersonView
    {
        $place = $places[$personId] ?? null;
        $isViewer = $place?->playerId !== null && $viewerPlayerId !== null && $place->playerId === strtolower($viewerPlayerId);

        if ($place === null || ($isViewer === false && $viewerPlayerId !== null && $this->hiddenPlayers->isHidden($place->playerId))) {
            return null;
        }

        $mayOpen = $isViewer || $place->playerIsPrivate === false || ($viewerPlayerId !== null && $this->privateProfileAccess->isRevealed($place->playerId));

        return new RankingPersonView($personId, $place->name, $place->country, $mayOpen ? $place->playerId : null, $isViewer, $place->row);
    }

    /**
     * Every line of a person, the newest first, with what the rules make of it.
     *
     * @return list<RankingLineView>
     */
    public function lines(string $leagueId, RankingHead $head, string $personId, bool $asOrganiser = false): array
    {
        $lines = $this->getRankingTable->linesOf($leagueId, $personId, $asOrganiser);
        $verdicts = RankingCalculator::verdicts(
            $this->ruleBook->resolve($head->rules),
            array_column($lines, 'input'),
            $this->today($head),
        );

        return array_map(static fn (RankingLineView $line): RankingLineView => $line->judged($verdicts[$line->id]), $lines);
    }

    public function today(RankingHead $head): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone($head->timezone));
    }

    /**
     * @param array<string, Person> $people person id => person, in the order they came to the ranking
     *
     * @return array<string, string> person id => the name to show
     */
    private function names(array $people, bool $asOrganiser): array
    {
        $shortening = [];

        if ($asOrganiser === false) {
            $events = array_values(array_unique(array_merge(...array_column($people, 'shorteningEvents'))));
            $shortening = $this->getPublicParticipantNames->eventsShorteningNow($events);
        }

        $shorten = [];

        foreach ($shortening as $order) {
            $shorten[$order->value] ??= new ShortenedNames(array_column($people, 'name'), $order);
        }

        $names = [];
        $alike = [];

        foreach ($people as $personId => $person) {
            if ($person['nameHidden']) {
                $names[$personId] = $this->getPublicParticipantNames->hiddenName();

                continue;
            }

            $name = $person['name'];

            foreach ($person['shorteningEvents'] as $eventId) {
                $shortened = isset($shortening[$eventId]) ? $shorten[$shortening[$eventId]->value] ?? null : null;

                if ($shortened !== null) {
                    $name = $shortened->shorten($name);

                    break;
                }
            }

            $names[$personId] = $person['shownName'] ?? $name;
            $alike[SearchText::fold($names[$personId])][] = $personId;
        }

        foreach ($alike as $personIds) {
            $countries = array_map(static fn (string $personId): null|string => $people[$personId]['country'], $personIds);

            // The flags say it
            if (count($personIds) === 1 || (!in_array(null, $countries, true) && count(array_unique($countries)) === count($countries))) {
                continue;
            }

            foreach ($personIds as $index => $personId) {
                if ($index > 0) {
                    $names[$personId] .= sprintf(' (%d)', $index + 1);
                }
            }
        }

        return $names;
    }
}
