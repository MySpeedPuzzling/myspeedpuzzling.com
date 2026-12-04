<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster;

use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\Roster\RosterTable;

/**
 * The one owner of the organiser's choices on a league roster preview as ParticipantImportStash keeps them
 * (docs/features/leagues/roster-import.md) - `tickets` and `teams` {key: {division, event, side}}, `orders` {key:
 * "confirmed"} - for the roster page (LeagueRosterChoicesController) and the internal API (LeagueRosterApi). Only the
 * shape is kept here; LeagueRosterPlanner takes only ids of this league. Each caller keeps its own strictness: the page
 * ignores what it does not know, the API refuses it.
 */
final class LeagueRosterChoices
{
    public const array FIELDS = ['division', 'event', 'side'];

    public const string TICKETS = 'tickets';
    public const string TEAMS = 'teams';
    public const string ORDERS = 'orders';

    /**
     * The keys a choice may name: ticket types, teams (their ticket) and order numbers of the uploaded roster.
     *
     * @return array{tickets: array<string, true>, teams: array<string, true>, orders: array<string, true>}
     */
    public static function knownKeys(RosterTable $roster): array
    {
        $keys = [self::TICKETS => [], self::TEAMS => [], self::ORDERS => []];

        foreach ($roster->teams as $team) {
            $keys[self::TICKETS][ColumnMapping::ticketKey($team->title)] = true;
            $keys[self::TEAMS][LeagueEntrant::externalIdKey($team->externalId)] = true;
            $keys[self::ORDERS][LeagueEntrant::externalIdKey($team->orderNumber)] = true;
        }

        return $keys;
    }

    /**
     * An id, or "" - for `event` also a venue of an event holding several places: "<event id>|<place>"
     * (LeagueRosterTargets::venues(); a place never holds `|` nor control characters, LeaguePlaceName)
     */
    public static function isValue(mixed $value, string $field = 'event'): bool
    {
        if (!is_string($value)) {
            return false;
        }

        return $value === '' || preg_match($field === 'event' ? '/^[0-9a-fA-F-]{36}(\|[^|\p{Cc}]{1,320})?$/u' : '/^[0-9a-fA-F-]{36}$/', $value) === 1;
    }

    /**
     * One ticket type's or team's fields onto the kept choices: an id or "" (= cleared) per field; any other value is
     * left out and the field keeps what it had.
     *
     * @param array<string, mixed> $choices
     * @param array<mixed> $fields
     * @return array<string, mixed>
     */
    public static function with(array $choices, string $kind, string $key, array $fields): array
    {
        foreach (self::FIELDS as $field) {
            $value = $fields[$field] ?? null;

            if (self::isValue($value, $field)) {
                assert(is_string($value));
                $current = is_array($choices[$kind] ?? null) ? $choices[$kind] : [];
                $entry = is_array($current[$key] ?? null) ? $current[$key] : [];
                $entry[$field] = strtolower($value);
                $current[$key] = $entry;
                $choices[$kind] = $current;
            }
        }

        return $choices;
    }

    /**
     * "These teams are right" for orders whose teams swapped names (LeagueRosterPlanner::confirmRenamedOrders) - added
     * to the orders confirmed before.
     *
     * @param array<string, mixed> $choices
     * @param list<string> $orderKeys
     * @return array<string, mixed>
     */
    public static function confirmOrders(array $choices, array $orderKeys): array
    {
        $confirmed = array_fill_keys($orderKeys, 'confirmed');
        $choices[self::ORDERS] = $confirmed + (is_array($choices[self::ORDERS] ?? null) ? $choices[self::ORDERS] : []);

        return $choices;
    }
}
