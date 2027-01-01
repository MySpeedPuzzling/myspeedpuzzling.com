<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\DataImport\ImportRowAdder;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;

/**
 * A solve on a puzzle only the player sees (docs/features/data-import/unlisted-puzzles.md "A solve by hand"). Anything may
 * stay empty: no time is a relaxed solve, no name is solo.
 */
final class UnlistedSolveFormData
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

    public null|DateTimeImmutable $finishedAt = null;

    /** Names, separated by commas */
    public null|string $people = null;

    public bool $firstAttempt = false;

    #[Length(max: UnlistedSolve::COMMENT_MAX_LENGTH)]
    public null|string $comment = null;

    public static function of(UnlistedSolve $solve): self
    {
        $data = new self();
        $data->timeHours = intdiv($solve->seconds ?? 0, 3600);
        $data->timeMinutes = intdiv(($solve->seconds ?? 0) % 3600, 60);
        $data->timeSeconds = ($solve->seconds ?? 0) % 60;
        $data->finishedAt = $solve->day === null ? null : new DateTimeImmutable($solve->day);
        $data->people = $solve->people === [] ? null : implode(', ', $solve->people);
        $data->firstAttempt = $solve->firstTry;
        $data->comment = $solve->comment;

        return $data;
    }

    public function solve(): UnlistedSolve
    {
        $seconds = ($this->timeHours ?? 0) * 3600 + ($this->timeMinutes ?? 0) * 60 + ($this->timeSeconds ?? 0);
        $comment = trim($this->comment ?? '');

        return new UnlistedSolve(
            seconds: $seconds === 0 ? null : $seconds,
            day: $this->finishedAt?->format('Y-m-d'),
            people: $this->names(),
            firstTry: $this->firstAttempt,
            comment: $comment === '' ? null : $comment,
        );
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return ImportRowAdder::people(preg_split('/[,;、，\r\n]+/u', $this->people ?? '') ?: []);
    }
}
