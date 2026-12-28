<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TermsOfServiceController extends AbstractController
{
    public function __construct(
        // The drafts (*_v2 texts: the apps, the minimum age, the community rules) wait for Jan's approval -
        // docs/features/feature_flags.md "LEGAL_TEXTS_V2"
        #[Autowire(param: 'legalTextsV2')]
        private readonly bool $legalTextsV2,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/obchodni-podminky',
            'en' => '/en/terms-of-service',
            'es' => '/es/terminos-servicio',
            'ja' => '/ja/利用規約',
            'fr' => '/fr/conditions-service',
            'de' => '/de/nutzungsbedingungen',
        ],
        name: 'terms_of_service',
    )]
    public function __invoke(Request $request): Response
    {
        $response = $this->render('terms-of-service.html.twig', [
            'legal_texts_v2' => $this->legalTextsV2,
        ]);
        // The window over a sign-up in the apps is another answer (_legal_window.html.twig)
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
