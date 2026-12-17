<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use Nette\Utils\Json;
use Nette\Utils\JsonException;
use SpeedPuzzling\Web\Message\ReorderCollections;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The order of the owner's collections on their library page (library_order_controller.js): POST JSON
 * `{"order": ["main", collectionId, …]}` with the `X-CSRF-Token` header - every collection the page shows. 204, or an
 * error the page answers by putting the rows back. Free for everybody.
 */
final class ReorderCollectionsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'collections_order';

    /** Far above what anybody has; a longer list is not from our page */
    private const int MAX_LENGTH = 5000;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/collections-order',
        name: 'reorder_collections',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->headers->get('X-CSRF-Token')) === false) {
            throw $this->createAccessDeniedException();
        }

        try {
            $payload = Json::decode($request->getContent(), forceArrays: true);
        } catch (JsonException) {
            throw new BadRequestHttpException();
        }

        $order = is_array($payload) ? $payload['order'] ?? null : null;

        if (!is_array($order) || $order === [] || count($order) > self::MAX_LENGTH) {
            throw new BadRequestHttpException();
        }

        $this->messageBus->dispatch(new ReorderCollections($profile->playerId, array_values(array_filter($order, is_string(...)))));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
