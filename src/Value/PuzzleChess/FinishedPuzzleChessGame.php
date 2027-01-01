<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameRefused;
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * What the page sends to keep a game: the game as it lies on the phone. Everything that can be said without the database is checked here
 */
readonly final class FinishedPuzzleChessGame
{
    public const int MAX_BYTES = 500_000;
    /** As in the add form, so that the pair or team always fits into a result */
    public const int MAX_PEOPLE = 15;

    /**
     * @param array{non-empty-list<PuzzleChessSeat>, non-empty-list<PuzzleChessSeat>} $sides
     */
    private function __construct(
        public UuidInterface $id,
        public null|string $puzzleId,
        public array $sides,
        public PuzzleChessRecord $record,
    ) {
    }

    /**
     * @throws PuzzleChessGameRefused
     */
    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new PuzzleChessGameRefused('size');
        }

        $game = json_decode($json, true);

        if (is_array($game) === false || is_string($game['id'] ?? null) === false || Uuid::isValid($game['id']) === false) {
            throw new PuzzleChessGameRefused('id');
        }

        $sides = $game['sides'] ?? null;

        if (is_array($sides) === false || array_is_list($sides) === false || count($sides) !== 2 || is_array($sides[0]) === false || is_array($sides[1]) === false) {
            throw new PuzzleChessGameRefused('sides');
        }

        $record = PuzzleChessRecord::ofFinishedGame($game['v'] ?? null, $sides[0]['limitMs'] ?? null, $sides[1]['limitMs'] ?? null, $game['entries'] ?? null);

        if (($game['startedAtMs'] ?? null) !== $record->startedAtMs()) {
            throw new PuzzleChessGameRefused('started');
        }

        $people = [self::people($sides[0]['people'] ?? null), self::people($sides[1]['people'] ?? null)];
        $playerIds = array_filter(array_column([...$people[0], ...$people[1]], 'playerId'));

        if (count($people[0]) + count($people[1]) > self::MAX_PEOPLE || count(array_unique($playerIds)) !== count($playerIds)) {
            throw new PuzzleChessGameRefused('people');
        }

        $puzzleId = $game['puzzleId'] ?? null;

        return new self(Uuid::fromString(strtolower($game['id'])), is_string($puzzleId) ? strtolower($puzzleId) : null, $people, $record);
    }

    /**
     * @return non-empty-list<PuzzleChessSeat>
     */
    private static function people(mixed $people): array
    {
        if (is_array($people) === false || array_is_list($people) === false) {
            throw new PuzzleChessGameRefused('people');
        }

        $seats = [];

        foreach ($people as $person) {
            $playerId = is_array($person) ? $person['playerId'] ?? null : false;
            $name = is_array($person) ? $person['name'] ?? '' : false;

            if (is_string($name) === false || ($playerId !== null && (is_string($playerId) === false || Uuid::isValid($playerId) === false))) {
                throw new PuzzleChessGameRefused('person');
            }

            $seats[] = new PuzzleChessSeat($playerId !== null ? strtolower($playerId) : null, self::name($name));
        }

        // "Play" needs no names. Refused here, such a game would wait on the phone for ever
        return $seats === [] ? [new PuzzleChessSeat(null, null)] : $seats;
    }

    private static function name(string $name): null|string
    {
        // Postgres refuses a null character in a text
        $name = mb_substr(trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $name)), 0, TeamComposition::LONGEST_GUEST_NAME);

        return $name === '' ? null : $name;
    }
}
