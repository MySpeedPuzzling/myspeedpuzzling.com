<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PuzzleChessGameIdTaken;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameRefused;
use SpeedPuzzling\Web\Message\SavePuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessSaveOutcome;
use SpeedPuzzling\Web\Services\PuzzleChessFeature;
use SpeedPuzzling\Web\Value\PuzzleChess\FinishedPuzzleChessGame;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Keeps a finished game of puzzle chess (docs/features/puzzle-chess.md "The saved game"). The body is the game as it lies on the phone,
 * and it lies there until this says yes. 422: it can never be kept as it is. 409: the id is taken. 429 and a way to the sign-in: later
 */
final class SavePuzzleChessGameController extends AbstractController
{
    public function __construct(
        readonly private PuzzleChessFeature $puzzleChessFeature,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $puzzleChessSaveLimiter,
    ) {
    }

    #[Route(
        path: '/api/puzzle-chess',
        name: 'api_puzzle_chess_save',
        methods: ['POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] null|UserInterface $user): JsonResponse
    {
        // Before the question who it is: switched off, the address is not there for anybody
        if (!$this->puzzleChessFeature->isOn()) {
            throw $this->createNotFoundException();
        }

        if ($user === null) {
            throw $this->createAccessDeniedException();
        }

        if ($this->puzzleChessSaveLimiter->create($user->getUserIdentifier())->consume()->isAccepted() === false) {
            return new JsonResponse(['ok' => false], Response::HTTP_TOO_MANY_REQUESTS);
        }

        try {
            $outcome = $this->messageBus
                ->dispatch(new SavePuzzleChessGame($user->getUserIdentifier(), FinishedPuzzleChessGame::fromJson($request->getContent())))
                ->last(HandledStamp::class)?->getResult();
        } catch (PuzzleChessGameRefused $refused) {
            return self::refused($refused);
        } catch (HandlerFailedException $exception) {
            $reason = $exception->getPrevious();

            return match (true) {
                $reason instanceof PuzzleChessGameRefused => self::refused($reason),
                $reason instanceof PuzzleChessGameIdTaken => new JsonResponse(['ok' => false], Response::HTTP_CONFLICT),
                default => throw $exception,
            };
        }

        return new JsonResponse(['ok' => true, 'puzzleLeftOut' => $outcome instanceof PuzzleChessSaveOutcome && $outcome->isPuzzleLeftOut]);
    }

    private static function refused(PuzzleChessGameRefused $refused): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'reason' => $refused->reason], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
