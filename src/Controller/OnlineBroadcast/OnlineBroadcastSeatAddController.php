<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\AddBroadcastSeat;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastHostView;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add a commentator" on the director page (AddBroadcastSeat, venue-parts.md §3 "As built: B" B3): `{day, host}` = one
 * of the event's hosts (their own seat, opened from their Broadcast tab) or `{day, label}` = a seat by link - its
 * address is in this answer only (`seatUrl`), never again: the stored hash cannot give it back. Answers the director's
 * state; refusals 409 with the reason.
 */
final class OnlineBroadcastSeatAddController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly MessageBusInterface $messageBus,
        private readonly BroadcastHostView $view,
        private readonly StageSignal $signal,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/pridat-komentatora',
            'en' => '/en/online-competitions/{competitionId}/broadcast/add-seat',
            'es' => '/es/online-competitions/{competitionId}/broadcast/add-seat',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/add-seat',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/add-seat',
            'de' => '/de/online-competitions/{competitionId}/broadcast/add-seat',
        ],
        name: 'online_broadcast_seat_add',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $competitionId = strtolower($competitionId);
        $day = $this->stageDays->ofScope($competitionId, is_string($body['day'] ?? null) ? $body['day'] : '');
        $host = is_string($body['host'] ?? null) && Uuid::isValid($body['host']) ? strtolower($body['host']) : null;
        $label = is_string($body['label'] ?? null) ? $body['label'] : null;

        if ($day === null || ($host === null && $label === null)) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $link = $host === null ? BroadcastLinkToken::generate() : null;

        try {
            $this->messageBus->dispatch(new AddBroadcastSeat(
                Uuid::uuid7()->toString(),
                $competitionId,
                $day->scope,
                $playerId,
                $host,
                $label,
                $link?->hash,
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return self::noStore(OfficialResultsApi::json([
                    'error' => $previous->refusal->value,
                    'message' => $this->translator->trans($previous->refusal->translationKey()),
                ], JsonResponse::HTTP_CONFLICT));
            }

            throw $failed;
        }

        $this->signal->broadcastChanged($day);
        $body = OfficialResultsApi::bodyOrEmpty($request);
        $lang = is_string($body['lang'] ?? null) && in_array($body['lang'], OnlineProgramController::LOCALES, true) ? $body['lang'] : $request->getLocale();

        return self::noStore(OfficialResultsApi::json([
            'state' => $this->view->of($day, $this->stageDays->allOf($competitionId), $playerId),
            'seatUrl' => $link === null ? null : $this->generateUrl('online_broadcast_seat', ['token' => $link->token, 'lang' => $lang], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));
    }

    private static function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
