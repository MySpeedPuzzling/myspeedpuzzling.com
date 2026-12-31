<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\CallMeasurement;

use SpeedPuzzling\Web\Query\GetCallMeasurementResults;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\LiveVideo\CallMeasurementSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The saved results of the measuring page, the newest run first, each with its whole text
 */
#[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
final class CallMeasurementResultsController extends AbstractController
{
    public function __construct(
        private readonly CallMeasurementSettings $settings,
        private readonly GetCallMeasurementResults $getCallMeasurementResults,
    ) {
    }

    #[Route(path: '/admin/call/results', name: 'admin_call_measurement_results', methods: ['GET'])]
    public function __invoke(): Response
    {
        if ($this->settings->isOn() === false) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('admin/call_measurement/results.html.twig', [
            'results' => $this->getCallMeasurementResults->newestFirst(),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
