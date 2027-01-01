<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Controller\MyRegistrationController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\AddTeamPlaceName;
use SpeedPuzzling\Web\Message\AnswerForTeammate;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeTeamPlaceName;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\FreeTeamPlace;
use SpeedPuzzling\Web\Message\HandWholeTeamOver;
use SpeedPuzzling\Web\Message\LeaveWholeTeam;
use SpeedPuzzling\Web\Message\NameWholeTeam;
use SpeedPuzzling\Web\Message\RewriteWaitingTeam;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetOwnWholeTeams;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\OwnTeammate;
use SpeedPuzzling\Web\Results\OwnWholeTeam;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RegistrationQuestionForm;
use SpeedPuzzling\Web\Results\RoundPayment;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\WholeTeamEndings;
use SpeedPuzzling\Web\Value\WholeTeamPage;
use SpeedPuzzling\Web\Value\WholeTeamRefusal;
use SpeedPuzzling\Web\Value\WholeTeamStep;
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
 * Everything somebody does with their own pair or team where one person registers the whole one (docs/features/
 * competitions-management/registration.md "One person registers the whole pair or team"): a window over "Your registration" or
 * the page of a personal link, a page of its own without JavaScript. Who it is, their controllers have looked at; who may do
 * what is WholeTeams' to say. Opening a window changes nothing.
 */
readonly final class WholeTeamWindow
{
    public const string PERSON = 'person';
    private const string FRAME = 'modal-frame';

    /** The window has nothing to correct: the page behind it is older than what is there now */
    private const array PAGE_IS_OLD = [
        WholeTeamRefusal::NotInTeam,
        WholeTeamRefusal::NotCaptain,
        WholeTeamRefusal::Closed,
        WholeTeamRefusal::NotYours,
        WholeTeamRefusal::NobodyToHandTo,
        WholeTeamRefusal::NoFreePlace,
        WholeTeamRefusal::Unanswered,
    ];

    public function __construct(
        private GetOwnWholeTeams $getOwnWholeTeams,
        private GetCompetitionEvents $getCompetitionEvents,
        private GetRegistrationQuestions $getRegistrationQuestions,
        private GetRoundRegistrations $getRoundRegistrations,
        private MessageBusInterface $messageBus,
        private ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
    ) {
    }

    public function answer(Request $request, WholeTeamPage $page, string $roundId): Response
    {
        $roundId = strtolower($roundId);
        $step = WholeTeamStep::tryFrom($request->query->getString(WholeTeamStep::FIELD));
        $team = $this->teamOf($page, $roundId);
        $person = $team !== null && $step?->isAboutSomebody() === true ? $team->find($request->query->getString(self::PERSON)) : null;

        if ($step === null || $team === null || self::isPossible($step, $team, $person) === false) {
            return $this->back($request, $page);
        }

        $questions = $person?->participantId !== null && in_array($step, [WholeTeamStep::Person, WholeTeamStep::Answer], true)
            ? $this->questionsOf($page->competitionId, $person->participantId, $request, [])
            : null;

        if ($step === WholeTeamStep::Answer && $questions === null) {
            return $this->back($request, $page);
        }

        $errors = [];

        // The window with somebody's link only leads on
        if ($request->isMethod('POST') && $step !== WholeTeamStep::Person) {
            if ($this->csrf->isTokenValid(new CsrfToken($page->csrfId, $request->request->getString('_token'))) === false) {
                $errors = ['form' => 'competition_registration.flash.form_expired'];
            } else {
                try {
                    $done = $this->act($request, $page, $step, $team, $person);
                    $this->sheetLiveUpdates->changedAfterResponse($page->competitionId);

                    return $this->done($request, $page, $roundId, $this->translator->trans('whole_team.done.' . $done, ['%name%' => $person->name ?? '']), 'success', $step->changesThePage());
                } catch (CompetitionNotFound | GuestRegistrationNotFound | GuestRegistrationRefused) {
                    // Cancelled, connected with an account or hidden meanwhile: the page itself says what is left
                    return $this->back($request, $page);
                } catch (RegistrationAnswersClosed) {
                    return $this->done($request, $page, $roundId, $this->translator->trans('registration_answers.closed_meanwhile'), 'warning', true);
                } catch (RoundRegistrationRefused $refused) {
                    return $this->done($request, $page, $roundId, $this->translator->trans('round_registration.refusal.' . $refused->refusal->value), 'warning', true);
                } catch (RegistrationAnswersMissing $missing) {
                    $errors = $missing->messages();
                    $questions = $person?->participantId !== null ? $this->questionsOf($page->competitionId, $person->participantId, $request, $errors) : null;
                } catch (WholeTeamRefused $refused) {
                    if (in_array($refused->refusal, self::PAGE_IS_OLD, true)) {
                        return $this->done($request, $page, $roundId, $this->translator->trans($refused->refusal->message()), 'warning', true);
                    }

                    $errors = ['form' => $refused->refusal->message()];
                }
            }
        }

        return self::privately(new Response(
            $this->twig->render('whole_team/' . (self::isInWindow($request) ? 'window' : 'page') . '.html.twig', [
                'step' => $step->value,
                'team' => $team,
                'person' => $person,
                'page' => $page,
                'errors' => $errors,
                'sent' => $request->isMethod('POST') ? self::sentTeam($request, $roundId) : self::teamAsItIs($team),
                'name' => $request->isMethod('POST') ? $request->request->getString('name') : ($person->name ?? ''),
                'link_token' => $step === WholeTeamStep::Person && $person?->participantId !== null ? $this->getOwnWholeTeams->linkOf($team, $person->participantId) : null,
                'questions' => $questions,
                'suggests' => $page->playerId !== null,
                'is_only_round' => $step === WholeTeamStep::End && $this->isOnlyRound($page, $team),
                'payments' => $step === WholeTeamStep::End && $team->isLedByReader() ? $this->paymentsOf($page, $team) : [],
            ]),
            $errors !== [] ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
        ));
    }

    private static function isPossible(WholeTeamStep $step, OwnWholeTeam $team, null|OwnTeammate $person): bool
    {
        $isCaptain = $team->isLedByReader();

        return match ($step) {
            WholeTeamStep::Add => $isCaptain && $team->isWaiting === false && $team->takesChanges && $team->freePlaces() !== [],
            WholeTeamStep::TeamName => $team->isWaiting === false && $team->takesChanges,
            WholeTeamStep::People => $isCaptain && $team->isWaiting && $team->takesChanges,
            WholeTeamStep::Person => $isCaptain && $team->isAhead && $person?->isWrittenDown === true,
            WholeTeamStep::PersonName => $isCaptain && $team->takesChanges && $person?->isWrittenDown === true && $person->isPicked === false && $person->isNameCorrected === false,
            WholeTeamStep::TakeOff, WholeTeamStep::Answer => $isCaptain && $team->takesChanges && $person?->isWrittenDown === true,
            WholeTeamStep::HandOver => $team->isAhead && $team->nextCaptains() !== [],
            WholeTeamStep::End => $team->isAhead && $team->isWaiting === false,
        };
    }

    /**
     * @return string the last part of `whole_team.done.*`
     *
     * @throws RegistrationAnswersMissing
     * @throws RoundRegistrationRefused
     * @throws WholeTeamRefused
     */
    private function act(Request $request, WholeTeamPage $page, WholeTeamStep $step, OwnWholeTeam $team, null|OwnTeammate $person): string
    {
        $actor = $page->actor($team->roundId);
        $personId = $person->participantId ?? '';
        $sent = self::sentTeam($request, $team->roundId);

        if ($step === WholeTeamStep::End) {
            return $this->end($request, $page, $team);
        }

        $somebody = $sent->people[0] ?? new RegistrationNamedPerson('');
        $this->messageBus->dispatch(match ($step) {
            WholeTeamStep::Add => new AddTeamPlaceName($actor, $somebody->name, $somebody->playerId),
            WholeTeamStep::TeamName => new NameWholeTeam($actor, $sent->text),
            WholeTeamStep::People => new RewriteWaitingTeam($actor, WholeTeams::sentTeam($sent)),
            WholeTeamStep::PersonName => new ChangeTeamPlaceName($actor, $personId, $request->request->getString('name')),
            WholeTeamStep::TakeOff => new FreeTeamPlace($actor, $personId),
            WholeTeamStep::HandOver => new HandWholeTeamOver($actor, $request->request->getString('to')),
            WholeTeamStep::Answer, WholeTeamStep::Person => new AnswerForTeammate(
                $actor,
                $personId,
                RegistrationOwnAnswers::fromRequest($request),
                RegistrationOwnAnswers::fromRequest($request, MyRegistrationController::SHOWN_FIELD),
            ),
        });

        return match ($step) {
            // Whoever was picked is asked in their bell. Never said when a block stopped it: the words are the same
            WholeTeamStep::Add => $somebody->playerId !== null && $page->playerId !== null ? 'added_picked' : 'added',
            WholeTeamStep::TakeOff => 'taken_off',
            WholeTeamStep::HandOver => 'handed_over',
            default => 'saved',
        };
    }

    /**
     * @throws RoundRegistrationRefused
     * @throws WholeTeamRefused
     */
    private function end(Request $request, WholeTeamPage $page, OwnWholeTeam $team): string
    {
        $actor = $page->actor($team->roundId);

        if ($team->isLedByReader() === false) {
            $this->messageBus->dispatch(new LeaveWholeTeam($actor));

            return 'left_' . $team->kind();
        }

        $ending = WholeTeamEndings::fromRequest($request, [$team->roundId => $team], [$team->roundId]);

        if ($ending->refusal !== null) {
            throw new WholeTeamRefused($ending->refusal);
        }

        if ($ending->handedOver !== []) {
            $this->messageBus->dispatch(new LeaveWholeTeam($actor, $ending->handedOver[$team->roundId]));

            return 'left_' . $team->kind();
        }

        /** @var list<string> $payments the window told of */
        $payments = array_values(array_filter($request->request->all('paid'), is_string(...)));
        $this->messageBus->dispatch($page->guestRegistrationId !== null
            ? new ChangeGuestRegistration($page->competitionId, $page->guestRegistrationId, cancelRoundIds: [$team->roundId], releasedPayments: $payments, mayEnd: true)
            : new ChooseRegistrationRounds($page->competitionId, $page->playerId ?? '', addRoundIds: [], cancelRoundIds: [$team->roundId], releasedPayments: $payments));

        return 'cancelled_' . $team->kind();
    }

    /**
     * The organisers' own questions about somebody nobody has taken the place of yet
     *
     * @param array<string, string> $errors
     */
    private function questionsOf(string $competitionId, string $participantId, Request $request, array $errors): null|RegistrationQuestionForm
    {
        $event = $this->getCompetitionEvents->byId($competitionId);

        if ($event->asksOwnRegistrationQuestions() === false) {
            return null;
        }

        $questions = $this->getRegistrationQuestions->forParticipant($event, $participantId, $this->getRoundRegistrations->ofParticipant($competitionId, $participantId));
        $theirs = $questions?->theirs() ?? [];

        return $questions === null || $theirs === [] ? null : RegistrationQuestionForm::ofAnswers(
            $questions,
            $theirs,
            $event->registrationByRound,
            $request->isMethod('POST') ? RegistrationOwnAnswers::fromRequest($request) : null,
            $request->isMethod('POST') ? RegistrationOwnAnswers::fromRequest($request, MyRegistrationController::SHOWN_FIELD) : null,
            $errors,
        );
    }

    private function teamOf(WholeTeamPage $page, string $roundId): null|OwnWholeTeam
    {
        return $this->getOwnWholeTeams->ofPage($page)[$roundId] ?? null;
    }

    private function isOnlyRound(WholeTeamPage $page, OwnWholeTeam $team): bool
    {
        return count($this->roundsOf($page, $team)->rounds) === 1;
    }

    /**
     * @return list<string> what a yes to cancelling is to (RoundPayment::$id)
     */
    private function paymentsOf(WholeTeamPage $page, OwnWholeTeam $team): array
    {
        $theirs = $this->roundsOf($page, $team);
        $payments = [...$theirs->payments(), ...($theirs->rounds[$team->roundId] ?? null)?->team->ownPayments ?? []];

        return array_values(array_unique(array_map(static fn (RoundPayment $payment): string => $payment->id, $payments)));
    }

    private function roundsOf(WholeTeamPage $page, OwnWholeTeam $team): PersonsRounds
    {
        return $this->getRoundRegistrations->ofParticipant($page->competitionId, $team->participantId);
    }

    /** The card as it is now takes the place of the one behind the window; where more of the page changed, or without JavaScript, the page is opened again */
    private function done(Request $request, WholeTeamPage $page, string $roundId, string $words, string $type, bool $changesThePage): Response
    {
        $team = $changesThePage || self::isInWindow($request) === false ? null : $this->teamOf($page, $roundId);

        if ($team === null) {
            $session = $request->getSession();

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add($type, $words);
            }

            return $this->back($request, $page);
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return self::privately(new Response(
            $this->twig->render('whole_team/_done_stream.html.twig', [
                'team' => $team,
                'page' => $page,
                // "Leave the team" stands on the card only beside other rounds
                'is_only_round' => $this->isOnlyRound($page, $team),
                'message' => $words,
                'type' => $type,
            ]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        ));
    }

    /** To the page as it is now; over an open window that page opens again */
    private function back(Request $request, WholeTeamPage $page): Response
    {
        if (self::isInWindow($request) === false) {
            return self::privately(new RedirectResponse($page->url, $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND));
        }

        if ($request->isMethod('POST') === false) {
            // Opened from a page that is older than what is there now
            return self::privately(new Response($this->twig->render('teammate_window/closed.html.twig', ['back_url' => $page->url, 'title' => 'whole_team.not_any_more'])));
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return self::privately(new Response(
            $this->twig->render('_modal_close_stream.html.twig') . $this->twig->render('teammate_window/_page_again_stream.html.twig', ['url' => $page->url]),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        ));
    }

    private static function sentTeam(Request $request, string $roundId): RegistrationOwnAnswer
    {
        return RegistrationOwnAnswers::fromRequest($request, RegistrationAnswers::TEAMS_FIELD)->to($roundId);
    }

    private static function teamAsItIs(OwnWholeTeam $team): RegistrationOwnAnswer
    {
        return new RegistrationOwnAnswer(
            $team->name ?? '',
            people: $team->isWaiting
                ? array_values(array_map(
                    static fn (OwnTeammate $person): RegistrationNamedPerson => new RegistrationNamedPerson($person->name, $person->pickedPlayerId),
                    array_filter($team->people, static fn (OwnTeammate $person): bool => $person->isReader === false),
                ))
                : [],
        );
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
