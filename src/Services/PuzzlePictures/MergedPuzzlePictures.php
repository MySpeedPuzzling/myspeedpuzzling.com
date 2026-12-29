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
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Repository\PuzzlePictureRepository;
use SpeedPuzzling\Web\Value\PuzzlePictureKind;
use SpeedPuzzling\Web\Value\StoredPicture;

/**
 * What a merge does with the pictures beside the main one, and what its revert gives back (docs/features/puzzle-pictures.md).
 * The puzzle that stays keeps its box picture, the box of a merged one becomes a further picture there - or its box when
 * it had none. When the reviewer keeps another main picture as the box picture, that one takes the place: the box of the
 * puzzle that stays goes to its history, the box of a merged one becomes a further picture. The merge's audit holds every
 * row as it was, so nothing a merge does here is lost.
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
     * @param list<Puzzle> $puzzles
     * @param array<string, string> $shown Puzzle id (lower case) => the path the reviewer saw, '' for none
     *
     * @throws BoxPictureChangedMeanwhile
     */
    public function assertBoxesAsShown(array $puzzles, array $shown): void
    {
        foreach ($puzzles as $puzzle) {
            $path = $shown[$puzzle->id->toString()] ?? null;

            if ($path !== null && $path !== ($this->puzzlePictureRepository->findBox($puzzle)->path ?? '')) {
                throw new BoxPictureChangedMeanwhile();
            }
        }
    }

    /**
     * @param array<Puzzle> $mergedPuzzles
     * @param null|StoredPicture $keptAsBox A copy of the main picture that becomes the box picture, null = none does
     * @return array{moved: list<array<string, mixed>>, givenUp: list<array<string, mixed>>, keptAsBox: null|array{id: string, path: string, replaced: null|array<string, mixed>}}
     *     For the audit: each as it was on its own puzzle. Given up = no place for one more, its row is deleted, its file
     *     stays. Replaced = the box picture the survivor had
     */
    public function moveToSurvivor(array $mergedPuzzles, Puzzle $survivor, null|StoredPicture $keptAsBox = null, null|Player $keptBy = null): array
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

        $kept = null;

        if ($keptAsBox !== null) {
            $kept = $this->keepAsBox($survivor, $keptAsBox, $keptBy);
            $hasBox = true;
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

        return ['moved' => $moved, 'givenUp' => $givenUp, 'keptAsBox' => $kept];
    }

    /**
     * @return array{id: string, path: string, replaced: null|array<string, mixed>}
     */
    private function keepAsBox(Puzzle $survivor, StoredPicture $picture, null|Player $keptBy): array
    {
        $box = $this->puzzlePictureRepository->findBox($survivor);

        if ($box !== null) {
            $replaced = self::toArray($box);
            $box->replaceWith($picture, $keptBy, $this->clock->now());

            return ['id' => $box->id->toString(), 'path' => $picture->path, 'replaced' => $replaced];
        }

        $box = new PuzzlePicture(
            id: Uuid::uuid7(),
            puzzle: $survivor,
            kind: PuzzlePictureKind::Box,
            path: $picture->path,
            ratio: $picture->ratio,
            position: 0,
            addedBy: $keptBy,
            addedAt: $this->clock->now(),
        );
        $this->puzzlePictureRepository->save($box);

        return ['id' => $box->id->toString(), 'path' => $picture->path, 'replaced' => null];
    }

    /**
     * @param mixed $pictures What moveToSurvivor() answered, as the audit holds it - null in audits from before 2026-12-29
     * @return array{returned: int, notReturned: int} Not returned: somebody replaced or removed the picture, or moved it on
     *     with another merge, after this one - and the survivor's own box picture, when the merge kept another one as the
     *     box picture and somebody changed that one since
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

        [$survivorReturned, $survivorNotReturned] = $this->giveBackBoxOfSurvivor($pictures, $survivor);
        $returned += $survivorReturned;
        $notReturned += $survivorNotReturned;

        foreach (self::rows($pictures, 'givenUp') as $asItWas) {
            $this->puzzlePictureRepository->save(new PuzzlePicture(
                id: Uuid::fromString($asItWas['id']),
                puzzle: $restored,
                kind: $asItWas['kind'],
                path: $asItWas['path'],
                ratio: $asItWas['ratio'],
                position: $asItWas['position'],
                addedBy: $this->adderOf($asItWas),
                addedAt: $this->addedAtOf($asItWas),
            ));
            $returned++;
        }

        return ['returned' => $returned, 'notReturned' => $notReturned];
    }

    /**
     * The picture the merge kept as the box picture goes, the one it replaced comes back.
     *
     * @return array{int, int} returned, not returned
     */
    private function giveBackBoxOfSurvivor(mixed $pictures, Puzzle $survivor): array
    {
        $kept = is_array($pictures) && is_array($pictures['keptAsBox'] ?? null) ? $pictures['keptAsBox'] : null;

        if ($kept === null || is_string($kept['id'] ?? null) === false) {
            return [0, 0];
        }

        $replaced = self::rows(['replaced' => [$kept['replaced'] ?? null]], 'replaced')[0] ?? null;
        $box = $this->puzzlePictureRepository->find($kept['id']);

        if ($box === null || $box->puzzle->id->equals($survivor->id) === false || $box->path !== ($kept['path'] ?? null)) {
            // Without one before the merge there is nothing to bring back
            return [0, $replaced !== null ? 1 : 0];
        }

        if ($replaced === null) {
            $this->puzzlePictureRepository->delete($box);

            return [0, 0];
        }

        $box->replaceWith(new StoredPicture($replaced['path'], $replaced['ratio']), $this->adderOf($replaced), $this->addedAtOf($replaced));

        return [1, 0];
    }

    /**
     * @param array{addedById: null|string, ...} $asItWas
     */
    private function adderOf(array $asItWas): null|Player
    {
        return $asItWas['addedById'] !== null ? $this->entityManager->find(Player::class, $asItWas['addedById']) : null;
    }

    /**
     * @param array{addedAt: null|string, ...} $asItWas
     */
    private function addedAtOf(array $asItWas): DateTimeImmutable
    {
        return $asItWas['addedAt'] !== null ? new DateTimeImmutable($asItWas['addedAt']) : $this->clock->now();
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
