<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The organiser's guide to running competitions on MySpeedPuzzling - one self-contained page with screenshots of a
 * made-up sandbox event (public/organizer-guide/). English only, like the other guides. Fixed content - reads nothing.
 */
final class OrganizerGuideController extends AbstractController
{
    #[Route(path: '/en/organizer-guide', name: 'organizer_guide', methods: ['GET'], defaults: ['_locale' => 'en'])]
    public function __invoke(): Response
    {
        return $this->render('organizer_guide.html.twig');
    }
}
