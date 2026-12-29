<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\CallMeasurement;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineDetectorAssets;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The measuring page of the puzzlers' call, the filming phone's side: a short address to type and one button
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class CallMeasurementPhoneController extends AbstractController
{
    public function __construct(
        private readonly CallMeasurementSettings $settings,
        private readonly OnlineDetectorAssets $onlineDetectorAssets,
    ) {
    }

    #[Route(path: '/admin/call', name: 'admin_call_measurement', methods: ['GET'])]
    public function __invoke(): Response
    {
        if ($this->settings->isOn() === false) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('admin/call_measurement/phone.html.twig', [
            'detector_assets' => $this->onlineDetectorAssets->urls(),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
