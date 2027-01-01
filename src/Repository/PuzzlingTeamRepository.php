<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzlingTeam;
use SpeedPuzzling\Web\Entity\PuzzlingTeamArchive;
use SpeedPuzzling\Web\Entity\PuzzlingTeamMember;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Value\PuzzlingTeamArchiveAsItWas;
use SpeedPuzzling\Web\Value\PuzzlingTeamAsItWas;
use SpeedPuzzling\Web\Value\PuzzlingTeamMemberAsItWas;

readonly final class PuzzlingTeamRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PuzzlingTeamNotFound
     */
    public function get(string $teamId): PuzzlingTeam
    {
        if (Uuid::isValid($teamId) === false) {
            throw new PuzzlingTeamNotFound();
        }

        $team = $this->entityManager->find(PuzzlingTeam::class, $teamId);

        if ($team === null) {
            throw new PuzzlingTeamNotFound();
        }

        return $team;
    }

    public function remove(PuzzlingTeam $team): void
    {
        $this->entityManager->remove($team);
    }

    /**
     * Everything of a team that has no results, for Undo after it was deleted.
     */
    public function asItWas(PuzzlingTeam $team): PuzzlingTeamAsItWas
    {
        return new PuzzlingTeamAsItWas(
            teamId: $team->id->toString(),
            compositionKey: $team->compositionKey,
            size: $team->size,
            createdAt: $team->createdAt,
            name: $team->name,
            namedById: $team->namedBy?->id->toString(),
            namedAt: $team->namedAt,
            preparedById: $team->preparedBy?->id->toString(),
            members: array_map(
                static fn (PuzzlingTeamMember $member): PuzzlingTeamMemberAsItWas => new PuzzlingTeamMemberAsItWas($member->memberKey, $member->player?->id->toString(), $member->guestName, $member->position),
                $this->entityManager->getRepository(PuzzlingTeamMember::class)->findBy(['team' => $team], ['position' => 'ASC']),
            ),
            archives: array_map(
                static fn (PuzzlingTeamArchive $archive): PuzzlingTeamArchiveAsItWas => new PuzzlingTeamArchiveAsItWas($archive->player->id->toString(), $archive->archivedAt),
                $this->entityManager->getRepository(PuzzlingTeamArchive::class)->findBy(['team' => $team]),
            ),
        );
    }

    /**
     * The same people are the same team, also one put together again since.
     */
    public function hasTeamOf(string $compositionKey): bool
    {
        return $this->entityManager->getRepository(PuzzlingTeam::class)->count(['compositionKey' => $compositionKey]) > 0;
    }

    /**
     * @param array<string, Player> $players everybody named in it, by their id
     */
    public function putBack(PuzzlingTeamAsItWas $was, array $players): void
    {
        $team = new PuzzlingTeam(
            Uuid::fromString($was->teamId),
            $was->compositionKey,
            $was->size,
            $was->createdAt,
            $was->name,
            $players[$was->preparedById ?? ''] ?? null,
        );
        $team->namedBy = $players[$was->namedById ?? ''] ?? null;
        $team->namedAt = $was->namedAt;
        $this->entityManager->persist($team);

        foreach ($was->members as $member) {
            $this->entityManager->persist(new PuzzlingTeamMember(Uuid::uuid7(), $team, $member->memberKey, $players[$member->playerId ?? ''] ?? null, $member->guestName, $member->position));
        }

        foreach ($was->archives as $archive) {
            if (isset($players[$archive->playerId])) {
                $this->entityManager->persist(new PuzzlingTeamArchive(Uuid::uuid7(), $team, $players[$archive->playerId], $archive->archivedAt));
            }
        }
    }

    /**
     * Guests have no account, so only a registered member ever matches.
     */
    public function isMember(PuzzlingTeam $team, string $playerId): bool
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM puzzling_team_member WHERE team_id = :teamId AND player_id = :playerId',
            ['teamId' => $team->id->toString(), 'playerId' => $playerId],
        ) !== false;
    }

    /**
     * @return list<string>
     */
    public function memberPlayerIds(PuzzlingTeam $team): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT player_id FROM puzzling_team_member WHERE team_id = :teamId AND player_id IS NOT NULL',
            ['teamId' => $team->id->toString()],
        );

        return $ids;
    }

    public function findByCompositionKey(string $compositionKey): null|PuzzlingTeam
    {
        return $this->entityManager->getRepository(PuzzlingTeam::class)->findOneBy(['compositionKey' => $compositionKey]);
    }

    public function hasResults(PuzzlingTeam $team): bool
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM puzzle_solving_time WHERE puzzling_team_id = :teamId LIMIT 1',
            ['teamId' => $team->id->toString()],
        ) !== false;
    }
}
