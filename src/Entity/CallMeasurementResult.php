<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\CallMeasurementWarmth;

/**
 * What one run of the call's measuring page found out (docs/features/feature_flags.md "ONLINE_CALL_MEASUREMENT"), sent by
 * the phone when the run is over and read by admins only. One row per run (`runId`): sent again, it takes over what was
 * typed after the end - the battery, the warmth. Numbers and the browser's name only; nothing of the camera is kept, and
 * not who measured.
 *
 * Goes with the measuring page once the limits of the call are settled.
 */
#[Entity]
class CallMeasurementResult
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // CallMeasurementRun::$id
        #[Immutable]
        #[Column(length: 12, unique: true)]
        public string $runId,
        // short | long | quick (CallMeasurementRun::MODES)
        #[Immutable]
        #[Column(length: 16)]
        public string $mode,
        // CallMeasurementRun::CODECS
        #[Immutable]
        #[Column(length: 8)]
        public string $codec,
        // The hands-up detection was on
        #[Immutable]
        #[Column]
        public bool $detection,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $startedAt,
        // How long was measured: less than the whole run when it was cut short
        #[Column]
        public int $durationSeconds,
        // The whole result as the page shows it (resultText() of assets/online/call_measurement.js)
        #[Column(type: Types::TEXT)]
        public string $text,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $savedAt,
        // As typed on the phone ("the cheap Android") - null when nothing was typed
        #[Column(length: 100, nullable: true)]
        public null|string $phoneName = null,
        // In %: told by the browser, else typed; null = neither
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $batteryBefore = null,
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $batteryAfter = null,
        #[Column(length: 8, nullable: true, enumType: CallMeasurementWarmth::class)]
        public null|CallMeasurementWarmth $warmth = null,
    ) {
    }
}
