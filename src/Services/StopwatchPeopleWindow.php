<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Results\PlayerProfile;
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

    public function __construct(
        private GetStopwatch $getStopwatch,
        private GetStopwatchPeople $getStopwatchPeople,
        private StopwatchPeopleSuggestions $suggestions,
        private StopwatchTogether $stopwatchTogether,
        private MessageBusInterface $messageBus,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
        private Environment $twig,
    ) {
    }

    /**
     * @param string $url of this window
     * @param string $backUrl the page it was opened on
     * @param Closure(list<string>): object $message what adds the people chosen
     */
    public function choose(Request $request, PlayerProfile $player, string $stopwatchId, string $url, string $backUrl, Closure $message): Response
    {
        $chosen = [];
        $refusal = null;

        if ($request->isMethod('POST')) {
            $chosen = PuzzlersGrouping::splitInputs($request->request->all('people'));
            $refusal = $this->refusal($request, $chosen);

            if ($refusal === null) {
                try {
                    $this->messageBus->dispatch($message($chosen));

                    return $this->toStopwatch($request, $stopwatchId);
                } catch (HandlerFailedException $exception) {
                    if ($exception->getPrevious() instanceof TooManyStopwatchPeople === false) {
                        throw $exception;
                    }

                    $refusal = $this->translator->trans('copuzzler_picker.full');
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
        ], $refusal !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function people(Request $request, PlayerProfile $player, string $stopwatchId): Response
    {
        $people = $this->getStopwatchPeople->ofStopwatch($stopwatchId);

        return $this->answer('people', $request, [
            'player' => $player,
            'people' => $people,
            'stopwatch_id' => $stopwatchId,
            'can_add' => $this->stopwatchTogether->isOn() && count($people) < PuzzlersGrouping::MOST_CO_PUZZLERS,
            'was_removed' => $request->isMethod('POST'),
            'stopwatch' => $this->getStopwatch->byId($stopwatchId, $player->playerId),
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
     * Only their own stopwatch, and only until its result is saved
     *
     * @throws StopwatchNotFound
     */
    public function assertCanChangePeople(string $stopwatchId, PlayerProfile $player): void
    {
        if ($this->getStopwatch->byId($stopwatchId, $player->playerId)->status === StopwatchStatus::Finished) {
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
    private function refusal(Request $request, array $chosen): null|string
    {
        return match (true) {
            $this->isTokenValid($request) === false => $this->translator->trans('stopwatch_people.expired'),
            $chosen === [] => $this->translator->trans('stopwatch_people.nobody'),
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

    private static function isInWindow(Request $request): bool
    {
        return $request->headers->get('Turbo-Frame') === self::FRAME;
    }

    private static function privately(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
