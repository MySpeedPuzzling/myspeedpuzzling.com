<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\EventSubscriber\MercureSubscribeCookieListener;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Query\GetSharedStopwatch;
use SpeedPuzzling\Web\Services\SharedStopwatchAnswer;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use SpeedPuzzling\Web\Value\StopwatchTapOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Start, Stop or Continue on a clock several phones share:
 * `{"id": "…", "on": "…", "action": "stop", "atMs": 1767225600000, "shownTotalMs": 3600000}`. `id` is made by the phone, `on` is the last
 * tap it knew of (null: none), `agoMs` in the place of `atMs` as long as it has never heard the server's clock.
 *
 * A tap that does not count is a 200 too: nothing is wrong, and the phone goes by the clock of the answer
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ApiStopwatchTapController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly GetSharedStopwatch $getSharedStopwatch,
        private readonly SharedStopwatchAnswer $answer,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/taps',
        name: 'api_stopwatch_tap',
        defaults: [MercureSubscribeCookieListener::PAGE_KEEPS_ITS_COOKIE => true],
        methods: ['POST'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, Request $request): JsonResponse
    {
        $userId = $user->getUserIdentifier();
        $message = Uuid::isValid($stopwatchId) ? self::messageOf($stopwatchId, $userId, $request) : null;

        if ($message === null) {
            // What is wrong with it is said only to who is in the stopwatch
            return $this->getSharedStopwatch->state($stopwatchId, $userId) === null
                ? $this->answer->notThere()
                : $this->answer->privately(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        try {
            $outcome = $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult();
        } catch (StopwatchNotFound) {
            return $this->answer->notThere();
        }

        assert($outcome instanceof StopwatchTapOutcome);
        $state = $this->getSharedStopwatch->state($stopwatchId, $userId);

        // Taken out in this very moment
        return $state === null ? $this->answer->notThere() : $this->answer->privately(['ok' => true, 'outcome' => $outcome->value, 'clock' => $this->answer->clock($state)]);
    }

    private static function messageOf(string $stopwatchId, string $userId, Request $request): null|TapSharedStopwatch
    {
        /** @var mixed $data */
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];
        $id = $data['id'] ?? null;
        $on = $data['on'] ?? null;
        $action = is_string($data['action'] ?? null) ? StopwatchTapAction::tryFrom($data['action']) : null;
        $atMs = $data['atMs'] ?? null;
        $agoMs = $data['agoMs'] ?? null;
        $shownTotalMs = $data['shownTotalMs'] ?? null;

        if (
            $action === null
            || is_string($id) === false
            || Uuid::isValid($id) === false
            || ($on !== null && (is_string($on) === false || Uuid::isValid($on) === false))
            || ($atMs === null ? self::isCount($agoMs) === false : self::isCount($atMs) === false)
            || ($shownTotalMs !== null && self::isCount($shownTotalMs) === false)
        ) {
            return null;
        }

        return new TapSharedStopwatch(
            stopwatchId: Uuid::fromString($stopwatchId),
            userId: $userId,
            tapId: Uuid::fromString($id),
            madeOn: $on !== null ? Uuid::fromString($on) : null,
            action: $action,
            atMs: $atMs,
            agoMs: $atMs === null ? $agoMs : 0,
            shownTotalMs: $shownTotalMs,
        );
    }

    /**
     * @phpstan-assert-if-true int<0, max> $value
     */
    private static function isCount(mixed $value): bool
    {
        // Up to the year 9999: a date has to come of it
        return is_int($value) && $value >= 0 && $value < 253_402_300_800_000;
    }
}
