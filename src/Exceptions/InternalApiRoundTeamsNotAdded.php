<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /internal-api/rounds/{roundId}/teams` refused before anything was written (docs/features/internal-api.md
 * "Pairs and teams of a round"): a solo round (`not_a_team_round`, 422), a pair of more than two people (`pair_too_big`,
 * 422), a person already in another pair/team of the round (`in_another_team`, 422 - never moved silently), a member's
 * name of several participants (`ambiguous_name`, 409) or a team name of several pairs/teams of the round
 * (`ambiguous_team_name`, 409). The sheet's own refusals and conflicts are InternalApiParticipantsNotAdded.
 */
final class InternalApiRoundTeamsNotAdded extends HttpException implements InternalApiErrorCode
{
    public const string NOT_A_TEAM_ROUND = 'not_a_team_round';
    public const string PAIR_TOO_BIG = 'pair_too_big';
    public const string IN_ANOTHER_TEAM = 'in_another_team';
    public const string AMBIGUOUS_NAME = 'ambiguous_name';
    public const string AMBIGUOUS_TEAM_NAME = 'ambiguous_team_name';

    private function __construct(
        int $status,
        string $message,
        private readonly string $errorCode,
    ) {
        parent::__construct($status, $message);
    }

    public static function notATeamRound(string $roundName): self
    {
        return new self(422, sprintf('"%s" is a solo round - pairs and teams only exist in a pair or team round. Nothing was added.', $roundName), self::NOT_A_TEAM_ROUND);
    }

    /**
     * @param list<string> $teams "<team name> (<people>)"
     */
    public static function pairTooBig(array $teams): self
    {
        return new self(422, sprintf('A pair holds at most 2 people: %s. Nothing was added.', implode('; ', $teams)), self::PAIR_TOO_BIG);
    }

    /**
     * @param list<string> $people "<person> is in <team>, not in <asked team>"
     */
    public static function inAnotherTeam(array $people): self
    {
        return new self(422, sprintf('Already in another pair/team of this round - move them on the participants sheet if that is right: %s. Nothing was added.', implode('; ', $people)), self::IN_ANOTHER_TEAM);
    }

    /**
     * @param list<string> $names
     */
    public static function ambiguousNames(array $names): self
    {
        return new self(409, sprintf(
            'Several participants of the event have the name of: %s - send a name that tells them apart. Nothing was added.',
            implode(', ', $names),
        ), self::AMBIGUOUS_NAME);
    }

    /**
     * @param list<string> $names
     */
    public static function ambiguousTeamNames(array $names): self
    {
        return new self(409, sprintf(
            'Several pairs/teams of this round have the name: %s - rename one on the participants sheet first. Nothing was added.',
            implode(', ', $names),
        ), self::AMBIGUOUS_TEAM_NAME);
    }

    public function internalApiErrorCode(): string
    {
        return $this->errorCode;
    }
}
