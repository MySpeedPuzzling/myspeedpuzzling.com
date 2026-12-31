<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\TeammateWishRefused;
use SpeedPuzzling\Web\Message\AskForTeammate;
use SpeedPuzzling\Web\Message\TakeBackTeammateWish;
use SpeedPuzzling\Web\Query\GetPersonsTeams;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\TeamPlaces;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\TeammateWishRefusal;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * "Add" on a free place of somebody's pair or team: the window to ask in, a page of its own without JavaScript, and taking it back. The same
 * for "Your registration" and the personal link; who it is, their controllers have looked at.
 */
readonly final class TeammateWindow
{
    private const string FRAME = 'modal-frame';
    private const string FIELD = 'teammate';

    public function __construct(
        private GetPersonsTeams $getPersonsTeams,
        private RegistrationOwnQuestions $ownQuestions,
        private CompetitionRepository $competitionRepository,
        private MessageBusInterface $messageBus,
        private ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private Environment $twig,
    ) {
    }

    /**
     * @param null|string $playerId their account, or
     * @param null|string $guestRegistrationId the registration of their personal link and
     * @param null|string $participantId its row
     * @param string $url of this window
     * @param string $backUrl the page it belongs to
     */
    public function answer(Request $request, string $competitionId, string $roundId, null|string $playerId, null|string $guestRegistrationId, null|string $participantId, string $url, string $backUrl, string $csrfId): Response
    {
        $places = $this->places($competitionId, $roundId, $playerId, $participantId);

        if ($places === null) {
            return $this->back($request, $backUrl);
        }

        [$name, $picked] = ['', null];
        $refusal = null;

        if ($request->isMethod('POST')) {
            $wishId = $request->request->getString('take_back');
            [$name, $picked] = self::sentPerson($request);

            if ($this->csrf->isTokenValid(new CsrfToken($csrfId, $request->request->getString('_token'))) === false) {
                $refusal = 'competition_registration.flash.form_expired';
            } else {
                try {
                    $this->messageBus->dispatch($wishId !== ''
                        ? new TakeBackTeammateWish($competitionId, $playerId, $guestRegistrationId, $wishId)
                        : new AskForTeammate($competitionId, $playerId, $guestRegistrationId, $roundId, $name, $picked));
                } catch (CompetitionNotFound | GuestRegistrationNotFound | GuestRegistrationRefused) {
                    // Cancelled, connected with an account or hidden meanwhile: the page itself says what is left
                    return $this->back($request, $backUrl);
                } catch (TeammateWishRefused $refused) {
                    $refusal = $refused->refusal->message();

                    if ($refused->refusal === TeammateWishRefusal::NotInTeam || $refused->refusal === TeammateWishRefusal::Closed) {
                        return $this->done($request, $competitionId, $roundId, $playerId, $participantId, $url, $backUrl, $csrfId, $refusal, 'warning');
                    }
                }
            }

            if ($refusal === null || $wishId !== '') {
                if ($refusal === null) {
                    $this->sheetLiveUpdates->changedAfterResponse($competitionId);
                }

                return $this->done($request, $competitionId, $roundId, $playerId, $participantId, $url, $backUrl, $csrfId, $refusal ?? 'registration_teammate.' . ($wishId !== '' ? 'taken_back' : 'asked'), $refusal === null ? 'success' : 'warning');
            }
        } elseif ($places->canAsk() === false) {
            return $this->back($request, $backUrl);
        }

        $response = new Response(
            $this->twig->render('teammate_window/' . (self::isInWindow($request) ? 'window' : 'page') . '.html.twig', [
                'places' => $places,
                'people' => trim($name) !== '' ? [new RegistrationNamedPerson(trim($name), $picked)] : [],
                'field' => self::FIELD,
                'error' => $refusal !== null ? $this->translator->trans($refusal, ['%name%' => trim($name)]) : null,
                'suggests' => $playerId !== null,
                'url' => $url,
                'back_url' => $backUrl,
                'csrf_id' => $csrfId,
            ]),
            $refusal !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
        );

        return self::privately($response);
    }

    /** The places as they are now stand on the page behind the window; without JavaScript that page is opened again */
    private function done(Request $request, string $competitionId, string $roundId, null|string $playerId, null|string $participantId, string $url, string $backUrl, string $csrfId, string $message, string $type): Response
    {
        $words = $this->translator->trans($message);
        $places = $this->places($competitionId, $roundId, $playerId, $participantId);
        $isTakenBackInPlace = $request->request->getBoolean('in_place') && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT;

        if ($places === null || (self::isInWindow($request) === false && $isTakenBackInPlace === false)) {
            $session = $request->getSession();

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add($type, $words);
            }

            return $this->back($request, $backUrl);
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return self::privately(new Response(
            $this->twig->render('teammate_window/_done_stream.html.twig', [
                'places' => $places,
                'round_id' => $roundId,
                'url' => $url,
                'csrf_id' => $csrfId,
                'message' => $words,
                'type' => $type,
                'closes_window' => self::isInWindow($request),
            ]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        ));
    }

    private function places(string $competitionId, string $roundId, null|string $playerId, null|string $participantId): null|TeamPlaces
    {
        $competition = $this->competitionRepository->get($competitionId);
        $question = $this->ownQuestions->aboutTeamIn($competition, $roundId);

        if ($question === null || $competition->takesChangedRegistrationAnswers($this->clock->now()) === false) {
            return null;
        }

        $teams = match (true) {
            $playerId !== null => $this->getPersonsTeams->ofPlayer($competitionId, $playerId),
            $participantId !== null => $this->getPersonsTeams->ofParticipant($competitionId, $participantId),
            default => [],
        };

        return isset($teams[$roundId]) ? TeamPlaces::of($teams[$roundId], $question) : null;
    }

    /** To the page as it is now; over an open window that page opens again */
    private function back(Request $request, string $backUrl): Response
    {
        if (self::isInWindow($request) === false) {
            return self::privately(new RedirectResponse($backUrl, $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND));
        }

        if ($request->isMethod('POST') === false) {
            // Opened from a page that is older than what is there now
            return self::privately(new Response($this->twig->render('teammate_window/closed.html.twig', ['back_url' => $backUrl])));
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return self::privately(new Response(
            $this->twig->render('_modal_close_stream.html.twig') . $this->twig->render('teammate_window/_page_again_stream.html.twig', ['url' => $backUrl]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        ));
    }

    /**
     * The field of the answers with one line: whom they picked or wrote, or what was typed and not added
     *
     * @return array{string, null|string} the name, the account picked with it
     */
    private static function sentPerson(Request $request): array
    {
        $sent = $request->request->all(self::FIELD);
        $people = is_array($sent['people'] ?? null) ? $sent['people'] : [];
        $players = is_array($sent['players'] ?? null) ? $sent['players'] : [];

        foreach ($people as $line => $name) {
            if (is_string($name) && trim($name) !== '') {
                $picked = $players[$line] ?? null;

                return [$name, is_string($picked) && Uuid::isValid($picked) ? strtolower($picked) : null];
            }
        }

        return ['', null];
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
