<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The story's address without a language - one link for everybody (the App Store's in-app event, a post): sends on to
 * the story in the visitor's language. It decides nothing itself - the story's own gate (PuzzledFeature) answers there.
 */
final class PuzzledStoryLinkController extends AbstractController
{
    public function __construct(
        private readonly PreferredLocale $preferredLocale,
    ) {
    }

    #[Route(path: '/puzzled/2026', name: 'puzzled_story_link', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $response = $this->redirectToRoute('puzzled_story', ['_locale' => $this->preferredLocale->of($request)]);
        // The language depends on who asks
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
