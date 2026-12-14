<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class AppRetention
{
    public const array DAYS = [1, 7, 30];

    /**
     * @param array<int, array{of: int, kept: int}> $kept days => of the players that long in the app, still coming back
     */
    public function __construct(
        /** `ios` or `android` */
        public string $platform,
        /** AppUserType or `unknown` */
        public string $type,
        public int $players,
        public array $kept,
    ) {
    }

    public function percent(int $days): null|int
    {
        $kept = $this->kept[$days] ?? null;

        return $kept === null || $kept['of'] === 0 ? null : (int) round($kept['kept'] / $kept['of'] * 100);
    }
}
