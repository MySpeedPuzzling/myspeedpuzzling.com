<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster;

use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\RosterExportFormat;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\RosterExportFormats;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFile;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Joins the files of a roster upload on the order number (docs/features/leagues/roster-import.md "The join"). Pure.
 *
 * - Every file is recognised by its headers (RosterExportFormats); a file nobody recognises, one two formats claim and
 *   two files of one role are errors - nothing is guessed.
 * - Only the columns the file's format reads are looked at (the whitelist): phone, address, payment and check-in never
 *   leave this class.
 * - An order is n tickets: n = the most rows it has in the tickets export or the questionnaire (at least 1). The
 *   tickets (by title) and the answers (by team name) are each sorted and paired in that order; the teams are numbered
 *   after sorting by (title, team): `<order>`, `<order>-2`, … - a re-sorted export keeps every team's number. An answer
 *   beyond the order's tickets gets no title (nothing is guessed).
 * - A captain on two tickets of one order: the first team is imported, the others are marked captainRepeated and left out.
 * - Captain = the questionnaire's first + last name, else the orders export's, else the ticket's buyer.
 * - A participant list (no order number, one row per team) is uploaded alone: each row is a ticket and an answer at once
 *   under a ticket of its own (listTicket()).
 */
readonly final class RosterJoin
{
    public const int MAX_FILES = 3;

    private const string NOTE = 'league_roster.join.';

    public function __construct(
        private RosterExportFormats $formats,
    ) {
    }

    /**
     * The format of a sheet when exactly one takes it.
     */
    public function recognise(ParticipantSheet $sheet): null|RosterExportFormat
    {
        $matches = $this->formats->recognise($sheet->headers);

        return count($matches) === 1 ? $matches[0]['format'] : null;
    }

    /**
     * @param list<RosterFile> $files
     */
    public function join(array $files): RosterTable
    {
        $errors = [];
        $recognised = [];
        $roles = [];

        if (count($files) > self::MAX_FILES) {
            return new RosterTable(errors: [new TranslatableMessage(self::NOTE . 'too_many_files', ['%max%' => self::MAX_FILES])]);
        }

        foreach ($files as $file) {
            $matches = $this->formats->recognise($file->sheet->headers);

            if ($matches === []) {
                $errors[] = new TranslatableMessage(self::NOTE . 'not_recognised', ['%file%' => $file->name]);

                continue;
            }

            if (count($matches) > 1) {
                $errors[] = new TranslatableMessage(self::NOTE . 'ambiguous', ['%file%' => $file->name]);

                continue;
            }

            $format = $matches[0]['format'];

            if (isset($roles[$format->role()->value])) {
                $errors[] = new TranslatableMessage(self::NOTE . 'role_twice', [
                    '%file%' => $file->name,
                    '%other%' => $roles[$format->role()->value],
                ]);

                continue;
            }

            $roles[$format->role()->value] = $file->name;
            $recognised[] = ['file' => $file, 'format' => $format, 'columns' => $matches[0]['columns']];
        }

        // A participant list is a whole roster: joined with nothing
        if (isset($roles[RosterFileRole::ParticipantList->value]) && count($recognised) > 1) {
            $errors[] = new TranslatableMessage(self::NOTE . 'list_alone', ['%file%' => $roles[RosterFileRole::ParticipantList->value]]);
        }

        $described = array_map(static fn (array $item): array => [
            'name' => $item['file']->name,
            'format' => $item['format']->key(),
            'role' => $item['format']->role(),
        ], $recognised);

        if ($errors !== []) {
            return new RosterTable(files: $described, errors: $errors);
        }

        /** @var array<string, string> $orderShown order key => the order number as first written */
        $orderShown = [];
        /** @var array<string, list<array{title: string, buyer: string}>> $tickets */
        $tickets = [];
        /** @var array<string, array{first: string, last: string}> $orders */
        $orders = [];
        /** @var array<string, list<array{first: string, last: string, email: string, team: string, partner: string}>> $answers */
        $answers = [];
        $hasPartner = false;
        $hasTitle = false;

        foreach ($recognised as ['file' => $file, 'format' => $format, 'columns' => $columns]) {
            $read = static fn (array $cells, RosterField $field): string => isset($columns[$field->value])
                ? self::clean($cells[$columns[$field->value]] ?? '')
                : '';

            $hasPartner = $hasPartner || isset($columns[RosterField::PartnerName->value]);
            $hasTitle = $hasTitle || isset($columns[RosterField::Title->value]);

            foreach ($file->sheet->rows as $cells) {
                if ($format->role() === RosterFileRole::ParticipantList) {
                    // One row = one team: its ticket and its answer at once, under a ticket of its own
                    $first = $read($cells, RosterField::FirstName);
                    $last = $read($cells, RosterField::LastName);
                    $email = $read($cells, RosterField::Email);
                    $team = $read($cells, RosterField::TeamName);
                    $title = $read($cells, RosterField::Title);
                    $order = self::listTicket($email, self::fullName($first, $last), $team, $title);

                    if ($order === null) {
                        continue;
                    }

                    $key = self::orderKey($order);
                    $orderShown[$key] ??= $order;
                    $tickets[$key][] = ['title' => $title, 'buyer' => ''];
                    $answers[$key][] = ['first' => $first, 'last' => $last, 'email' => $email, 'team' => $team, 'partner' => ''];

                    continue;
                }

                $order = $read($cells, RosterField::OrderNumber);

                if ($order === '') {
                    continue;
                }

                $key = self::orderKey($order);
                $orderShown[$key] ??= $order;

                if ($format->role() === RosterFileRole::Tickets) {
                    $tickets[$key][] = [
                        'title' => $read($cells, RosterField::Title),
                        'buyer' => $read($cells, RosterField::BuyerName),
                    ];
                } elseif ($format->role() === RosterFileRole::Orders) {
                    $orders[$key] ??= [
                        'first' => $read($cells, RosterField::FirstName),
                        'last' => $read($cells, RosterField::LastName),
                    ];
                } else {
                    $answers[$key][] = [
                        'first' => $read($cells, RosterField::FirstName),
                        'last' => $read($cells, RosterField::LastName),
                        'email' => $read($cells, RosterField::Email),
                        'team' => $read($cells, RosterField::TeamName),
                        'partner' => $read($cells, RosterField::PartnerName),
                    ];
                }
            }
        }

        $keys = array_keys($orderShown);

        // By order number - a participant list's tickets are hashes: its teams stay in the file's order
        if (isset($roles[RosterFileRole::ParticipantList->value]) === false) {
            usort($keys, static fn (string $a, string $b): int => strnatcasecmp($a, $b));
        }

        $teams = [];
        $notes = [];
        /** @var array<string, list<string>> $groupedNotes note key => order numbers */
        $groupedNotes = [];
        $row = 2;

        foreach ($keys as $key) {
            $order = $orderShown[$key];
            $orderTickets = $tickets[$key] ?? [];
            $orderAnswers = $answers[$key] ?? [];
            $orderBuyer = $orders[$key] ?? null;

            if (isset($roles[RosterFileRole::Tickets->value]) && $orderTickets === []) {
                $groupedNotes['not_in_tickets'][] = $order;
            }

            if (isset($roles[RosterFileRole::Orders->value]) && $orderBuyer === null) {
                $groupedNotes['not_in_orders'][] = $order;
            }

            if (isset($roles[RosterFileRole::Questionnaire->value]) && $orderAnswers === []) {
                $groupedNotes['no_answers'][] = $order;
            }

            if ($orderTickets !== [] && $orderAnswers !== [] && count($orderTickets) !== count($orderAnswers)) {
                $notes[] = new TranslatableMessage(self::NOTE . 'count_differs', [
                    '%order%' => $order,
                    '%tickets%' => count($orderTickets),
                    '%answers%' => count($orderAnswers),
                ]);
            }

            usort($orderTickets, static fn (array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
            usort($orderAnswers, static fn (array $a, array $b): int => strnatcasecmp($a['team'], $b['team']));

            $count = max(count($orderTickets), count($orderAnswers), 1);
            $orderTeams = [];

            for ($i = 0; $i < $count; $i++) {
                // More answers than tickets: the extra team has no title - nothing is guessed, the organiser chooses
                $ticket = $orderTickets[$i] ?? null;
                $answer = $orderAnswers[$i] ?? null;

                $captain = $answer !== null ? self::fullName($answer['first'], $answer['last']) : '';

                if ($captain === '' && $orderBuyer !== null) {
                    $captain = self::fullName($orderBuyer['first'], $orderBuyer['last']);
                }

                if ($captain === '' && $ticket !== null) {
                    $captain = $ticket['buyer'];
                }

                $orderTeams[] = [
                    'title' => $ticket['title'] ?? '',
                    'team' => $answer['team'] ?? '',
                    'captain' => $captain,
                    'partner' => $answer['partner'] ?? '',
                    'email' => $answer['email'] ?? '',
                ];
            }

            // A team without a title (an answer beyond the tickets) sorts last: a ticketed team keeps its number
            usort($orderTeams, static fn (array $a, array $b): int => [$a['title'] === '', mb_strtolower($a['title']), mb_strtolower($a['team'])] <=> [$b['title'] === '', mb_strtolower($b['title']), mb_strtolower($b['team'])]);

            $captains = [];

            foreach ($orderTeams as $position => $team) {
                $captainKey = $team['captain'] !== '' ? ParticipantNameKey::of($team['captain']) : null;

                $teams[] = new RosterTeam(
                    row: $row++,
                    externalId: $position === 0 ? $order : $order . '-' . ($position + 1),
                    orderNumber: $order,
                    captain: $team['captain'],
                    team: $team['team'],
                    partner: $team['partner'],
                    title: $team['title'],
                    email: $team['email'],
                    captainRepeated: $captainKey !== null && isset($captains[$captainKey]),
                );

                if ($captainKey !== null) {
                    $captains[$captainKey][] = $team['captain'];
                }
            }

            if ($count > 1) {
                $notes[] = new TranslatableMessage(self::NOTE . 'several_tickets', [
                    '%order%' => $order,
                    '%count%' => $count,
                    '%teams%' => implode(', ', array_map(
                        static fn (array $team): string => $team['team'] !== '' ? $team['team'] : '-',
                        $orderTeams,
                    )),
                ]);
            }

            foreach ($captains as $names) {
                if (count($names) > 1) {
                    $notes[] = new TranslatableMessage(self::NOTE . 'captain_on_several_tickets', [
                        '%order%' => $order,
                        '%name%' => $names[0],
                        '%count%' => count($names),
                    ]);
                }
            }
        }

        foreach ($groupedNotes as $note => $orderNumbers) {
            $notes[] = new TranslatableMessage(self::NOTE . $note, [
                '%count%' => count($orderNumbers),
                '%orders%' => self::listed($orderNumbers),
            ]);
        }

        return new RosterTable(
            teams: $teams,
            files: $described,
            notes: $notes,
            errors: $teams === [] ? [new TranslatableMessage(self::NOTE . 'no_orders')] : [],
            hasTitle: $hasTitle,
            hasPartner: $hasPartner,
        );
    }

    /**
     * The order number as tickets store it - case and outer spaces ignored (LeagueEntrant::externalIdKey()).
     */
    public static function orderKey(string $order): string
    {
        return LeagueEntrant::externalIdKey($order);
    }

    /**
     * The ticket of a participant list's row (no order number there): stable across re-exports of the list, so a
     * re-import updates its team instead of adding another. The captain's e-mail (case ignored) + the ticket type, else
     * the captain's name (ParticipantNameKey) + the ticket type, else the team's name + the ticket type - with the ticket
     * type, one captain's teams of two nights are two teams. Hashed: no address in a ticket (it is shown as the order,
     * stored as the participant's external id). A changed e-mail or ticket type makes a new team. Null for an empty row.
     */
    public static function listTicket(string $email, string $captain, string $team, string $title): null|string
    {
        $title = mb_strtolower(self::clean($title));

        if ($email !== '') {
            $identity = 'e:' . mb_strtolower($email);
        } elseif ($captain !== '') {
            $identity = 'n:' . ParticipantNameKey::of($captain);
        } elseif ($team !== '') {
            $identity = 't:' . mb_strtolower(self::clean($team));
        } else {
            return null;
        }

        return 'list-' . substr(hash('sha256', $identity . '|' . $title), 0, 12);
    }

    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function fullName(string $first, string $last): string
    {
        return trim($first . ' ' . $last);
    }

    /**
     * @param list<string> $values
     */
    private static function listed(array $values): string
    {
        $shown = array_slice($values, 0, 10);

        return implode(', ', $shown) . (count($values) > count($shown) ? ', …' : '');
    }
}
