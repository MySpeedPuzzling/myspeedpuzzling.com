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

    public function captainOnlyTeams(): int
    {
        return count(array_filter($this->teams, static fn (RosterTeam $team): bool => $team->partner === ''));
    }
}
