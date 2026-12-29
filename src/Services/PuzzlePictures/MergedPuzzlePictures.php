<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzlePicture;
use SpeedPuzzling\Web\Repository\PuzzlePictureRepository;
use SpeedPuzzling\Web\Value\PuzzlePictureKind;

/**
 * What a merge does with the pictures beside the main one, and what its revert gives back (docs/features/puzzle-pictures.md).
 * The puzzle that stays keeps its box picture, the box of a merged one becomes a further picture there - or its box when
 * it had none. The merge's audit holds every row as it was, so nothing a merge does here is lost.
 */
readonly final class MergedPuzzlePictures
{
    public function __construct(
        private PuzzlePictureRepository $puzzlePictureRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<Puzzle> $mergedPuzzles
     * @return array{moved: list<array<string, mixed>>, givenUp: list<array<string, mixed>>} For the audit: each as it was on
     *     its own puzzle. Given up = no place for one more, its row is deleted, its file stays
     */
    public function moveToSurvivor(array $mergedPuzzles, Puzzle $survivor): array
    {
        $moved = [];
        $givenUp = [];
        $hasBox = false;
        $others = 0;
        $nextPosition = 0;

        foreach ($this->puzzlePictureRepository->ofPuzzle($survivor) as $picture) {
            if ($picture->kind === PuzzlePictureKind::Box) {
                $hasBox = true;
            } else {
                $others++;
                $nextPosition = max($nextPosition, $picture->position + 1);
            }
        }

        foreach ($mergedPuzzles as $mergedPuzzle) {
            foreach ($this->puzzlePictureRepository->ofPuzzle($mergedPuzzle) as $picture) {
                $asItWas = self::toArray($picture);

                if ($picture->kind === PuzzlePictureKind::Box && $hasBox === false) {
                    $picture->moveTo($survivor, PuzzlePictureKind::Box, 0);
                    $hasBox = true;
                    $moved[] = $asItWas;
                } elseif ($others < PuzzlePicture::MAX_OTHERS) {
                    $picture->moveTo($survivor, PuzzlePictureKind::Other, $nextPosition);
                    $others++;
                    $nextPosition++;
                    $moved[] = $asItWas;
                } else {
                    $this->puzzlePictureRepository->delete($picture);
                    $givenUp[] = $asItWas;
                }
            }
        }

        return ['moved' => $moved, 'givenUp' => $givenUp];
    }

    /**
     * @param mixed $pictures What moveToSurvivor() answered, as the audit holds it - null in audits from before 2026-12-29
     * @return array{returned: int, notReturned: int} Not returned: somebody replaced or removed the picture, or moved it on
     *     with another merge, after this one
     */
    public function giveBack(mixed $pictures, Puzzle $survivor, Puzzle $restored): array
    {
        $returned = 0;
        $notReturned = 0;

        foreach (self::rows($pictures, 'moved') as $asItWas) {
            $picture = $this->puzzlePictureRepository->find($asItWas['id']);

            if ($picture === null || $picture->puzzle->id->equals($survivor->id) === false || $picture->path !== $asItWas['path']) {
                $notReturned++;

                continue;
            }

            $picture->moveTo($restored, $asItWas['kind'], $asItWas['position']);
            $returned++;
        }

        foreach (self::rows($pictures, 'givenUp') as $asItWas) {
            $this->puzzlePictureRepository->save(new PuzzlePicture(
                id: Uuid::fromString($asItWas['id']),
                puzzle: $restored,
                kind: $asItWas['kind'],
                path: $asItWas['path'],
                ratio: $asItWas['ratio'],
                position: $asItWas['position'],
                addedBy: $asItWas['addedById'] !== null ? $this->entityManager->find(Player::class, $asItWas['addedById']) : null,
                addedAt: $asItWas['addedAt'] !== null ? new DateTimeImmutable($asItWas['addedAt']) : $this->clock->now(),
            ));
            $returned++;
        }

        return ['returned' => $returned, 'notReturned' => $notReturned];
    }

    /**
     * @return array<string, mixed>
     */
    private static function toArray(PuzzlePicture $picture): array
    {
        return [
            'id' => $picture->id->toString(),
            'puzzleId' => $picture->puzzle->id->toString(),
            'kind' => $picture->kind->value,
            'path' => $picture->path,
            'ratio' => $picture->ratio,
            'position' => $picture->position,
            'addedById' => $picture->addedBy?->id->toString(),
            'addedAt' => $picture->addedAt->format(DATE_ATOM),
        ];
    }

    /**
     * @return list<array{id: string, kind: PuzzlePictureKind, path: string, ratio: null|float, position: int, addedById: null|string, addedAt: null|string}>
     */
    private static function rows(mixed $pictures, string $what): array
    {
        $rows = is_array($pictures) && is_array($pictures[$what] ?? null) ? $pictures[$what] : [];
        $read = [];

        foreach ($rows as $row) {
            if (is_array($row) === false || is_string($row['id'] ?? null) === false || is_string($row['path'] ?? null) === false) {
                continue;
            }

            $kind = is_string($row['kind'] ?? null) ? PuzzlePictureKind::tryFrom($row['kind']) : null;
            $ratio = $row['ratio'] ?? null;

            $read[] = [
                'id' => $row['id'],
                'kind' => $kind ?? PuzzlePictureKind::Other,
                'path' => $row['path'],
                'ratio' => is_int($ratio) || is_float($ratio) ? (float) $ratio : null,
                'position' => is_int($row['position'] ?? null) ? $row['position'] : 0,
                'addedById' => is_string($row['addedById'] ?? null) ? $row['addedById'] : null,
                'addedAt' => is_string($row['addedAt'] ?? null) ? $row['addedAt'] : null,
            ];
        }

        return $read;
    }
}
