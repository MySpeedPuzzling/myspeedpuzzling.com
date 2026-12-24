<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Results\BroadcastSeatContext;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatAccess;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * A commentator seat's page (venue-parts.md §3 "As built: B" B3): the program as OBS shows it, with the seat's own camera
 * and microphone - "Join the broadcast", Mute, Camera, Leave; the microphone stays muted while the director has the seat
 * off air. Standalone like the program page (no site chrome, no Turbo, no service worker). Two doors
 * (BroadcastSeatAccess): a link's (`/broadcast-seat/{token}?lang=`, no account) and a host's own seat under the event's
 * address (signed in, the host's rights). A seat that does not open: the same 404 page "This commentator link no longer
 * works" for every case.
 */
final class OnlineBroadcastSeatController extends AbstractController
{
    public function __construct(
        private readonly BroadcastSeatAccess $access,
        private readonly ProgramApi $programApi,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[Route(path: '/broadcast-seat/{token}', name: 'online_broadcast_seat', methods: ['GET'])]
    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/komentator',
            'en' => '/en/online-competitions/{competitionId}/broadcast/seat',
            'es' => '/es/online-competitions/{competitionId}/broadcast/seat',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/seat',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/seat',
            'de' => '/de/online-competitions/{competitionId}/broadcast/seat',
        ],
        name: 'online_broadcast_host_seat',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, null|string $token = null, null|string $competitionId = null): Response
    {
        $day = $request->query->getString('day');
        $query = $day === '' ? [] : ['day' => $day];

        if ($token !== null) {
            $refused = $this->programApi->refusal($token);

            if ($refused !== null) {
                return $refused;
            }

            $locale = in_array($request->query->getString('lang'), OnlineProgramController::LOCALES, true) ? $request->query->getString('lang') : 'en';
            $request->setLocale($locale);
            // The translator too: it took the request's language before this controller ran
            $this->localeSwitcher->setLocale($locale);
            $context = $this->access->byToken($token);
            $urls = $context === null ? [] : [
                'state' => $this->generateUrl('online_broadcast_seat_state', ['token' => $token]),
                'people' => $this->generateUrl('online_broadcast_seat_people', ['token' => $token]),
                'key' => $this->generateUrl('online_broadcast_seat_key', ['token' => $token]),
            ];

            return $this->page($context, $locale, $urls, csrf: false);
        }

        $competitionId = strtolower((string) $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $context = $profile === null ? null : $this->access->ofHost($competitionId, $profile->playerId, $day);
        $params = ['competitionId' => $competitionId, ...$query];
        $urls = [
            'state' => $this->generateUrl('online_broadcast_host_seat_state', $params),
            'people' => $this->generateUrl('online_broadcast_host_seat_people', $params),
            'key' => $this->generateUrl('online_broadcast_host_seat_key', $params),
        ];

        return $this->page($context, $request->getLocale(), $urls, csrf: true);
    }

    /**
     * @param array<string, string> $urls
     */
    private function page(null|BroadcastSeatContext $context, string $locale, array $urls, bool $csrf): Response
    {
        if ($context === null) {
            return ProgramApi::private($this->render('online_broadcast_seat/gone.html.twig', ['locale' => $locale], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        return ProgramApi::private($this->render('online_broadcast_seat/page.html.twig', [
            'locale' => $locale,
            'competition_name' => $context->program->competition->name,
            'label' => $context->seat->label,
            'video' => $this->liveVideoSettings->isAvailable(),
            'urls' => $urls,
            'csrf' => $csrf,
            'topics' => [
                StageSignal::hostsTopic($context->program->competitionId()),
                ...array_map(static fn (string $roundId): string => OfficialResultsSubscription::stopwatchTopic($roundId), $context->program->day->roundIds()),
            ],
        ]));
    }
}
