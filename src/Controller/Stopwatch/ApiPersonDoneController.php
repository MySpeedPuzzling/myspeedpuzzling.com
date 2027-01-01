<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\MarkStopwatchPersonDone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `{"doneAfterMs": 754000}` = what the owner's phone showed when they tapped that somebody without a clock is done, `null` takes it back
 */
final class ApiPersonDoneController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/people/{personId}/done',
        name: 'api_stopwatch_person_done',
        methods: ['POST'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, string $personId, Request $request): JsonResponse
    {
        /** @var mixed $data */
        $data = json_decode($request->getContent(), true);
        $doneAfterMs = is_array($data) && array_key_exists('doneAfterMs', $data) ? $data['doneAfterMs'] : false;

        if (Uuid::isValid($stopwatchId) === false || ($doneAfterMs !== null && is_int($doneAfterMs) === false)) {
            return new JsonResponse(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        $this->messageBus->dispatch(new MarkStopwatchPersonDone(Uuid::fromString($stopwatchId), $user->getUserIdentifier(), $personId, $doneAfterMs));

        return new JsonResponse(['ok' => true]);
    }
}
