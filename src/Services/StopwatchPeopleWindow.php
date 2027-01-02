<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * The two windows of a stopwatch for several people: "Who is solving with you?" to choose in, "Who is solving" to look at and
 * take somebody off. Both are pages of their own without JavaScript
 */
readonly final class StopwatchPeopleWindow
{
    public const string CSRF_TOKEN_ID = 'stopwatch_people';

    private const string FRAME = 'modal-frame';

    /** What can be chosen in the window */
    private const array CHOICES = [
        StopwatchKind::Own->value => StopwatchKind::Own,
        StopwatchKind::Each->value => StopwatchKind::Each,
    ];

    public function __construct(
        private GetStopwatch $getStopwatch,
        private GetStopwatchPeople $getStopwatchPeople,
        private StopwatchPeopleSuggestions $suggestions,
        private StopwatchTogether $stopwatchTogether,
        private StopwatchSameClock $stopwatchSameClock,
        private SharedStopwatchViews $sharedStopwatchViews,
        private MessageBusInterface $messageBus,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string $url of this window
     * @param string $backUrl the page it was opened on
     * @param Closure(list<string>, StopwatchKind, bool): list<object> $messages what adds the people chosen, the last one: and tells them
     * @param null|StopwatchKind $kind what it is now, null: it has started and stays that
     * @param bool $isEach it has started, and everybody has their own clock
     */
    public function choose(Request $request, PlayerProfile $player, string $stopwatchId, string $url, string $backUrl, Closure $messages, null|StopwatchKind $kind, bool $isEach = false): Response
    {
        $chosen = [];
        $refusal = null;

        if ($request->isMethod('POST')) {
            $chosen = PuzzlersGrouping::splitInputs($request->request->all('people'));
            $kind = $kind === null ? null : self::CHOICES[$request->request->getString('kind')] ?? $kind;
            // With a clock for everybody they come by themselves, with the code
            $refusal = $this->refusal($request, $chosen, mayBeNobody: $kind === StopwatchKind::Each);

            if ($refusal === null) {
                try {
                    foreach ($messages($chosen, $kind ?? StopwatchKind::Own, $request->request->has('invite')) as $message) {
                        $this->messageBus->dispatch($message);
                    }

                    return $this->toStopwatch($request, $stopwatchId);
                } catch (HandlerFailedException $exception) {
                    $refusal = $this->translator->trans(match (true) {
                        $exception->getPrevious() instanceof TooManyStopwatchPeople => 'copuzzler_picker.full',
                        // Started on another device while the window was open
                        $exception->getPrevious() instanceof StopwatchAlreadyStarted => 'stopwatch_people.kind.started',
                        default => throw $exception,
                    });
                }
            }
        }

        return $this->answer('choose', $request, [
            'choice' => $this->suggestions->forPlayer($player->playerId, $this->getStopwatchPeople->ofStopwatch($stopwatchId), $chosen),
            'stopwatch_id' => $stopwatchId,
            'error' => $refusal,
            'url' => $url,
            'back_url' => $backUrl,
            'own_code' => '#' . strtoupper($player->code),
            'kind' => $kind?->value,
            'is_each' => $isEach,
            'can_invite' => $isEach === false && $this->stopwatchSameClock->isOnForPlayer($player),
        ], $refusal !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * With one clock on several phones everybody in it may look, as far as they may see the others. Only its owner changes the list
     *
     * @throws StopwatchNotFound
     */
    public function people(Request $request, PlayerProfile $player, string $stopwatchId): Response
    {
        $stopwatch = $this->getStopwatch->usedBy($stopwatchId, $player->playerId);

        if ($stopwatch->kind !== StopwatchKind::Together) {
            $this->assertTakesPeople($stopwatch);
        }

        $shared = $stopwatch->kind === StopwatchKind::Together
            ? $this->sharedStopwatchViews->ofPlayer($stopwatchId, $player->playerId, (string) $player->userId) ?? throw new StopwatchNotFound()
            : null;
        $people = $shared === null ? $this->getStopwatchPeople->ofStopwatch($stopwatchId) : $shared->others();
        $canChange = $shared === null || ($shared->isMine() && $stopwatch->status !== StopwatchStatus::Finished);

        return $this->answer('people', $request, [
            'player' => $player,
            'people' => $people,
            'shared' => $shared,
            'stopwatch_id' => $stopwatchId,
            'can_change' => $canChange,
            'can_show_code' => $canChange && $stopwatch->kind->isOneResult() && $this->stopwatchTogether->isOn() && $this->stopwatchSameClock->isOnForPlayer($player),
            'can_add' => $canChange && $this->stopwatchTogether->isOn() && count($people) < PuzzlersGrouping::MOST_CO_PUZZLERS,
            'was_removed' => $request->isMethod('POST'),
            'stopwatch' => $stopwatch,
        ]);
    }

    /**
     * The window without the one who left it. After the last one there is nothing to show: the stopwatch is the player's alone again
     */
    public function afterRemoval(Request $request, PlayerProfile $player, string $stopwatchId): Response
    {
        if ($this->getStopwatchPeople->ofStopwatch($stopwatchId) === []) {
            return $this->toStopwatch($request, $stopwatchId);
        }

        if (self::isInWindow($request) === false) {
            return self::privately(new RedirectResponse($this->urlGenerator->generate('stopwatch_people', ['stopwatchId' => $stopwatchId]), Response::HTTP_SEE_OTHER));
        }

        return $this->people($request, $player, $stopwatchId);
    }

    /**
     * Only their own stopwatch, and only until its result is saved. Where everybody has their own time the others go on without the
     * owner (the same as Stopwatch::takesPeople())
     *
     * @throws StopwatchNotFound
     */
    public function assertCanChangePeople(string $stopwatchId, PlayerProfile $player): StopwatchDetail
    {
        $stopwatch = $this->getStopwatch->byId($stopwatchId, $player->playerId);
        $this->assertTakesPeople($stopwatch);

        return $stopwatch;
    }

    /**
     * @throws StopwatchNotFound
     */
    private function assertTakesPeople(StopwatchDetail $stopwatch): void
    {
        if ($stopwatch->status === StopwatchStatus::Finished && $stopwatch->kind->canBeJoined($stopwatch->status, $stopwatch->firstStart, $this->clock->now()) === false) {
            throw new StopwatchNotFound();
        }
    }

    public function isTokenValid(Request $request): bool
    {
        return $this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $request->request->getString('_token')));
    }

    /**
     * @param list<string> $chosen
     */
    private function refusal(Request $request, array $chosen, bool $mayBeNobody): null|string
    {
        return match (true) {
            $this->isTokenValid($request) === false => $this->translator->trans('stopwatch_people.expired'),
            $chosen === [] && $mayBeNobody === false => $this->translator->trans('stopwatch_people.nobody'),
            PuzzlersGrouping::hasTooLongName($chosen) => $this->translator->trans('forms.puzzler_name_too_long', ['%max%' => TeamComposition::LONGEST_GUEST_NAME]),
            default => null,
        };
    }

    /**
     * The page of the stopwatch as it is now: it takes the place of the one behind the window
     */
    private function toStopwatch(Request $request, string $stopwatchId): Response
    {
        $url = $this->urlGenerator->generate('stopwatch', ['stopwatchId' => $stopwatchId]);

        if (self::isInWindow($request) === false) {
            return self::privately(new RedirectResponse($url, Response::HTTP_SEE_OTHER));
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return self::privately(new Response(
            $this->twig->render('stopwatch_people/_done_stream.html.twig', ['url' => $url]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        ));
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function answer(string $name, Request $request, array $variables, int $status = Response::HTTP_OK): Response
    {
        return self::privately(new Response(
            $this->twig->render('stopwatch_people/' . $name . (self::isInWindow($request) ? '_window' : '_page') . '.html.twig', $variables),
            $status,
        ));
    }

    public static function isInWindow(Request $request): bool
    {
        return $request->headers->get('Turbo-Frame') === self::FRAME;
    }

    public static function privately(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
