<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueEntryLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueEventDivisionMapping;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeeksVersion;

/**
 * What the league endpoints of the internal API answer (docs/features/internal-api.md "Leagues") - a league as its
 * organiser pages hold it: the settings and home, divisions, sides, weeks with their rounds and version, teams with
 * their tickets, stored participant links and entry overrides. Read through the repositories like the organiser pages;
 * the computed tables come from LeagueReader::organiserView() (LeagueOrganiserJson).
 */
readonly final class LeagueApiReader
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $divisionRepository,
        private LeagueGroupRepository $groupRepository,
        private LeagueWeekRepository $weekRepository,
        private LeagueWeekRoundRepository $weekRoundRepository,
        private LeagueEntrantRepository $entrantRepository,
        private LeagueEntrantTicketRepository $ticketRepository,
        private LeagueEntryLinkRepository $entryLinkRepository,
        private EntityManagerInterface $entityManager,
        private LeagueEventDivisionMapping $leagueEventDivisionMapping,
    ) {
    }

    /**
     * @throws \SpeedPuzzling\Web\Exceptions\LeagueNotFound
     */
    public function get(string $leagueId): League
    {
        return $this->leagueRepository->get($leagueId);
    }

    /**
     * The league with its divisions, sides and weeks.
     *
     * @return array<string, mixed>
     */
    public function league(League $league): array
    {
        return [
            'id' => $league->id->toString(),
            'name' => $league->name,
            'slug' => $league->slug,
            'category' => $league->category->value,
            'description' => $league->description,
            'published' => $league->isPublished(),
            'publishedAt' => $league->publishedAt?->format(DATE_ATOM),
            'home' => self::home($league),
            'rules' => self::rules($league->rules()),
            'divisions' => $this->divisions($league),
            'groups' => $this->groups($league),
            ...$this->weeks($league),
        ];
    }

    /**
     * LeagueRules::toArray() with every `params` a JSON object - `{}` for a strategy without params, never `[]`.
     *
     * @return array<string, mixed>
     */
    public static function rules(LeagueRules $rules): array
    {
        // The plain settings of divisions are always told, also when they are the default (stored only when set)
        $data = $rules->toArray() + [LeagueRules::DIVISIONS_FROM => $rules->divisionsFrom->value, LeagueRules::DIVISION_TABLES => $rules->divisionTables->value];
        $object = static fn (array $choice): array => ['key' => $choice['key'], 'params' => (object) $choice['params']];

        foreach (LeagueRuleFamilies::SINGLE as $family) {
            // The overall table (moving-divisions.md Part 3) is told only when the league has one - as it is stored
            if (isset($data[$family])) {
                $data[$family] = $object($data[$family]);
            }
        }

        foreach (LeagueRuleFamilies::LISTS as $family) {
            $data[$family] = array_map($object, $data[$family]);
        }

        // Points per division (moving-divisions.md Part 2) - only when set, each division's params an object
        if (isset($data[LeagueRules::DIVISION_SCORING])) {
            $data[LeagueRules::DIVISION_SCORING] = (object) array_map(static fn (array $params): object => (object) $params, $data[LeagueRules::DIVISION_SCORING]);
        }

        return $data;
    }

    /**
     * @return array{kind: string, id: string, name: string}
     */
    public static function home(League $league): array
    {
        return $league->series !== null
            ? ['kind' => 'series', 'id' => $league->series->id->toString(), 'name' => $league->series->name]
            : ['kind' => 'organization', 'id' => (string) $league->organization?->id->toString(), 'name' => (string) $league->organization?->name];
    }

    /**
     * @return list<array{id: string, name: string, position: int, shortName: null|string}>
     */
    public function divisions(League $league): array
    {
        return array_map(static fn (LeagueDivision $division): array => [
            'id' => $division->id->toString(),
            'name' => $division->name,
            'position' => $division->position,
            'shortName' => $division->shortName,
        ], $this->divisionRepository->ofLeague($league));
    }

    /**
     * Which league division each event division is - LeagueEventDivisionMapping::listed().
     *
     * @return list<array{competitionId: string, competitionName: string, eventDivisionId: string, name: string, shortName: null|string, leagueDivisionId: null|string}>
     */
    public function eventDivisions(League $league): array
    {
        return $this->leagueEventDivisionMapping->listed($league);
    }

    /**
     * @return list<array{id: string, name: string, position: int}>
     */
    public function groups(League $league): array
    {
        return array_map(static fn (LeagueGroup $group): array => [
            'id' => $group->id->toString(),
            'name' => $group->name,
            'position' => $group->position,
        ], $this->groupRepository->ofLeague($league));
    }

    /**
     * @return list<LeagueWeekSetting>
     */
    public function weekSettings(League $league): array
    {
        return LeagueWeeksVersion::settingsOf($this->weekRepository->ofLeague($league), $this->weekRoundRepository->ofLeague($league));
    }

    /**
     * The weeks in SetLeagueWeeks' own shape and their version (`expectedVersion` of the next PUT).
     *
     * @return array{weeksVersion: string, weeks: list<array<string, mixed>>}
     */
    public function weeks(League $league): array
    {
        $settings = $this->weekSettings($league);

        return [
            'weeksVersion' => LeagueWeeksVersion::of($settings),
            'weeks' => array_map(static function (LeagueWeekSetting $week): array {
                $data = $week->toArray();

                return [
                    'id' => $data['id'],
                    'name' => $data['name'],
                    'startsOn' => $data['startsOn'],
                    'counts' => $data['counts'],
                    'rounds' => array_map(static fn (array $round): array => [
                        'roundId' => $round['roundId'],
                        'divisionId' => $round['leagueDivisionId'],
                        'makeUp' => $round['makeUp'],
                        'place' => $round['place'] ?? null,
                        'sideId' => $round['sideId'] ?? null,
                    ], $data['rounds']),
                ];
            }, $settings),
        ];
    }

    /**
     * Every team, removed ones too, with its tickets.
     *
     * @return list<array<string, mixed>>
     */
    public function entrants(League $league): array
    {
        $tickets = [];

        foreach ($this->ticketRepository->ofLeague($league) as $ticket) {
            /** @var LeagueEntrantTicket $ticket */
            $tickets[$ticket->entrant->id->toString()][] = $ticket->externalId;
        }

        return array_map(static fn (LeagueEntrant $entrant): array => [
            'id' => $entrant->id->toString(),
            'name' => $entrant->name,
            'divisionId' => $entrant->division?->id->toString(),
            'groupId' => $entrant->group?->id->toString(),
            'tickets' => $tickets[$entrant->id->toString()] ?? [],
            'source' => $entrant->source->value,
            'removed' => $entrant->isRemoved(),
            'removedAt' => $entrant->removedAt?->format(DATE_ATOM),
        ], $this->entrantRepository->ofLeague($league));
    }

    /**
     * @return array<string, mixed>
     */
    public function entrant(League $league, string $entrantId): array
    {
        $entrantId = strtolower($entrantId);

        foreach ($this->entrants($league) as $entrant) {
            if ($entrant['id'] === $entrantId) {
                return $entrant;
            }
        }

        // Read right after a write of it - a removed-and-deleted team has no row any more
        return ['id' => $entrantId, 'deleted' => true];
    }

    /**
     * The stored participant links - linked and refused ("Not this team"); the derived ones (same ticket, same player)
     * are in the organiser view.
     *
     * @return list<array<string, mixed>>
     */
    public function links(League $league): array
    {
        // One statement with the participants (a name per link would load each - LeagueEntrantLinkRepository::ofLeague()
        // reads the links alone)
        /** @var list<LeagueEntrantLink> $links */
        $links = $this->entityManager->createQueryBuilder()
            ->select('link', 'participant')
            ->from(LeagueEntrantLink::class, 'link')
            ->innerJoin('link.participant', 'participant')
            ->where('link.league = :league')
            ->setParameter('league', $league)
            ->orderBy('link.createdAt')
            ->addOrderBy('link.id')
            ->getQuery()
            ->getResult();

        return array_map(static fn (LeagueEntrantLink $link): array => [
            'id' => $link->id->toString(),
            'participantId' => $link->participant->id->toString(),
            'participantName' => $link->participant->name,
            'competitionId' => $link->participant->competition->id->toString(),
            'entrantId' => $link->entrant->id->toString(),
            'kind' => $link->kind->value,
            'substitute' => $link->substitute,
            'via' => $link->via->value,
            'createdAt' => $link->createdAt->format(DATE_ATOM),
        ], $links);
    }

    /**
     * The overrides of single entries.
     *
     * @return list<array<string, mixed>>
     */
    public function entryLinks(League $league): array
    {
        return array_map(static fn (LeagueEntryLink $link): array => [
            'id' => $link->id->toString(),
            'entry' => $link->entryRef()->toString(),
            'entrantId' => $link->entrant?->id->toString(),
            'notInLeague' => $link->entrant === null,
            'substitute' => $link->substitute,
            'weekId' => $link->week?->id->toString(),
            'createdAt' => $link->createdAt->format(DATE_ATOM),
        ], $this->entryLinkRepository->ofLeague($league));
    }
}
