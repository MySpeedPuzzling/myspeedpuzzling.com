<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The candidate's v12 (README "Candidate v12"): v7's first tries and v11's repeats with the player's own record - how far off
 * their earlier predictions were, and how long they have been away from puzzling altogether. One part per kind
 * (OwnRecordPart), fitted daily on the stored predictions (OwnRecordFitter) and stored as the prediction_model_fit row of version 12.
 */
readonly final class OwnRecordModel
{
    /**
     * @param array<string, int|float|string> $summary
     */
    public function __construct(
        public OwnRecordPart $firstTry,
        public OwnRecordPart $repeat,
        public array $summary = [],
    ) {
    }

    public function part(bool $repeat): OwnRecordPart
    {
        return $repeat ? $this->repeat : $this->firstTry;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['first_try' => $this->firstTry->toArray(), 'repeat' => $this->repeat->toArray(), 'summary' => $this->summary];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): null|self
    {
        $firstTry = is_array($data['first_try'] ?? null) ? OwnRecordPart::fromArray($data['first_try']) : null;
        $repeat = is_array($data['repeat'] ?? null) ? OwnRecordPart::fromArray($data['repeat']) : null;

        if ($firstTry === null || $repeat === null) {
            return null;
        }

        $summary = [];

        foreach (is_array($data['summary'] ?? null) ? $data['summary'] : [] as $key => $value) {
            if (is_string($key) && (is_int($value) || is_float($value) || is_string($value))) {
                $summary[$key] = $value;
            }
        }

        return new self($firstTry, $repeat, $summary);
    }
}
