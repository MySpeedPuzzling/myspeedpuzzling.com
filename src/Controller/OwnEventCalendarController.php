<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Services\Calendar\CalendarFile;
use SpeedPuzzling\Web\Services\Calendar\OwnEventCalendars;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Add to my calendar" (docs/features/event-calendar.md): the reader's own rounds of an event as one file. The installed apps open
 * it in the phone's browser (NativePathConfiguration::DOWNLOAD_ROUTES).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OwnEventCalendarController extends AbstractController
{
    public function __construct(
        private readonly OwnEventCalendars $ownEventCalendars,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/muj-kalendar/{competitionId}.ics',
            'en' => '/en/my-calendar/{competitionId}.ics',
            'es' => '/es/my-calendar/{competitionId}.ics',
            'ja' => '/ja/my-calendar/{competitionId}.ics',
            'fr' => '/fr/my-calendar/{competitionId}.ics',
            'de' => '/de/my-calendar/{competitionId}.ics',
        ],
        name: 'own_event_calendar',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        if ($this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $calendar = $playerId !== null ? $this->ownEventCalendars->of($competitionId, $playerId) : null;

        // A page opened before they cancelled, or before it was over
        $response = $calendar === null
            ? $this->redirect($this->competitionDetailUrl->of($competitionId))
            : new Response(CalendarFile::of($calendar->entries, $this->clock->now()), headers: [
                'Content-Type' => CalendarFile::CONTENT_TYPE,
                // Shown, not downloaded: an iPhone then offers to add it, a browser that cannot show it downloads it anyway
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, 'myspeedpuzzling.ics'),
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex',
            ]);
        // Whose table it is, and it is new every time
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
