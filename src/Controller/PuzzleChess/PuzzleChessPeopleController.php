<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleChess;

use SpeedPuzzling\Web\Results\PersonToChoose;
use SpeedPuzzling\Web\Services\StopwatchPeopleSuggestions;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Who is offered under the two names of "Puzzle chess": the people of the stopwatch's "Who is solving with you?", by the same rules.
 * Asked for once somebody is about to write a name (puzzle_chess_people_controller.js), so that "Play" never waits for it
 */
final class PuzzleChessPeopleController extends AbstractPuzzleChessGameController
{
    public function __construct(
        readonly private StopwatchPeopleSuggestions $suggestions,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-chess-people',
        name: 'puzzle_chess_people',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $people = $this->suggestions->forPlayer($this->reader()->playerId, [], [])->people;

        return self::unlisted($this->render('puzzle_chess/_people.html.twig', [
            // A game holds the player's id, and that of a hidden player is never printed: they stay a typed name
            'people' => array_values(array_filter($people, static fn (PersonToChoose $person): bool => $person->isHidden === false)),
        ]));
    }
}
