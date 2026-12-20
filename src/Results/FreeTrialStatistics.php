<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

readonly final class FreeTrialStatistics
{
    public const string WEB = 'web';
    public const string APP_STORE = 'app_store';
    public const string GOOGLE_PLAY = 'google_play';

    public function __construct(
        public FreeTrialCounts $total,
        /** @var array<self::WEB|self::APP_STORE|self::GOOGLE_PLAY, FreeTrialCounts> always all three, in this order */
        public array $byPlatform,
        /** @var array<string, FreeTrialCounts> web trials by FreeTrialSource value ('unknown' = none stored), most started first */
        public array $webByPlace,
        /** @var array<string, FreeTrialCounts> 'YYYY-MM' (UTC) of the trial's start => counts, newest month first */
        public array $byMonth,
        /** Players with no membership row - everybody who could still start a trial */
        public int $eligiblePlayers,
        /** @var array<string, DateTimeImmutable> platform => its first trial */
        public array $firstStartedAt,
    ) {
    }
}
