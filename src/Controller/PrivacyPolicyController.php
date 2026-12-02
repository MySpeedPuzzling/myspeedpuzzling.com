<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PrivacyPolicyController extends AbstractController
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
            'cs' => '/zasady-ochrany-osobnich-udaju',
            'en' => '/en/privacy-policy',
            'es' => '/es/politica-privacidad',
            'ja' => '/ja/プライバシー',
            'fr' => '/fr/politique-confidentialite',
            'de' => '/de/datenschutz',
        ],
        name: 'privacy_policy',
    )]
    public function __invoke(Request $request): Response
    {
        return $this->render('privacy-policy.html.twig', [
            'legal_texts_v2' => $this->legalTextsV2,
        ]);
    }
}
