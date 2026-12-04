<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Roster;

use SpeedPuzzling\Web\Value\ParticipantSheet;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What RosterJoin made of a roster upload: one team per ticket, the files it recognised, notes for the preview and the
 * errors that stop the upload. As a participant list (toSheet() / toCsv()) it is the "synthetic table" the event import
 * maps like any team-ticket file - the captain carries the ticket and the e-mail (ColumnMapping::$captainCarriesTicket).
 */
readonly final class RosterTable
{
    public const string MEMBER_1 = 'Member 1';
    public const string MEMBER_2 = 'Member 2';
    public const string TEAM = 'Team';
    public const string TICKET_TYPE = 'Ticket type';
    public const string EXTERNAL_ID = 'External id';
    public const string EMAIL = 'Email';

    public const array HEADERS = [self::MEMBER_1, self::MEMBER_2, self::TEAM, self::TICKET_TYPE, self::EXTERNAL_ID, self::EMAIL];

    /**
     * @param list<RosterTeam> $teams in row order
     * @param list<array{name: string, format: string, role: RosterFileRole}> $files
     * @param list<TranslatableMessage> $notes
     * @param list<TranslatableMessage> $errors nothing is imported while there is one
     */
    public function __construct(
        public array $teams = [],
        public array $files = [],
        public array $notes = [],
        public array $errors = [],
        public bool $hasTitle = false,
        public bool $hasPartner = false,
    ) {
    }

    public function isUsable(): bool
    {
        return $this->errors === [] && $this->teams !== [];
    }

    /**
     * The teams as a participant list - a team without a title gets $emptyTitle as its ticket type, so the event
     * import's ticket table can give all of them a round at once.
     */
    public function toSheet(string $emptyTitle = ''): ParticipantSheet
    {
        $rows = [];

        foreach ($this->teams as $team) {
            // Never two teams of one captain (RosterTeam::$captainRepeated) - the planner would block both
            if ($team->captainRepeated) {
                continue;
            }

            $rows[$team->row] = [
                $team->captain,
                $team->partner,
                $team->team,
                $team->title !== '' ? $team->title : $emptyTitle,
                $team->externalId,
                $team->email,
            ];
        }

        return new ParticipantSheet(self::HEADERS, $rows);
    }

    public function toCsv(string $emptyTitle = ''): string
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new \RuntimeException('No temporary stream for the roster table.');
        }

        try {
            $sheet = $this->toSheet($emptyTitle);
            fputcsv($stream, $sheet->headers, ',', '"', '');

            foreach ($sheet->rows as $cells) {
                fputcsv($stream, $cells, ',', '"', '');
            }

            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * As kept next to an upload (ParticipantImportStash::keepRoster()) - notes with scalar parameters only.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $messages = static fn (array $messages): array => array_map(static fn (TranslatableMessage $message): array => [
            'key' => $message->getMessage(),
            'parameters' => array_filter($message->getParameters(), static fn (mixed $value): bool => is_scalar($value)),
        ], $messages);

        return [
            'teams' => array_map(static fn (RosterTeam $team): array => [
                'row' => $team->row,
                'externalId' => $team->externalId,
                'orderNumber' => $team->orderNumber,
                'captain' => $team->captain,
                'team' => $team->team,
                'partner' => $team->partner,
                'title' => $team->title,
                'email' => $team->email,
                'captainRepeated' => $team->captainRepeated,
            ], $this->teams),
            'files' => array_map(static fn (array $file): array => ['name' => $file['name'], 'format' => $file['format'], 'role' => $file['role']->value], $this->files),
            'notes' => $messages($this->notes),
            'errors' => $messages($this->errors),
            'hasTitle' => $this->hasTitle,
            'hasPartner' => $this->hasPartner,
        ];
    }

    public static function fromArray(mixed $data): null|self
    {
        if (!is_array($data) || !is_array($data['teams'] ?? null) || !is_array($data['files'] ?? null)) {
            return null;
        }

        $string = static fn (mixed $value): string => is_string($value) ? $value : '';
        $teams = [];

        foreach ($data['teams'] as $team) {
            if (!is_array($team) || !is_int($team['row'] ?? null) || !is_string($team['externalId'] ?? null)) {
                return null;
            }

            $teams[] = new RosterTeam(
                row: $team['row'],
                externalId: $team['externalId'],
                orderNumber: $string($team['orderNumber'] ?? null),
                captain: $string($team['captain'] ?? null),
                team: $string($team['team'] ?? null),
                partner: $string($team['partner'] ?? null),
                title: $string($team['title'] ?? null),
                email: $string($team['email'] ?? null),
                captainRepeated: ($team['captainRepeated'] ?? false) === true,
            );
        }

        $files = [];
        foreach ($data['files'] as $file) {
            $role = is_array($file) ? RosterFileRole::tryFrom($string($file['role'] ?? null)) : null;

            if (is_array($file) && $role !== null) {
                $files[] = ['name' => $string($file['name'] ?? null), 'format' => $string($file['format'] ?? null), 'role' => $role];
            }
        }

        $messages = static function (mixed $items) use ($string): array {
            $messages = [];

            foreach (is_array($items) ? $items : [] as $item) {
                if (is_array($item) && is_string($item['key'] ?? null)) {
                    $parameters = [];

                    foreach (is_array($item['parameters'] ?? null) ? $item['parameters'] : [] as $name => $value) {
                        if (is_string($name) && is_scalar($value)) {
                            $parameters[$name] = $value;
                        }
                    }

                    $messages[] = new TranslatableMessage($string($item['key']), $parameters);
                }
            }

            return $messages;
        };

        return new self(
            teams: $teams,
            files: $files,
            notes: $messages($data['notes'] ?? null),
            errors: $messages($data['errors'] ?? null),
            hasTitle: ($data['hasTitle'] ?? false) === true,
            hasPartner: ($data['hasPartner'] ?? false) === true,
        );
    }

    public function captainOnlyTeams(): int
    {
        return count(array_filter($this->teams, static fn (RosterTeam $team): bool => $team->partner === ''));
    }
}
