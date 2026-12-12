<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Api;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundPuzzleNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may manage a competition through API v1 (docs/features/api/README.md "Competition management"): the token's
 * player when the website's organiser pages would let them edit it - GetCompetitionPermissions::canEditCompetition()
 * (creator, maintainers, the series' and the organization's team). Admin rights are NOT carried by a token: an admin
 * who does not organise the event gets the same 404 as anybody else (fail closed - the website's COMPETITION_EDIT voter
 * also lets admins in, a token never does).
 *
 * Unknown, malformed and not-managed ids all answer the same 404, checked before anything that depends on the state of
 * the round or its puzzles - nobody learns whether a competition, a round or a secret puzzle exists.
 */
readonly final class ManagedCompetitionAccess
{
    /**
     * The operations' security: a PAT, or an OAuth2 token of a user with competitions:write (OAuth2Scope::
     * CompetitionsWrite->role() - pinned by CompetitionManagementApiTest). A client_credentials token never passes: it
     * has no user, and the scope is stripped from it anyway.
     */
    public const string SECURITY = "is_granted('ROLE_PAT') or (is_granted('ROLE_OAUTH2_USER') and is_granted('ROLE_OAUTH2_COMPETITIONS:WRITE'))";

    public function __construct(
        private Security $security,
        private GetCompetitionPermissions $getCompetitionPermissions,
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionRoundPuzzleRepository $competitionRoundPuzzleRepository,
    ) {
    }

    /**
     * @return string the token player's id
     *
     * @throws CompetitionNotFound
     */
    public function assertManages(string $competitionId): string
    {
        $user = $this->security->getUser();

        // The access_control row and the operations' security let only a player's token (PAT, OAuth2 user) this far
        if (!$user instanceof ApiUser || Uuid::isValid($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $playerId = $user->getPlayer()->id->toString();

        if ($this->getCompetitionPermissions->forPlayer($playerId)->canEditCompetition($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        return $playerId;
    }

    /**
     * A round of the competition (the caller checked assertManages() first) - another competition's round is a 404.
     *
     * @throws CompetitionRoundNotFound
     */
    public function round(string $competitionId, string $roundId): CompetitionRound
    {
        $round = $this->competitionRoundRepository->get($roundId);

        if ($round->competition->id->toString() !== strtolower($competitionId)) {
            throw new CompetitionRoundNotFound();
        }

        return $round;
    }

    /**
     * @throws CompetitionRoundPuzzleNotFound
     */
    public function roundPuzzle(string $competitionId, string $roundPuzzleId): CompetitionRoundPuzzle
    {
        $roundPuzzle = $this->competitionRoundPuzzleRepository->get($roundPuzzleId);

        if ($roundPuzzle->round->competition->id->toString() !== strtolower($competitionId)) {
            throw new CompetitionRoundPuzzleNotFound();
        }

        return $roundPuzzle;
    }
}
