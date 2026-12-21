<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Exceptions\OnlineVenuePasscodeInvalid;
use SpeedPuzzling\Web\Exceptions\OnlineVenueSlugInvalid;
use SpeedPuzzling\Web\Exceptions\OnlineVenueSlugTaken;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\ForgetOnlineVenueDevices;
use SpeedPuzzling\Web\Message\RenewOnlineVenueDoorKey;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenuePasscodes;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorPreset;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organisation's online venue for its team and admins (ORGANIZATION_EDIT, docs/features/online-competitions/
 * venue.md §3): turn it on (SetUpOnlineVenue - closed, an address and a passcode made up), open or close it, change its
 * address and passcode (both work at once), the address to share with its QR code (NameTagQrCode, like the personal
 * links), the lasting results link, and the events it checks people in to now and next - each with its attendance view.
 * Nothing exists until "Turn on". POST `action` = setup | open | close | save | new_passcode | door (the door card:
 * preset + switches, `door[...]`) | new_qr ("Make a new QR code") | forget_devices; always a 303 back here, but a
 * refused save, which shows the form again with the mistake (422). The door's QR code carries its key (VenueDoorKeys):
 * drawn fresh (`svgNotKept()`), never kept in a cache.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueSettingsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly OrganizationRepository $organizationRepository,
        private readonly OnlineVenueRepository $venueRepository,
        private readonly GetVenueEvents $getVenueEvents,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly NameTagQrCode $qrCode,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly VenueDoorKeys $doorKeys,
        private readonly VenueDoor $door,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-misto-organizace/{organizationId}',
            'en' => '/en/organization-online-venue/{organizationId}',
            'es' => '/es/organization-online-venue/{organizationId}',
            'ja' => '/ja/organization-online-venue/{organizationId}',
            'fr' => '/fr/organization-online-venue/{organizationId}',
            'de' => '/de/organization-online-venue/{organizationId}',
        ],
        name: 'online_venue_settings',
        requirements: ['organizationId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $organizationId): Response
    {
        $this->denyAccessUnlessGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $organizationId);
        $organization = $this->organizationRepository->get($organizationId);
        $organizationId = $organization->id->toString();
        $pageUrl = $this->generateUrl('online_venue_settings', ['organizationId' => $organizationId]);
        $errors = [];
        $values = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                $this->addFlash('warning', $this->translator->trans('online_venue.settings.flash.expired'));

                return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            }

            $venue = $this->venueRepository->findOfOrganization($organizationId);
            $action = $request->request->getString('action');

            if ($action === 'setup') {
                $this->messageBus->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), $organizationId));
                $this->addFlash('success', $this->translator->trans('online_venue.settings.flash.set_up'));

                return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            }

            if ($venue !== null && ($action === 'open' || $action === 'close')) {
                $this->messageBus->dispatch(new ChangeOnlineVenueOpening($organizationId, $action === 'open'));
                $this->addFlash('success', $this->translator->trans('online_venue.settings.flash.' . $action));

                return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            }

            // The door (venue.md §3 "As built: the door"): its switches, a new QR code, forget every remembered device
            if ($venue !== null && in_array($action, ['door', 'new_qr', 'forget_devices'], true)) {
                $this->messageBus->dispatch(match ($action) {
                    'door' => new ChangeOnlineVenueDoor($organizationId, VenueDoorPolicy::fromForm($request->request->all('door'))),
                    'new_qr' => new RenewOnlineVenueDoorKey($organizationId),
                    default => new ForgetOnlineVenueDevices($organizationId),
                });
                $this->addFlash('success', $this->translator->trans('online_venue.settings.flash.' . $action));

                return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
            }

            if ($venue !== null && ($action === 'save' || $action === 'new_passcode')) {
                $values = [
                    'slug' => $action === 'save' ? $request->request->getString('slug') : $venue->slug,
                    'passcode' => $action === 'save' ? $request->request->getString('passcode') : OnlineVenuePasscodes::generate(),
                ];

                try {
                    $this->messageBus->dispatch(new UpdateOnlineVenue($organizationId, $values['slug'], $values['passcode']));
                    $this->addFlash('success', $this->translator->trans('online_venue.settings.flash.' . ($action === 'save' ? 'saved' : 'new_passcode')));

                    return $this->redirect($pageUrl, Response::HTTP_SEE_OTHER);
                } catch (HandlerFailedException $failed) {
                    $errors = match (true) {
                        $failed->getPrevious() instanceof OnlineVenueSlugInvalid => ['slug' => 'online_venue.settings.error.slug_invalid'],
                        $failed->getPrevious() instanceof OnlineVenueSlugTaken => ['slug' => 'online_venue.settings.error.slug_taken'],
                        $failed->getPrevious() instanceof OnlineVenuePasscodeInvalid => ['passcode' => 'online_venue.settings.error.passcode_invalid'],
                        default => throw $failed,
                    };
                }
            }
        }

        $venue = $this->venueRepository->findOfOrganization($organizationId);
        $address = $venue !== null ? $this->generateUrl('online_venue_link', ['slug' => $venue->slug], UrlGeneratorInterface::ABSOLUTE_URL) : null;
        $events = $venue !== null ? $this->getVenueEvents->ofOrganization($organizationId, $this->clock->now()) : ['open' => [], 'next' => null];

        $door = $venue?->door();
        // The QR code that stands for the passcode - only while a door in use lets it (the venue's or an event's own)
        $doorAddress = $venue !== null && $this->door->qrCountsSomewhere($venue, $this->clock->now())
            ? $this->doorKeys->addressWithKey($venue, (string) $address)
            : null;

        $response = $this->render('online_venue/settings.html.twig', [
            'organization' => $organization,
            'venue' => $venue,
            'door' => $door,
            'door_presets' => VenueDoorPreset::offered(),
            'door_address' => $doorAddress,
            'door_qr' => $doorAddress !== null ? $this->qrCode->svgNotKept($doorAddress) : null,
            'remember_days' => VenueDoorPolicy::REMEMBER_DAYS,
            'address' => $address,
            'address_short' => $address !== null ? (string) preg_replace('#^https?://#', '', $address) : null,
            'qr' => $address !== null ? $this->qrCode->svg($address) : null,
            'results_url' => $venue !== null ? $this->generateUrl('online_venue_results', ['slug' => $venue->slug], UrlGeneratorInterface::ABSOLUTE_URL) : null,
            'events' => $events,
            'next_round' => $events['next'] !== null ? $this->competitionRoundRepository->get($events['next']->firstRoundId) : null,
            'values' => $values ?? ['slug' => $venue->slug ?? '', 'passcode' => $venue->passcode ?? ''],
            'errors' => $errors,
            'slug_min' => OnlineVenue::SLUG_MIN_LENGTH,
            'slug_max' => OnlineVenue::SLUG_MAX_LENGTH,
            'passcode_max' => OnlineVenue::PASSCODE_MAX_LENGTH,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ], $errors !== [] ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
