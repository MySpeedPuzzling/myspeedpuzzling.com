<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\SolvingTime;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;

/**
 * "Edit" of a waiting hidden result (docs/features/hidden-results.md §17) - the values its tracker may change, filled
 * from the stored payload.
 */
final class EditHiddenResultFormData
{
    #[PositiveOrZero]
    #[Range(max: 999)]
    public null|int $timeHours = 0;

    #[PositiveOrZero]
    #[Range(max: 59)]
    public null|int $timeMinutes = 0;

    #[PositiveOrZero]
    #[Range(max: 59)]
    public null|int $timeSeconds = 0;

    // Unfinished: the pieces placed when the time ran out, as typed (read through piecesPlacedCount())
    public null|string $piecesPlaced = null;

    public null|DateTimeImmutable $finishedAt = null;

    public null|string $comment = null;

    public bool $firstAttempt = false;

    public bool $unboxed = false;

    public static function fromPayload(HiddenResultPayload $payload): self
    {
        $data = new self();
        $seconds = HiddenResultPayload::secondsOf($payload->time);

        if ($seconds !== null) {
            $data->timeHours = intdiv($seconds, 3600);
            $data->timeMinutes = intdiv($seconds % 3600, 60);
            $data->timeSeconds = $seconds % 60;
        }

        $data->piecesPlaced = $payload->kind === HiddenResultKind::Unfinished && $payload->piecesPlaced !== null ? (string) $payload->piecesPlaced : null;
        $data->finishedAt = $payload->finishedAt;
        $data->comment = $payload->comment;
        $data->firstAttempt = $payload->firstAttempt;
        $data->unboxed = $payload->unboxed;

        return $data;
    }

    public function hasTime(): bool
    {
        return ($this->timeHours ?? 0) > 0 || ($this->timeMinutes ?? 0) > 0 || ($this->timeSeconds ?? 0) > 0;
    }

    /**
     * "1:02:03" - null without a time
     */
    public function timeAsString(): null|string
    {
        if ($this->hasTime() === false) {
            return null;
        }

        return SolvingTime::fromHoursMinutesSeconds($this->timeHours ?? 0, $this->timeMinutes ?? 0, $this->timeSeconds ?? 0)->toTimeString();
    }

    /**
     * The pieces placed as typed - null when empty or no whole number
     */
    public function piecesPlacedCount(): null|int
    {
        $value = trim($this->piecesPlaced ?? '');

        return $value !== '' && strlen($value) <= 6 && ctype_digit($value) ? (int) $value : null;
    }
}
