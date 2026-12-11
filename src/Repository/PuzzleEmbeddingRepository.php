<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleEmbedding;
use SpeedPuzzling\Web\Value\ImageAnalyzer;

readonly final class PuzzleEmbeddingRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOne(string $puzzleId, ImageAnalyzer $analyzer): null|PuzzleEmbedding
    {
        if (Uuid::isValid($puzzleId) === false) {
            return null;
        }

        $embedding = $this->entityManager->getRepository(PuzzleEmbedding::class)->findOneBy([
            'puzzle' => strtolower($puzzleId),
            'analyzer' => $analyzer,
        ]);

        return $embedding instanceof PuzzleEmbedding ? $embedding : null;
    }

    /**
     * Every stored embedding of the listed puzzles (of one analyzer when given), in one statement, keyed by
     * key() - unknown ids are simply absent.
     *
     * @param list<string> $puzzleIds
     *
     * @return array<string, PuzzleEmbedding>
     */
    public function findForPuzzles(array $puzzleIds, null|ImageAnalyzer $analyzer = null): array
    {
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), array_filter($puzzleIds, Uuid::isValid(...)))));

        if ($puzzleIds === []) {
            return [];
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('embedding')
            ->from(PuzzleEmbedding::class, 'embedding')
            ->where('embedding.puzzle IN (:puzzleIds)')
            ->setParameter('puzzleIds', $puzzleIds);

        if ($analyzer !== null) {
            $queryBuilder->andWhere('embedding.analyzer = :analyzer')->setParameter('analyzer', $analyzer->value);
        }

        /** @var list<PuzzleEmbedding> $embeddings */
        $embeddings = $queryBuilder->getQuery()->getResult();
        $keyed = [];

        foreach ($embeddings as $embedding) {
            $keyed[self::key($embedding->puzzle->id->toString(), $embedding->analyzer)] = $embedding;
        }

        return $keyed;
    }

    public static function key(string $puzzleId, ImageAnalyzer $analyzer): string
    {
        return strtolower($puzzleId) . '|' . $analyzer->value;
    }

    public function save(PuzzleEmbedding $embedding): void
    {
        $this->entityManager->persist($embedding);
    }

    public function delete(PuzzleEmbedding $embedding): void
    {
        $this->entityManager->remove($embedding);
    }
}
