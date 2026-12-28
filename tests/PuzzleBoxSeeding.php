<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreatePuzzleBox;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Boxes for tests, through the message a moderator's answer sends - never in the shared fixtures, whose puzzles carry
 * query budgets and canaries.
 */
final class PuzzleBoxSeeding
{
    /**
     * @param list<string|PuzzleBoxPlace> $puzzles
     * @param null|list<null|string> $eans
     */
    public static function box(MessageBusInterface $messageBus, array $puzzles, string $name = 'Happy Days', null|array $eans = null, null|int $puzzlesCount = null, PuzzleNames $alternativeNames = new PuzzleNames()): string
    {
        $boxId = Uuid::uuid7();
        $messageBus->dispatch(new CreatePuzzleBox(
            boxId: $boxId,
            moderatorId: PlayerFixture::PLAYER_ADMIN,
            name: $name,
            places: array_map(static fn (string|PuzzleBoxPlace $puzzle): PuzzleBoxPlace => is_string($puzzle) ? new PuzzleBoxPlace($puzzle) : $puzzle, $puzzles),
            puzzlesCount: $puzzlesCount,
            eans: $eans,
            alternativeNames: $alternativeNames,
        ));

        return $boxId->toString();
    }
}
