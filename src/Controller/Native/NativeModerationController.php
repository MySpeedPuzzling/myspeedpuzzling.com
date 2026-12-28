<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Moderation" in the apps (docs/features/mobile-apps/side-menu.md): the moderators' queues and pages on one page, for
 * admins their tools below. The first line of the menu leads here, so a queue is one Back away from it. In English, like
 * the pages it leads to.
 */
#[IsGranted('PUZZLE_MODERATION_ACCESS')]
final class NativeModerationController extends AbstractController
{
    #[Route(
        path: '/native/{_locale}/moderation',
        name: 'native_moderation',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $response = $this->render('native/moderation.html.twig');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
