<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ChangeEventVenueDoor;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorPreset;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An event's own online venue door (docs/features/online-competitions/venue.md §3 "As built: the door"), linked from its
 * Online timing page: "Same as the venue" (null) or a door of its own. Who may: the organisation's team
 * (ORGANIZATION_EDIT) - the same people as for the venue's door, so an event's hosts never open a door wider than the
 * organisation set it. 404 without a venue. POST = ChangeEventVenueDoor, 303 back to Online timing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineEventDoorController extends AbstractController
{
    // The stateless id the venue's settings use too (config/packages/csrf.php)
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OnlineVenueRepository $venueRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vstup',
            'en' => '/en/online-competitions/{competitionId}/door',
            'es' => '/es/online-competitions/{competitionId}/door',
            'ja' => '/ja/online-competitions/{competitionId}/door',
            'fr' => '/fr/online-competitions/{competitionId}/door',
            'de' => '/de/online-competitions/{competitionId}/door',
        ],
        name: 'online_event_door',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $organization = $competition->organization ?? $competition->series->organization ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $organization->id->toString());
        $venue = $this->venueRepository->findOfOrganization($organization->id->toString()) ?? throw $this->createNotFoundException();
        $competitionId = $competition->id->toString();
        $backUrl = $this->generateUrl('online_links', ['competitionId' => $competitionId]);

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
                $form = $request->request->all('door');
                $door = ($form['preset'] ?? null) === 'venue' ? null : VenueDoorPolicy::fromForm($form);
                $this->messageBus->dispatch(new ChangeEventVenueDoor($competitionId, $door));
                $this->addFlash('success', $this->translator->trans('online_venue.door_settings.flash_event'));
            } else {
                $this->addFlash('warning', $this->translator->trans('online_venue.settings.flash.expired'));
            }

            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('online_venue/event_door.html.twig', [
            'competition' => $competition,
            'venue' => $venue,
            'door' => $venue->doorOf($competition),
            'venue_door' => $venue->door(),
            'own' => $competition->onlineDoor() !== null,
            'presets' => VenueDoorPreset::offered(),
            'remember_days' => VenueDoorPolicy::REMEMBER_DAYS,
            'back_url' => $backUrl,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
