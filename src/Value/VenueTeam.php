<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whom somebody named as their partner(s) in one pair or team round when they checked in at the online venue
 * (docs/features/online-competitions/venue-parts.md §9): the names as typed - or picked from their co-puzzlers - and the
 * pair's/team's own name. Sent with CheckInToVenue and kept on the check-in's record (OnlineCheckInRequest::$teams) as
 * toArray() writes it: what a waiting page repeats and what a host answers. No members and $later = "I don't know
 * yet"; names and $later = a host said no to them: the person plays and has nobody.
 */
readonly final class VenueTeam
{
    public string $roundId;

    /**
     * @param list<OnlineJoinMember> $members
     */
    public function __construct(
        string $roundId,
        public array $members,
        public null|string $teamName = null,
        public bool $later = false,
    ) {
        $this->roundId = strtolower($roundId);
    }

    public function withLater(bool $later): self
    {
        return new self($this->roundId, $this->members, $this->teamName, $later);
    }

    /**
     * @return array{round: string, name: null|string, later: bool, members: list<array{name: string, player: null|string}>}
     */
    public function toArray(): array
    {
        return [
            'round' => $this->roundId,
            'name' => $this->teamName,
            'later' => $this->later,
            'members' => array_map(static fn (OnlineJoinMember $member): array => [
                'name' => $member->name,
                'player' => $member->pickedPlayerId,
            ], $this->members),
        ];
    }

    /**
     * The stored value back - anything this version does not know is left out, never an error (two releases run side by
     * side during a deploy)
     *
     * @return list<self>
     */
    public static function listFrom(mixed $stored): array
    {
        $teams = [];

        foreach (is_array($stored) ? $stored : [] as $team) {
            if (!is_array($team) || !is_string($team['round'] ?? null)) {
                continue;
            }

            $members = [];

            foreach (is_array($team['members'] ?? null) ? $team['members'] : [] as $member) {
                if (is_array($member) && is_string($member['name'] ?? null)) {
                    $members[] = new OnlineJoinMember($member['name'], is_string($member['player'] ?? null) ? $member['player'] : null);
                }
            }

            $teams[] = new self($team['round'], $members, is_string($team['name'] ?? null) ? $team['name'] : null, ($team['later'] ?? false) === true);
        }

        return $teams;
    }
}
