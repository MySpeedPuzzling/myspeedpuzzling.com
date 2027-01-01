<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * An event's people as the database has them (GetOnlinePeople::directory()), kept for TTL_SECONDS in the shared cache:
 * 150 pages reading at once when somebody joins cost two statements. Raw - only OnlinePeople may read it, it decides
 * what a viewer sees at every read.
 *
 * forget() is called once a change is committed (a new number in a video room, SignalOnlinePeopleChanged), before
 * anybody is told to read again: nobody is given an answer read from the database before the commit after it
 * (SharedAnswers) - a page that reads once after the signal could keep a blocked or private player for good.
 *
 * @phpstan-import-type OnlineDirectory from GetOnlinePeople
 */
final readonly class OnlinePeopleDirectory
{
    // v4: kept as SharedAnswers does - never read an answer of the release before
    public const string KEY_PREFIX = 'online_people.v8.';
    public const string GENERATION_KEY_PREFIX = 'online_people_generation.';
    public const int TTL_SECONDS = 3;

    public function __construct(
        private SharedAnswers $sharedAnswers,
        private GetOnlinePeople $getOnlinePeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return OnlineDirectory
     */
    public function of(string $competitionId): array
    {
        return $this->cached($competitionId)['directory'];
    }

    /**
     * When what of() gives was read from the database (epoch ms, at the latest) - at most TTL_SECONDS ago
     */
    public function builtAtMs(string $competitionId): int
    {
        return $this->cached($competitionId)['builtAtMs'];
    }

    /**
     * @return array{builtAtMs: int, directory: OnlineDirectory}
     */
    private function cached(string $competitionId): array
    {
        return $this->sharedAnswers->get(
            self::KEY_PREFIX . strtolower($competitionId),
            self::TTL_SECONDS,
            [self::generationKey($competitionId)],
            function () use ($competitionId): array {
                // Before the database is read: never newer than it says
                $builtAtMs = RoundClock::milliseconds($this->clock->now());

                return ['builtAtMs' => $builtAtMs, 'directory' => $this->getOnlinePeople->directory($competitionId, $this->clock->now())];
            },
        );
    }

    public function forget(string $competitionId): void
    {
        $this->sharedAnswers->changed(self::generationKey($competitionId));
    }

    /**
     * For an answer made of this one too (SharedAnswers: the lounge)
     */
    public static function generationKey(string $competitionId): string
    {
        return self::GENERATION_KEY_PREFIX . strtolower($competitionId);
    }
}
