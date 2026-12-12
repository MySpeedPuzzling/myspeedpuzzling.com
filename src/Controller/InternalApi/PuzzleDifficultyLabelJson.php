<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use DateTimeInterface;
use SpeedPuzzling\Web\Results\PuzzleDifficultyLabel;

/**
 * A training label as the internal API answers it (GET /internal-api/puzzle-difficulty-labels and the `label` of
 * GET /internal-api/puzzle-difficulty-estimates/missing - the same shape).
 */
final class PuzzleDifficultyLabelJson
{
    /**
     * @return array<string, mixed>
     */
    public static function of(PuzzleDifficultyLabel $label): array
    {
        return [
            'puzzleId' => $label->puzzleId,
            'logDifficulty' => $label->logDifficulty,
            'labelSource' => $label->labelSource,
            'meanLogIndex' => $label->meanLogIndex,
            'indexCount' => $label->indexCount,
            'piecesCount' => $label->piecesCount,
            'manufacturerId' => $label->manufacturerId,
            'addedAt' => $label->addedAt?->format(DateTimeInterface::ATOM),
            'imageFingerprint' => $label->imageFingerprint,
        ];
    }
}
