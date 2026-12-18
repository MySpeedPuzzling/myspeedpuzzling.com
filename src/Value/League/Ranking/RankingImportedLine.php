<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * One readable row of an imported file of points. `day` = `Y-m-d`, `points` in hundredths, `country` an ISO code in
 * lower case, `code` the MySpeedPuzzling code as typed. `occurrence` = which row of this name in this event of the file
 * it is - the second one is a second person.
 */
final readonly class RankingImportedLine
{
    public string $nameKey;

    public function __construct(
        public string $name,
        public string $eventName,
        public string $day,
        public int $points,
        public int $events = 1,
        public null|int $place = null,
        public null|int $fieldSize = null,
        public null|string $note = null,
        public null|string $country = null,
        public null|string $code = null,
        public int $occurrence = 1,
    ) {
        $this->nameKey = ParticipantNameKey::of($name);
    }

    public function occurring(int $occurrence): self
    {
        return clone($this, ['occurrence' => $occurrence]);
    }

    /**
     * What tells whose it is - the player only when the code is one.
     */
    public function evidence(null|string $playerId): RankingEvidence
    {
        return new RankingEvidence(
            key: $this->scope(),
            scope: $this->scope(),
            name: $this->name,
            nameKey: $this->nameKey,
            day: $this->day,
            eventKey: $this->eventKey(),
            playerId: $playerId,
            country: $this->country,
            eventName: $this->eventName,
        );
    }

    public function eventKey(): string
    {
        return self::eventKeyOf($this->eventName, $this->day);
    }

    public static function eventKeyOf(string $eventName, string $day): string
    {
        return 'i:' . sha1(SearchText::fold($eventName) . '|' . $day);
    }

    /**
     * The same in every import of the same list, so the organiser's answer holds.
     */
    public function scope(): string
    {
        return 'i:' . sha1($this->nameKey . '|' . $this->eventKey() . '|' . $this->occurrence);
    }
}
