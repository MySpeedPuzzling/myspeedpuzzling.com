<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueQrFile;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The QR code of the organisation's online venue as a file for a label (OnlineVenueQrFile, docs/features/online-competitions/
 * venue.md §3) - from its settings page, for its team (ORGANIZATION_EDIT).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueQrController extends AbstractController
{
    public function __construct(
        private readonly OnlineVenueRepository $venueRepository,
        private readonly OnlineVenueQrFile $qrFile,
        private readonly VenueDoorKeys $doorKeys,
        private readonly VenueDoor $door,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-misto-organizace/{organizationId}/qr.{format}',
            'en' => '/en/organization-online-venue/{organizationId}/qr.{format}',
            'es' => '/es/organization-online-venue/{organizationId}/qr.{format}',
            'ja' => '/ja/organization-online-venue/{organizationId}/qr.{format}',
            'fr' => '/fr/organization-online-venue/{organizationId}/qr.{format}',
            'de' => '/de/organization-online-venue/{organizationId}/qr.{format}',
        ],
        name: 'online_venue_qr',
        requirements: ['organizationId' => FirstTryConflictsController::ID_REQUIREMENT, 'format' => 'png|svg'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $organizationId, string $format): Response
    {
        $this->denyAccessUnlessGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $organizationId);
        $venue = $this->venueRepository->findOfOrganization($organizationId) ?? throw $this->createNotFoundException();
        $address = $this->generateUrl('online_venue_link', ['slug' => $venue->slug], UrlGeneratorInterface::ABSOLUTE_URL);
        // ?door=1: the code that stands for the passcode, with the door key - only while the door lets it
        $withKey = $request->query->getBoolean('door');

        if ($withKey) {
            $this->door->qrCountsSomewhere($venue, $this->clock->now()) || throw $this->createNotFoundException();
            $address = $this->doorKeys->addressWithKey($venue, $address);
        }

        return new Response($format === 'png' ? $this->qrFile->png($address) : $this->qrFile->svg($address), headers: [
            'Content-Type' => $format === 'png' ? 'image/png' : 'image/svg+xml',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'play-' . $venue->slug . ($withKey ? '-door' : '') . '.' . $format),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
