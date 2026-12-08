<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Message\ReorderOfficialEventPhotos;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The team drops an Official photo at another place (assets/controllers/event_photos_order_controller.js,
 * docs/features/galleries.md §4.2): JSON `{"order": [photo ids of the page, in their new order]}` with the page's token
 * as the `X-CSRF-Token` header. 204 when arranged - the script then keeps what the player sees; anything else and the
 * script puts the photos back. Anybody but the team (and every request with event photos off): not found.
 */
final class ReorderOfficialPhotosController extends AbstractController
{
    public const int MAX_IDS = 100;

    public function __construct(
        readonly private EventPhotosFeature $eventPhotosFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/{competitionId}/poradi',
            'en' => '/en/event-photos/{competitionId}/order',
            'es' => '/es/event-photos/{competitionId}/order',
            'ja' => '/ja/event-photos/{competitionId}/order',
            'fr' => '/fr/event-photos/{competitionId}/order',
            'de' => '/de/event-photos/{competitionId}/order',
        ],
        name: 'event_photos_order',
        requirements: ['competitionId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $profile = $this->eventPhotosFeature->isEnabled() ? $this->retrieveLoggedUserProfile->getProfile() : null;

        if ($profile === null || $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(AbstractEventResultPhotosVisibilityController::csrfTokenId($competitionId), (string) $request->headers->get('X-CSRF-Token', '')) === false) {
            return new JsonResponse(['error' => 'expired'], Response::HTTP_FORBIDDEN);
        }

        try {
            /** @var mixed $body */
            $body = json_decode($request->getContent(), true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $body = null;
        }

        $order = is_array($body) && is_array($body['order'] ?? null) ? $body['order'] : null;

        if ($order === null || count($order) > self::MAX_IDS) {
            return new JsonResponse(['error' => 'invalid'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $order = array_values(array_filter($order, static fn (mixed $id): bool => is_string($id)));

        $this->messageBus->dispatch(new ReorderOfficialEventPhotos($competitionId, $profile->playerId, $order));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
