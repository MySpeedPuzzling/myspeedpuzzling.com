<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Exceptions\InternalApiInvalidInput;
use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterEventPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTeamPlan;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\LeagueRosterChoices;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\LeagueRosterPlanner;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\ParticipantImportRowAction;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league roster import through the internal API (docs/features/internal-api.md "Leagues", docs/features/leagues/
 * roster-import.md) - the organiser pages' flow and services (RosterUpload, ParticipantImportStash, LeagueRosterPlanner,
 * ImportLeagueRoster) with JSON instead of pages: upload → preview (this) → choices → confirm with the preview's
 * `fingerprint`. Messages are given in English. Never names a phone, an address or a payment - the join drops them.
 */
readonly final class LeagueRosterApi
{
    public function __construct(
        private GetLeagueRosterTargets $getLeagueRosterTargets,
        private ParticipantImportStash $stash,
        private LeagueRosterPlanner $planner,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The kept roster of a not yet imported upload - null when it is gone (pruned, discarded, imported).
     */
    public function roster(string $leagueId, string $token): null|RosterTable
    {
        $scope = ParticipantImportStash::leagueScope($leagueId);
        $stashed = ParticipantImportStash::isToken($token) ? $this->stash->describe($token, $scope) : null;

        return $stashed !== null && $stashed->appliedAt === null ? $this->stash->roster($token, $scope) : null;
    }

    public function plan(string $leagueId, string $token, RosterTable $roster): LeagueRosterPlan
    {
        return $this->planner->plan($roster, $this->getLeagueRosterTargets->byId($leagueId), $this->choices($leagueId, $token));
    }

    /**
     * @return array<string, mixed>
     */
    public function choices(string $leagueId, string $token): array
    {
        return $this->stash->choices($token, ParticipantImportStash::leagueScope($leagueId));
    }

    /**
     * The preview as JSON.
     *
     * @return array<string, mixed>
     */
    public function preview(string $leagueId, string $token, RosterTable $roster, LeagueRosterPlan $plan): array
    {
        $choices = $this->choices($leagueId, $token);

        return [
            'leagueId' => $leagueId,
            'token' => $token,
            'fingerprint' => $plan->fingerprint,
            'canBeImported' => $plan->canBeApplied(),
            'counts' => [
                LeagueRosterTeamPlan::NEW => $plan->count(LeagueRosterTeamPlan::NEW),
                LeagueRosterTeamPlan::KNOWN => $plan->count(LeagueRosterTeamPlan::KNOWN),
                LeagueRosterTeamPlan::REMOVED => $plan->count(LeagueRosterTeamPlan::REMOVED),
                LeagueRosterTeamPlan::NEEDS_CHOICE => $plan->count(LeagueRosterTeamPlan::NEEDS_CHOICE),
                LeagueRosterTeamPlan::REFUSED => $plan->count(LeagueRosterTeamPlan::REFUSED),
                'captainOnly' => $plan->captainOnly(),
            ],
            'files' => array_map(static fn (array $file): array => ['name' => $file['name'], 'role' => $file['role']->value], $roster->files),
            'notes' => $this->texts($roster->notes),
            'ordersToConfirm' => $plan->ordersToConfirm(),
            'teams' => array_map(fn (LeagueRosterTeamPlan $team): array => [
                'row' => $team->team->row,
                'ticket' => $team->team->externalId,
                'order' => $team->team->orderNumber,
                'title' => $team->team->title,
                'name' => $team->team->name(),
                'captain' => $team->team->captain,
                'partner' => $team->team->partner !== '' ? $team->team->partner : null,
                'status' => $team->status,
                'refusal' => $team->refusal,
                'knownName' => $team->knownName,
                'orderToConfirm' => $team->orderToConfirm,
                'divisionId' => $team->divisionId,
                'eventId' => $team->eventId,
                'place' => $team->place,
                'groupId' => $team->sideId,
                'roundIds' => $team->rounds,
                'joinsFromWeek' => $team->joinsFromWeek,
                'joinsNoNight' => $team->joinsNoNight,
                'messages' => $this->texts($plan->messagesOf($team)),
            ], $plan->teams),
            'events' => array_map(fn (LeagueRosterEventPlan $event): array => [
                'id' => $event->event->id,
                'name' => $event->event->name,
                'canBeApplied' => $event->plan->canBeApplied(),
                'new' => $event->plan->count(ParticipantImportRowAction::New),
                'updated' => $event->plan->count(ParticipantImportRowAction::Update),
                'unchanged' => $event->plan->count(ParticipantImportRowAction::Unchanged),
                'errors' => $this->texts($event->plan->errors),
                'warnings' => $this->texts($event->plan->warnings),
            ], $plan->events),
            'choices' => $choices,
        ];
    }

    /**
     * The organiser's choices merged onto the kept ones - `tickets` {"<ticket type as in the file>": {"division",
     * "event", "side"}}, `teams` {"<ticket>": {…}} (ids of this league's divisions / venue events / sides; "" or null
     * clears), `orders` ["<order number>", …] = "These teams are right" for an order whose teams swapped names.
     *
     * @param array<string, mixed> $body
     *
     * @throws InternalApiInvalidInput
     */
    public function saveChoices(string $leagueId, string $token, RosterTable $roster, array $body): void
    {
        $known = LeagueRosterChoices::knownKeys($roster);
        $choices = $this->choices($leagueId, $token);

        foreach ([LeagueRosterChoices::TICKETS => ColumnMapping::ticketKey(...), LeagueRosterChoices::TEAMS => LeagueEntrant::externalIdKey(...)] as $kind => $keyOf) {
            $posted = $body[$kind] ?? [];

            if (!is_array($posted) || ($posted !== [] && array_is_list($posted))) {
                throw new InternalApiInvalidInput([$kind => 'must be an object: key => {"division", "event", "side"}.']);
            }

            foreach ($posted as $name => $fields) {
                $key = $keyOf((string) $name);

                if (!isset($known[$kind][$key])) {
                    throw new InternalApiInvalidInput([$kind . '.' . $name => 'is not in the uploaded files.']);
                }

                if (!is_array($fields) || array_diff(array_map(strval(...), array_keys($fields)), LeagueRosterChoices::FIELDS) !== []) {
                    throw new InternalApiInvalidInput([$kind . '.' . $name => 'must be an object with "division", "event" and/or "side".']);
                }

                // null clears, like "" (the page's empty select)
                $fields = array_map(static fn (mixed $value): mixed => $value ?? '', $fields);

                foreach ($fields as $field => $value) {
                    if (!LeagueRosterChoices::isValue($value, (string) $field)) {
                        throw new InternalApiInvalidInput([$kind . '.' . $name . '.' . $field => $field === 'event'
                            ? 'must be an event id, or "<event id>|<place>" for a place of an event holding several, or null / "" to clear.'
                            : 'must be an id, or null / "" to clear.']);
                    }
                }

                $choices = LeagueRosterChoices::with($choices, $kind, $key, $fields);
            }
        }

        $orders = $body['orders'] ?? [];

        if (!is_array($orders) || !array_is_list($orders)) {
            throw new InternalApiInvalidInput(['orders' => 'must be a list of order numbers.']);
        }

        $confirmed = [];

        foreach ($orders as $order) {
            $key = is_string($order) || is_int($order) ? LeagueEntrant::externalIdKey((string) $order) : '';

            if (!isset($known[LeagueRosterChoices::ORDERS][$key])) {
                throw new InternalApiInvalidInput(['orders' => sprintf('%s is not an order of the uploaded files.', json_encode($order))]);
            }

            $confirmed[] = $key;
        }

        $this->stash->saveChoices($token, ParticipantImportStash::leagueScope($leagueId), LeagueRosterChoices::confirmOrders($choices, $confirmed));
    }

    /**
     * @param list<TranslatableMessage> $messages
     *
     * @return list<string>
     */
    private function texts(array $messages): array
    {
        return array_map(fn (TranslatableMessage $message): string => $message->trans($this->translator, 'en'), $messages);
    }
}
