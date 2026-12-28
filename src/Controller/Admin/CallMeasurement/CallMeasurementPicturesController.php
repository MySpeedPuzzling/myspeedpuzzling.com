<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\CallMeasurement;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementRuns;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The measuring page of the puzzlers' call, the computer's side: it waits for a phone's run, then sends made-up moving
 * pictures and one host's voice, and watches the phone's camera as a host would
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class CallMeasurementPicturesController extends AbstractController
{
    public function __construct(
        private readonly CallMeasurementSettings $settings,
    ) {
    }

    #[Route(path: '/admin/call/pictures', name: 'admin_call_measurement_pictures', methods: ['GET'])]
    public function __invoke(): Response
    {
        if ($this->settings->isOn() === false) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('admin/call_measurement/pictures.html.twig', [
            'pictures' => CallMeasurementRuns::PICTURES_AT_MOST,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
