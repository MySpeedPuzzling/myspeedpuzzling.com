<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Exceptions\InternalApiRoundTeamsNotAdded;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\InternalApi\InternalApiSheetChanges;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\PlanBuilder;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Services\ParticipantImport\SiteSnapshotReader;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\SheetChange;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Creates pairs/teams in a pair or team round and puts people into them -
 * `{"teams": [{"name": "Puzzle Pals", "members": [{"name": "Robin Example", "country": "us"}]}]}` - through the
 * participants sheet's one write message (InternalApiSheetChanges, ONE group, credited to the reviewer player): a
 * `newParticipant` per new person, a `newTeam` per new pair/team, then a `place` per member not in it yet (`out` / `in`
 * → `team:<id>`). Made for backfilling past events: the official results then go on the team by
 * `PUT /internal-api/rounds/{id}/results` with `"entry": "team:<teamId>"`.
 *
 * - `members: []` (or left out) = a pair/team with no named people - a named pair/team the sheet keeps as made in advance.
 * - Idempotent for a script: a name is matched to the round's pair/team of that name as the import matches it
 *   (PlanBuilder::teamKey() - case and repeated whitespace do not matter); a match is not created again, only its missing
 *   members are added. Two pairs/teams of the round with the name = 409 `ambiguous_team_name`. The same name twice in
 *   the body is one pair/team.
 * - A member is matched to the event's participants who are not removed by ParticipantNameKey, exactly like
 *   `POST …/competitions/{id}/participants` (no match = a new participant, several = 409 `ambiguous_name`); only their
 *   place in THIS round changes. Somebody already in another pair/team of the round = 422 `in_another_team` - never moved
 *   silently; somebody in the round without a pair/team is put into it.
 * - A pair holds at most 2 people (its members now + the new ones) = 422 `pair_too_big`; a solo round = 422
 *   `not_a_team_round`. A team round's team size is the organiser's hint, never a limit (like the sheet).
 *
 * Answers 201 `{"roundId", "teams": [{"teamId", "name", "created", "members": [{"participantId", "name", "created"}]}]}`
 * in the body's order (`members` = the people the body named, as stored).
 */
final class AddRoundTeamsController extends AbstractController
{
    public const int MAX_TEAMS = 500;
    public const int MAX_MEMBERS = 20;

    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly SiteSnapshotReader $siteSnapshotReader,
        private readonly GetParticipantsSheetVersion $getVersion,
        private readonly InternalApiSheetChanges $sheetChanges,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(
        path: '/internal-api/rounds/{roundId}/teams',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $roundId, Request $request): JsonResponse
    {
        $round = $this->roundRepository->get($roundId);
        $roundId = $round->id->toString();
        $competitionId = $round->competition->id->toString();

        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, ['teams']);
        $teams = $this->teams($body['teams'] ?? null, $input);
        $input->throwIfInvalid();

        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to add the teams as.');
        }

        if ($round->category === RoundCategory::Solo) {
            throw InternalApiRoundTeamsNotAdded::notATeamRound($round->name);
        }

        $site = $this->site($competitionId);
        $plan = $this->plan($site, $roundId, $round->category, $teams);

        if ($plan['changes'] !== []) {
            $this->sheetChanges->apply($competitionId, $this->reviewerPlayerId, $plan['changes']);
        }

        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, [
            'roundId' => $roundId,
            'teams' => count($teams),
            'changes' => count($plan['changes']),
        ]);

        // Read again: the names as stored
        $after = $plan['changes'] !== [] ? $this->site($competitionId) : $site;
        $personNames = array_column($after->participants, 'name', 'id');
        $answer = [];

        foreach ($plan['teams'] as $team) {
            $answer[] = [
                'teamId' => $team['teamId'],
                'name' => $after->teams[$team['teamId']]['name'] ?? $team['name'],
                'created' => $team['created'],
                'members' => array_map(static fn (array $member): array => [
                    'participantId' => $member['participantId'],
                    'name' => $personNames[$member['participantId']] ?? $member['name'],
                    'created' => $member['created'],
                ], $team['members']),
            ];
        }

        return new JsonResponse(['roundId' => $roundId, 'teams' => $answer], Response::HTTP_CREATED);
    }

    private function site(string $competitionId): SiteSnapshot
    {
        return $this->siteSnapshotReader->read($competitionId, [], $this->getVersion->ofCompetition($competitionId));
    }

    /**
     * The changes that make the event hold the body's pairs/teams - or the refusal, before anything is written.
     *
     * @param array<string, array{name: string, members: array<string, array{name: string, country: null|string}>}> $teams
     * @return array{changes: list<SheetChange>, teams: list<array{teamId: string, name: string, created: bool, members: list<array{participantId: string, name: string, created: bool}>}>}
     */
    private function plan(SiteSnapshot $site, string $roundId, RoundCategory $category, array $teams): array
    {
        // The event's participants who are not removed, by name key - and where each of them is in this round
        /** @var array<string, list<string>> $peopleByKey */
        $peopleByKey = [];
        /** @var array<string, string> $active participant id => name */
        $active = [];

        foreach ($site->participants as $participant) {
            if ($participant['deletedAt'] === null) {
                $peopleByKey[ParticipantNameKey::of($participant['name'])][] = $participant['id'];
                $active[$participant['id']] = $participant['name'];
            }
        }

        /** @var array<string, null|string> $placeInRound participant id => their pair/team in this round (null = in it without one) */
        $placeInRound = [];
        /** @var array<string, array<string, true>> $membersOf team id => participant ids */
        $membersOf = [];

        foreach ($site->entries as $entry) {
            if ($entry['roundId'] !== $roundId || isset($active[$entry['participantId']]) === false) {
                continue;
            }

            $placeInRound[$entry['participantId']] = $entry['teamId'];

            if ($entry['teamId'] !== null) {
                $membersOf[$entry['teamId']][$entry['participantId']] = true;
            }
        }

        /** @var array<string, list<string>> $teamsByKey */
        $teamsByKey = [];

        foreach ($site->teams as $team) {
            if ($team['roundId'] === $roundId && $team['name'] !== null) {
                $teamsByKey[PlanBuilder::teamKey($team['name'])][] = $team['id'];
            }
        }

        $newPeople = [];
        $newTeams = [];
        $places = [];
        $resolvedTeams = [];
        $ambiguousNames = [];
        $ambiguousTeams = [];
        $inAnotherTeam = [];
        $tooBig = [];
        /** @var array<string, string> $newParticipantIds name key => id of a person this body creates */
        $newParticipantIds = [];
        /** @var array<string, string> $askedTeamOf participant id => the team id this body puts them into */
        $askedTeamOf = [];
        /** @var array<string, string> $labels team id => its name */
        $labels = [];

        foreach ($teams as $teamKey => $team) {
            $existing = $teamsByKey[$teamKey] ?? [];

            if (count($existing) > 1) {
                $ambiguousTeams[] = $team['name'];

                continue;
            }

            $created = $existing === [];
            $teamId = $existing[0] ?? Uuid::uuid7()->toString();

            if ($created) {
                $newTeams[] = SheetChange::newTeam($teamId, $roundId, $team['name']);
            }

            $teamLabel = $created ? $team['name'] : ($site->teams[$teamId]['name'] ?? $team['name']);
            $labels[$teamId] = $teamLabel;
            $members = $membersOf[$teamId] ?? [];
            $resolvedMembers = [];

            foreach ($team['members'] as $personKey => $person) {
                $matches = $peopleByKey[$personKey] ?? [];

                if (count($matches) > 1) {
                    $ambiguousNames[] = $person['name'];

                    continue;
                }

                $personCreated = $matches === [];

                if ($personCreated) {
                    $participantId = $newParticipantIds[$personKey] ?? null;

                    if ($participantId === null) {
                        $participantId = Uuid::uuid7()->toString();
                        $newParticipantIds[$personKey] = $participantId;
                        $newPeople[] = SheetChange::newParticipant($participantId, $person['name'], $person['country'], null);
                    }
                } else {
                    $participantId = $matches[0];
                }

                $resolvedMembers[] = ['participantId' => $participantId, 'name' => $person['name'], 'created' => $personCreated];

                // Named twice in the body for two different pairs/teams
                if (isset($askedTeamOf[$participantId]) && $askedTeamOf[$participantId] !== $teamId) {
                    $inAnotherTeam[] = sprintf('%s is named for "%s" and for "%s"', $person['name'], $labels[$askedTeamOf[$participantId]] ?? '?', $teamLabel);

                    continue;
                }

                $askedTeamOf[$participantId] = $teamId;
                $hasPlace = array_key_exists($participantId, $placeInRound);
                $currentTeam = $placeInRound[$participantId] ?? null;

                if ($hasPlace && $currentTeam === $teamId) {
                    continue;
                }

                if ($currentTeam !== null) {
                    $inAnotherTeam[] = sprintf('%s is in "%s", not in "%s"', $active[$participantId] ?? $person['name'], $site->teams[$currentTeam]['name'] ?? $currentTeam, $teamLabel);

                    continue;
                }

                $places[] = SheetChange::place($participantId, $roundId, $hasPlace ? SheetChange::IN : SheetChange::OUT, SheetChange::teamPlace($teamId));
                $members[$participantId] = true;
            }

            if ($category === RoundCategory::Duo && count($members) > 2) {
                $bodyNames = array_column($resolvedMembers, 'name', 'participantId');
                $names = array_map(static fn (string $id): string => $active[$id] ?? $bodyNames[$id] ?? $id, array_keys($members));
                $tooBig[] = sprintf('"%s" would hold %s', $teamLabel, implode(', ', $names));
            }

            $resolvedTeams[] = ['teamId' => $teamId, 'name' => $teamLabel, 'created' => $created, 'members' => $resolvedMembers];
        }

        if ($ambiguousNames !== []) {
            throw InternalApiRoundTeamsNotAdded::ambiguousNames(array_values(array_unique($ambiguousNames)));
        }

        if ($ambiguousTeams !== []) {
            throw InternalApiRoundTeamsNotAdded::ambiguousTeamNames($ambiguousTeams);
        }

        if ($inAnotherTeam !== []) {
            throw InternalApiRoundTeamsNotAdded::inAnotherTeam($inAnotherTeam);
        }

        if ($tooBig !== []) {
            throw InternalApiRoundTeamsNotAdded::pairTooBig($tooBig);
        }

        // New rows first - a place names them
        return ['changes' => [...$newPeople, ...$newTeams, ...$places], 'teams' => $resolvedTeams];
    }

    /**
     * The `teams` list, read field by field (errors collected in `$input`) - keyed by team name key, the same name twice
     * is one pair/team (its first spelling, the members of both); members keyed by ParticipantNameKey.
     *
     * @return array<string, array{name: string, members: array<string, array{name: string, country: null|string}>}>
     */
    private function teams(mixed $teams, InternalApiInput $input): array
    {
        if (is_array($teams) === false || array_is_list($teams) === false || $teams === []) {
            $input->addError('teams', 'is required - a non-empty list of {"name": "...", "members": [{"name": "...", "country": "cz" | null}]}.');

            return [];
        }

        if (count($teams) > self::MAX_TEAMS) {
            $input->addError('teams', sprintf('can hold at most %d pairs/teams per request.', self::MAX_TEAMS));

            return [];
        }

        $result = [];

        foreach ($teams as $index => $team) {
            $field = sprintf('teams[%d]', $index);

            if (is_array($team) === false || array_is_list($team) && $team !== []) {
                $input->addError($field, 'must be an object {"name": "...", "members": [...]}.');

                continue;
            }

            /** @var array<string, mixed> $team */
            $teamInput = new InternalApiInput($team, ['name', 'members']);
            $name = CompetitionTeam::cleanName($teamInput->string('name', required: true));

            if ($name !== null && mb_strlen($name) > CompetitionTeam::NAME_MAX_LENGTH) {
                $teamInput->addError('name', sprintf('can be at most %d characters long.', CompetitionTeam::NAME_MAX_LENGTH));
            }

            $members = $this->members($team['members'] ?? [], $teamInput);

            try {
                $teamInput->throwIfInvalid();
            } catch (InternalApiInvalidInput $invalid) {
                foreach ($invalid->errors as $teamField => $error) {
                    $input->addError($field . '.' . $teamField, $error);
                }

                continue;
            }

            assert($name !== null);
            $key = PlanBuilder::teamKey($name);
            $result[$key] ??= ['name' => $name, 'members' => []];
            $result[$key]['members'] += $members;
        }

        return $result;
    }

    /**
     * @return array<string, array{name: string, country: null|string}>
     */
    private function members(mixed $members, InternalApiInput $input): array
    {
        if (is_array($members) === false || array_is_list($members) === false) {
            $input->addError('members', 'must be a list of {"name": "...", "country": "cz" | null} ([] = a pair/team without named people).');

            return [];
        }

        if (count($members) > self::MAX_MEMBERS) {
            $input->addError('members', sprintf('can hold at most %d people.', self::MAX_MEMBERS));

            return [];
        }

        $people = [];

        foreach ($members as $index => $member) {
            $field = sprintf('members[%d]', $index);

            if (is_array($member) === false || array_is_list($member) && $member !== []) {
                $input->addError($field, 'must be an object {"name": "...", "country": "cz" | null}.');

                continue;
            }

            /** @var array<string, mixed> $member */
            $person = new InternalApiInput($member, ['name', 'country']);
            $name = $person->string('name', required: true);
            $country = $person->string('country');

            try {
                $person->throwIfInvalid();
            } catch (InternalApiInvalidInput $invalid) {
                foreach ($invalid->errors as $personField => $error) {
                    $input->addError($field . '.' . $personField, $error);
                }

                continue;
            }

            assert($name !== null);
            $people[ParticipantNameKey::of($name)] ??= ['name' => $name, 'country' => $country !== null ? strtolower($country) : null];
        }

        return $people;
    }
}
