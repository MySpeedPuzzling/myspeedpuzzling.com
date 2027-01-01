<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One run of the call's measuring page (CallMeasurementRuns): its own meeting - kept in the cache for as long as a run
 * can take. What it found out is a CallMeasurementResult.
 */
final readonly class CallMeasurementRun
{
    public const array MODES = ['short', 'long', 'quick', 'sizes', 'rules', 'thin', 'two', 'three'];
    // What a browser may be asked to send; everybody in the run sends the same - VP8 is what a real round sends
    public const array CODECS = ['VP8', 'H264'];

    public function __construct(
        public string $id,
        public string $meetingId,
        public string $mode,
        public string $codec,
        public bool $detection,
    ) {
    }

    /**
     * What the two pages may know: never the meeting's id
     *
     * @return array{id: string, mode: string, codec: string, detection: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'mode' => $this->mode,
            'codec' => $this->codec,
            'detection' => $this->detection,
        ];
    }
}
