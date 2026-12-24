<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\AnnouncementModals\ResolveAnnouncementModal;
use SpeedPuzzling\Web\Value\AnnouncementModal;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A page that settled in front of the player asks for its announcement modal (docs/features/announcement-modals.md,
 * announcement_modal_controller.js). The answer is the modal itself for the one request that won the player's one time,
 * 204 for everybody else.
 */
final class ClaimAnnouncementModalController extends AbstractController
{
    public function __construct(
        readonly private ResolveAnnouncementModal $resolveAnnouncementModal,
    ) {
    }

    #[Route(
        path: '/-/announcement-modal/{_locale}/{modal}',
        name: 'claim_announcement_modal',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja', 'modal' => '[a-z0-9_]+'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, AnnouncementModal $modal): Response
    {
        if ($this->resolveAnnouncementModal->isOffered($modal) === false) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        // Rendered before the claim: a template that fails must not use the one time up
        $response = $this->render($modal->template(), [
            'announcement' => $modal,
            'page' => ReturnUrl::tryFrom((string) $request->request->get('page'))?->path,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $this->resolveAnnouncementModal->claim($modal) ? $response : new Response('', Response::HTTP_NO_CONTENT);
    }
}
