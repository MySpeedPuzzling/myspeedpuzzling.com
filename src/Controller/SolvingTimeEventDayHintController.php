<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\EventDayHint;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\MistypedYearNormalizer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EventDaySource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The add/edit-time form asks, while it is filled in, whether its event used the puzzle on an earlier day than its date
 * (docs/features/event-day-hint.md) - event_day_hint_controller.js shows the answer under the event picker with "Use
 * <day>". Changes nothing.
 *
 * `competition` = the picker's value (`<uuid>`, `edition:<uuid>`, `series:<uuid>`), `puzzle` = an existing puzzle's
 * uuid, `people` = the co-puzzlers added (0 solo, 1 pair, 2+ team), `date` = the form's day (d.m.Y, empty = today),
 * `tz` = the browser's time zone (used while the player saved none). Anything that does not resolve - garbage included -
 * answers `{"hint": null}`, never an error. The answer is the viewer's (their own results are left out, a puzzle kept
 * secret from them answers null), so it is never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SolvingTimeEventDayHintController extends AbstractController
{
    public function __construct(
        readonly private EventDayHint $eventDayHint,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MistypedYearNormalizer $mistypedYearNormalizer,
        readonly private EventsPageDates $eventsPageDates,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/solving-time-event-day-hint',
        name: 'solving_time_event_day_hint',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $people = $request->query->getString('people');

        $suggestion = $this->eventDayHint->forPick(
            $request->query->getString('competition'),
            $request->query->getString('puzzle'),
            (ctype_digit($people) && strlen($people) < 4 ? (int) $people : 0) + 1,
            $this->formDay($request->query->getString('date')),
            $profile?->playerId,
            $profile?->timezone,
            substr($request->query->getString('tz'), 0, 64),
        );

        $hint = null;

        if ($suggestion !== null) {
            // One unbroken day: "4 Oct 2026" never splits across lines on a phone
            $day = str_replace(' ', "\u{00A0}", $this->eventsPageDates->format($suggestion->day, 'yMMMd'));
            $parameters = ['%event%' => $suggestion->eventName, '%day%' => $day];

            $hint = [
                'day' => $suggestion->day->format('d.m.Y'),
                'text' => $this->translator->trans(match ($suggestion->source) {
                    EventDaySource::Round => 'event_day_hint.round',
                    EventDaySource::Event => 'event_day_hint.event',
                    EventDaySource::Results => 'event_day_hint.results',
                }, $parameters),
                'use' => $this->translator->trans('event_day_hint.use', ['%day%' => $day]),
                'keep' => $this->translator->trans('event_day_hint.keep'),
            ];
        }

        $response = new JsonResponse(['hint' => $hint]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * The day the save would use: the form's date (repaired like the handler repairs it), else today (null)
     */
    private function formDay(string $date): null|DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!d.m.Y', trim($date));

        if ($parsed === false) {
            return null;
        }

        return $this->mistypedYearNormalizer->normalizeFinishedAt($parsed);
    }
}
