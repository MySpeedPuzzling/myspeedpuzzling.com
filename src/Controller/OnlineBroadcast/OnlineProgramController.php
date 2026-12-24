<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Services\Broadcast\ProgramAccess;
use SpeedPuzzling\Web\Services\Broadcast\ProgramApi;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The Broadcast's program page for OBS (`/program/{token}`, venue-parts.md §3 "As built: B", design stage-and-broadcast.md
 * §6.3, §7): the program in a fixed 1920×1080 box, transparent around it, sound without a tap (OBS allows it). The
 * organiser adds it as a browser source and streams to YouTube with OBS - we record nothing and stream nothing.
 *
 * The token in the path is the access right (ProgramAccess): no locale in the path (the address never changes), `?lang=`
 * for the words drawn in the picture, `?day=` for another day than the one going on; no session, no cookie (the
 * `stateless` firewall), never cached, never indexed, the Referer stays on our site. A standalone page - not
 * base.html.twig: no site chrome, no service worker, no Turbo; assets/online_program.js draws it (Encore entry
 * `online_program`, never precached). A link that does not open gets an empty transparent page with a 404 - nothing
 * of ours in a stream; the director page says why. Never opened in the apps (no native list names it).
 */
final class OnlineProgramController extends AbstractController
{
    public const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    public function __construct(
        private readonly ProgramAccess $programAccess,
        private readonly ProgramApi $programApi,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[Route(path: '/program/{token}', name: 'online_program', methods: ['GET'])]
    public function __invoke(Request $request, string $token): Response
    {
        $refused = $this->programApi->refusal($token);

        if ($refused !== null) {
            return $refused;
        }

        $locale = in_array($request->query->getString('lang'), self::LOCALES, true) ? $request->query->getString('lang') : 'en';
        $request->setLocale($locale);
        // The translator too: it took the request's language before this controller ran
        $this->localeSwitcher->setLocale($locale);
        $program = $this->programAccess->open($token, $request->query->getString('day'));

        if ($program === null) {
            return ProgramApi::private($this->render('online_program/gone.html.twig', ['locale' => $locale], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $day = $request->query->getString('day');
        $query = $day === '' ? [] : ['day' => $day];

        return ProgramApi::private($this->render('online_program/page.html.twig', [
            'locale' => $locale,
            'competition_name' => $program->competition->name,
            'video' => $this->liveVideoSettings->isAvailable(),
            'urls' => [
                'state' => $this->generateUrl('online_program_state', ['token' => $token, ...$query]),
                'people' => $this->generateUrl('online_program_people', ['token' => $token, ...$query]),
                'key' => $this->generateUrl('online_program_key', ['token' => $token, ...$query]),
            ],
            // Data-free public topics: a director's click and the Stage's hosts (StageSignal), the day's rounds - their
            // clocks, the board and the people (every page of the event follows them)
            'topics' => [
                StageSignal::hostsTopic($program->competitionId()),
                ...array_map(static fn (string $roundId): string => OfficialResultsSubscription::stopwatchTopic($roundId), $program->day->roundIds()),
            ],
        ]));
    }
}
