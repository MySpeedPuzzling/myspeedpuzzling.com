<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Services\PageAppearance;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Appearance: automatic, light or dark, for this phone or this browser (docs/features/dark-mode.md "The page"). The one
 * page of the settings that needs no account. The choice itself is kept by ChooseAppearanceController.
 */
final class AppearanceSettingsController extends AbstractController
{
    public function __construct(
        readonly private PageAppearance $pageAppearance,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/vzhled',
            'en' => '/en/appearance',
            'es' => '/es/apariencia',
            'ja' => '/ja/外観',
            'fr' => '/fr/apparence',
            'de' => '/de/darstellung',
        ],
        name: 'settings_appearance',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if (!$this->pageAppearance->isOffered()) {
            throw $this->createNotFoundException();
        }

        return $this->render('settings/appearance.html.twig');
    }
}
